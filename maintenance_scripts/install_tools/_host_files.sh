# _host_files.sh - the one definition of the host files the platform tunes,
# sourced by install.sh (first install) and host_housekeeping.sh (every
# converge, and the repair of reclaim_managed_file). Functions only; sourcing
# it runs nothing.
#
# Version: 1.13 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
# Version: 1.12 - host_files_tune_php_ini() writes the lines it names and no other: memory_limit also matched PHP
#                8.5's max_memory_limit, so no script could raise its limit above 128M (B183).
#                host_files_memory_ceiling_ours() and host_files_lift_memory_ceiling() put it right on a server
#                already tuned. host_files_unmatched_root(): what a request no site claims is given
# Version: 1.11 - host_files_write_pg_logging(): a cluster's connection logging, for housekeeping to write where a
#                cluster made after the install has none; host_files_owner_write(), _read(), _remove() and _rmdir(): a file
#                under a folder that is not root's is read, written and removed as that folder's owner (taken
#                from the whole path), so a link planted there or above it gains nothing
# Version: 1.10 - host_files_tune_php_ini() sets allow_url_fopen = Off, and host_files_ensure_url_open_off() is
#                the step housekeeping re-asserts on every converge: a file function of web PHP opens no web
#                address (specs/php_service_sandbox.md D13); the platform fetches with curl;
#                host_files_url_open_overrides() names a conf.d or pool file that turns it back on
# Version: 1.9 - host_files_write_apache_banner(): the Server header is the one word Apache (install.sh)
# Version: 1.8 - host_files_tune_php_ini() sets session.gc_maxlifetime = 7200 (never lowering a longer
#                one), and host_files_ensure_session_lifetime() is the step housekeeping re-asserts: Ubuntu's
#                phpsessionclean deletes session files by php.ini's value (1440 s), not by the 7200 s
#                SessionControl sets at run time, so a signed-in person was signed out after half an hour idle
# Version: 1.7 - host_files_tune_php_ini() sets session.upload_progress.enabled = Off, and
#                host_files_ensure_upload_progress_off() is the step housekeeping re-asserts on every
#                converge: nothing on the platform reads upload progress, and the feature is the way in
#                for CVE-2026-115560 (PHP rated critical; fixed upstream in 8.5.13)
# Version: 1.6 - host_files_tune_php_ini() sets ffi.enable = On, and host_files_ensure_ffi_enable() is the
#                idempotent step housekeeping re-asserts on every converge (specs/post_quantum_sealing.md R4)
# Version: 1.5 - host_files_write_release_verify_keys() leaves the release and statement keys alone on a node
#                that holds config/release_trust: the set is then changed only by a verdict
#                (specs/release_key_rotation.md R1, F3)
# Version: 1.4 - host_files_write_release_verify_keys() also writes config/release_statement_keys and
#                config/transparency_log_keys from the bundle's lists, takes release_keys as
#                well as signing_public_key, and creates config/release_log_required once the
#                node holds keys to check the log with (spec release_transparency, D5, D6).
# Version: 1.3 - host_files_heal_renewal_confs(): certbot's renewal configs, healed for every
#                lineage the machine renews through Apache (from render_vhost.sh, which
#                healed only the name its vhost carried and never ran on a Docker host's
#                proxy vhosts; specs/fleet_ubuntu_2604_postgres_upgrade.md B23).
# Version: 1.2 - host_files_write_release_verify_keys(), the converger's release-key writer,
#                shared with _site_init.sh so a fresh site's plugin bundle can verify.
# Version: 1.1 - host_files_tune_php_ini() no longer enables pdo_pgsql and pgsql in
#                php.ini. Ubuntu's php-pgsql package loads both from conf.d, so the
#                php.ini lines loaded pgsql twice and pdo_pgsql before PDO itself:
#                two startup warnings on every PHP start, the modules working only
#                because conf.d loaded them again.
# Version: 1.0 - specs/agent_recipes_and_vocabulary.md, "Host files": the files
#                install.sh wrote once move into a re-runnable installer, so
#                install day and repair day run the same code (requirement 5).
#
# Each writer takes the file's path, so a test can point it at a fixture.

# The event MPM, sized for a low-traffic site: PHP work happens in the FPM
# pool, so Apache's threads only shuttle requests and static files.
host_files_write_mpm_event() {
    cat > "$1" << 'MPM'
# event MPM
StartServers             2
MinSpareThreads         10
MaxSpareThreads         25
ThreadsPerChild         25
MaxRequestWorkers       50
MaxConnectionsPerChild  2000
MPM
    chmod 644 "$1"
}

# What Apache says about itself: the Server header is the one word "Apache"
# (no version, no operating system), and its own error pages carry no
# signature line. The file loads after Ubuntu's security.conf (conf-enabled
# is read in name order), so its values are the ones in force.
host_files_write_apache_banner() {
    cat > "$1" << 'BANNER'
# joinery: Apache names itself and nothing more
ServerTokens Prod
ServerSignature Off
BANNER
    chmod 644 "$1"
}

# The main server's own folder, for the end of apache2.conf. A request that
# matches no vhost is served by the main server, and Apache's built-in
# DocumentRoot is /var/www/html: the directory that contains every site,
# including each one's logs, config and maintenance scripts.
host_files_unmatched_root() {
    cat <<'EOF'

# BEGIN joinery unmatched-request root
DocumentRoot /var/www/unmatched
<Directory /var/www/unmatched>
    Options -Indexes -FollowSymLinks
    AllowOverride None
    Require all denied
</Directory>
# END joinery unmatched-request root
EOF
}

# The systemd journal, capped so logs cannot fill a small disk.
host_files_write_journald_limit() {
    mkdir -p "$(dirname "$1")"
    cat > "$1" << 'JOURNAL'
[Journal]
SystemMaxUse=100M
JOURNAL
    chmod 644 "$1"
}

# The platform's PHP-FPM settings, applied to a php.ini in place: upload and
# post limits, execution time, memory, and UTC (every stored time is UTC;
# display conversion is per user). The PostgreSQL extensions are not enabled
# here: the php-pgsql package loads them from conf.d, and naming them in php.ini
# as well loads pgsql twice and pdo_pgsql before PDO.
host_files_tune_php_ini() {
    local ini="$1"
    sed -i 's/^upload_max_filesize = .*/upload_max_filesize = 32M/' "$ini"
    sed -i 's/^post_max_size = .*/post_max_size = 32M/' "$ini"
    sed -i 's/^max_execution_time = .*/max_execution_time = 300/' "$ini"
    sed -i 's/^memory_limit = .*/memory_limit = 128M/' "$ini"
    sed -i 's/;date.timezone =/date.timezone = UTC/' "$ini"
    host_files_ensure_ffi_enable "$ini"
    host_files_ensure_upload_progress_off "$ini"
    host_files_ensure_url_open_off "$ini"
    host_files_ensure_session_lifetime "$ini"
}

# PHP 8.5's ceiling on the limit a script may give itself, as the tuning above
# wrote it by accident (PHP ships -1, none); any other value is the owner's.
host_files_memory_ceiling_ours() {
    grep -qxE 'max_memory_limit = 128M' "$1" 2>/dev/null
}
host_files_lift_memory_ceiling() {
    sed -i --follow-symlinks 's/^max_memory_limit = 128M$/max_memory_limit = -1/' "$1" 2>/dev/null || true
}

# How long a session file outlives its last use, in seconds: SessionControl's
# own session.gc_maxlifetime. Ubuntu's phpsessionclean timer deletes session
# files by each SAPI's php.ini (the longest per session folder), never by a
# value set at run time, so php.ini has to say it too.
HOST_FILES_SESSION_LIFETIME=7200

# True when the php.ini at $1 keeps sessions at least HOST_FILES_SESSION_LIFETIME.
host_files_session_lifetime_held() {
    local v
    v="$(grep -iE '^[[:space:]]*session\.gc_maxlifetime[[:space:]]*=' "$1" 2>/dev/null | tail -1 | sed -E 's/^[^=]*=[[:space:]]*"?([0-9]+)"?.*$/\1/')"
    [[ "${v}" =~ ^[0-9]+$ ]] && (( v >= HOST_FILES_SESSION_LIFETIME ))
}

# session.gc_maxlifetime = HOST_FILES_SESSION_LIFETIME, written as
# host_files_ensure_upload_progress_off() writes: an existing (shorter) line
# rewritten in place, otherwise under the commented default, otherwise under a
# [Session] section appended at the end. A longer value an owner set is kept.
host_files_ensure_session_lifetime() {
    local ini="$1"
    [[ -f "${ini}" ]] || return 0
    host_files_session_lifetime_held "${ini}" && return 0
    if grep -qE '^[[:space:]]*session\.gc_maxlifetime[[:space:]]*=' "${ini}"; then
        sed -i --follow-symlinks -E "s/^[[:space:]]*session\.gc_maxlifetime[[:space:]]*=.*\$/session.gc_maxlifetime = ${HOST_FILES_SESSION_LIFETIME}/" "${ini}" 2>/dev/null || true
    elif grep -qE '^;[[:space:]]*session\.gc_maxlifetime[[:space:]]*=' "${ini}"; then
        sed -i --follow-symlinks -E "0,/^;[[:space:]]*session\.gc_maxlifetime[[:space:]]*=.*\$/s//&\nsession.gc_maxlifetime = ${HOST_FILES_SESSION_LIFETIME}/" "${ini}" 2>/dev/null || true
    else
        printf '\n[Session]\nsession.gc_maxlifetime = %s\n' "${HOST_FILES_SESSION_LIFETIME}" >> "${ini}" 2>/dev/null || true
    fi
    return 0
}

# True when the php.ini at $1 states session.upload_progress.enabled = Off.
host_files_upload_progress_off() {
    grep -qiE '^[[:space:]]*session\.upload_progress\.enabled[[:space:]]*=[[:space:]]*"?(off|0|false|no)"?[[:space:]]*$' "$1"
}

# session.upload_progress.enabled = Off. PHP's default is On, and nothing on
# the platform reads upload progress; the feature writes request data into
# the session store, which is how CVE-2026-115560 (rated critical by PHP)
# reaches a site. Idempotent, written as host_files_ensure_ffi_enable()
# writes: an existing line rewritten in place, otherwise under the commented
# default, otherwise under a [Session] section appended at the end. A write
# that fails is not an error here: the caller checks afterwards.
host_files_ensure_upload_progress_off() {
    local ini="$1"
    [[ -f "${ini}" ]] || return 0
    host_files_upload_progress_off "${ini}" && return 0
    if grep -qE '^[[:space:]]*session\.upload_progress\.enabled[[:space:]]*=' "${ini}"; then
        sed -i --follow-symlinks -E 's/^[[:space:]]*session\.upload_progress\.enabled[[:space:]]*=.*$/session.upload_progress.enabled = Off/' "${ini}" 2>/dev/null || true
    elif grep -qE '^;[[:space:]]*session\.upload_progress\.enabled[[:space:]]*=' "${ini}"; then
        sed -i --follow-symlinks -E '0,/^;[[:space:]]*session\.upload_progress\.enabled[[:space:]]*=.*$/s//&\nsession.upload_progress.enabled = Off/' "${ini}" 2>/dev/null || true
    else
        printf '\n[Session]\nsession.upload_progress.enabled = Off\n' >> "${ini}" 2>/dev/null || true
    fi
    return 0
}

# True when the php.ini at $1 states ffi.enable = On.
host_files_ffi_enabled() {
    grep -qiE '^[[:space:]]*ffi\.enable[[:space:]]*=[[:space:]]*"?(on|1|true|yes)"?[[:space:]]*$' "$1"
}

# ffi.enable = On, so a web request may use FFI. Post-quantum key sealing
# goes through ML-KEM, which PHP reaches only through FFI to OpenSSL 3.5
# (MlKem768); at PHP's default, `preload`, only the CLI could. Idempotent: a
# php.ini that already says On is not written. An existing ffi.enable line is
# rewritten in place; otherwise the line goes under the commented default, or
# under an [ffi] section appended at the end. A symlinked php.ini is written
# through, never replaced by a copy. A write that fails is not an error here:
# the caller checks host_files_ffi_enabled() afterwards.
host_files_ensure_ffi_enable() {
    local ini="$1"
    [[ -f "${ini}" ]] || return 0
    host_files_ffi_enabled "${ini}" && return 0
    if grep -qE '^[[:space:]]*ffi\.enable[[:space:]]*=' "${ini}"; then
        sed -i --follow-symlinks -E 's/^[[:space:]]*ffi\.enable[[:space:]]*=.*$/ffi.enable = On/' "${ini}" 2>/dev/null || true
    elif grep -qE '^;[[:space:]]*ffi\.enable[[:space:]]*=' "${ini}"; then
        sed -i --follow-symlinks -E '0,/^;[[:space:]]*ffi\.enable[[:space:]]*=.*$/s//&\nffi.enable = On/' "${ini}" 2>/dev/null || true
    else
        printf '\n[ffi]\nffi.enable = On\n' >> "${ini}" 2>/dev/null || true
    fi
    return 0
}

# certbot's Apache installer edits the vhosts the platform renders: on every
# renewal ApacheConfigurator._deploy_cert adds `Include /etc/letsencrypt/options-ssl-apache.conf`
# wherever the line is missing, and older installs also got its http->https
# redirect block. The templates state both themselves, so the edit only ever
# made a vhost stop matching its render. The renewal conf is where certbot
# decides to do that (`installer = apache`); with `installer = None` it writes
# the certificate files and runs the hook, which is all a renewal has to do.
#
# $1 = one lineage's renewal conf. Idempotent: a second run changes nothing.
# The first run that changes something keeps a copy beside the file (a name
# not ending in .conf, so certbot never reads it as a lineage). A renew_hook
# already there is the owner's and is left alone.
host_files_heal_renewal_conf() {
    local conf="$1" tmp changed=0
    [[ -f "${conf}" ]] || return 0
    tmp="$(mktemp)"
    cp "${conf}" "${tmp}"
    if grep -qE '^[[:space:]]*installer[[:space:]]*=[[:space:]]*apache[[:space:]]*$' "${tmp}"; then
        sed -i -E 's/^([[:space:]]*installer[[:space:]]*=[[:space:]]*)apache[[:space:]]*$/\1None/' "${tmp}"
        changed=1
    fi
    if grep -q '^\[renewalparams\]' "${tmp}" \
       && ! grep -qE '^[[:space:]]*renew_hook[[:space:]]*=' "${tmp}"; then
        sed -i '/^\[renewalparams\]/a renew_hook = systemctl reload apache2' "${tmp}"
        changed=1
    fi
    if [[ "${changed}" == 1 ]]; then
        if ! ls "${conf}".before-render.* >/dev/null 2>&1; then
            cp -p "${conf}" "${conf}.before-render.$(date -u +%Y%m%d%H%M%S)" 2>/dev/null || true
        fi
        cat "${tmp}" > "${conf}"
        echo "renewal: ${conf} says installer = None with a reload hook; certbot will not edit a vhost again"
    fi
    rm -f "${tmp}"
    return 0
}

# Every lineage on the machine that renews through Apache (its installer or its
# authenticator is apache). The rule belongs to the machine, not to one site: a
# lineage whose name no site's vhost file or DOMAIN_NAME carries
# (demo.getjoinery.com, served for joinerydemo) was never reached while each
# site healed only its own, and a Docker host's proxy vhosts are rendered by
# install.sh alone. A lineage issued another way (webroot, DNS) is not touched.
host_files_heal_renewal_confs() {  # $1 the letsencrypt directory
    local conf
    for conf in "${1:-/etc/letsencrypt}"/renewal/*.conf; do
        [[ -f "${conf}" ]] || continue
        grep -qE '^[[:space:]]*(installer|authenticator)[[:space:]]*=[[:space:]]*apache[[:space:]]*$' "${conf}" || continue
        host_files_heal_renewal_conf "${conf}"
    done
    return 0
}

# The release verification keys (specs/package_signing.md WP1) and the release
# log's keys (spec release_transparency, D5, D6). Root puts code on a box only
# after PackageSignature has matched the package against the keys in
# config/release_verify_keys and, where the log is required, found its release
# statement in the public log by the keys in config/release_statement_keys and
# config/transparency_log_keys. All three come from the agent bundle's manifest
# in the tree: root-owned, installed by root, derived from the repository's
# release_keys/ and nothing else (release_keys, statement_keys, log_keys; the
# release file also takes signing_public_key, the key the agent binary was
# built with). Each is written when absent and appended when the bundle
# carries a line the file lacks, never replaced - a key from an earlier bundle
# survives, so what was signed or logged under it keeps verifying. root:root
# 0644 so the pool can read them and nobody but root can write them
# (PackageSignature refuses a key file anyone else could have written).
#
# config/release_log_required (D6) is created here once the node holds a
# statement key and a log key, never before: a node required to check the log
# with no key to check it by would refuse every release. It is never removed,
# and not created when config/release_log_optional exists - a fork owner's
# opt-out, which nothing writes. Monotone: a release can only tighten.
#
# A node that holds config/release_trust (written by root from a verdict,
# PackageSignature::persistProvenKeys) has its release and statement keys from
# that record, and they are left alone here: only the log keys are appended.
#
# The converger calls this on every tick; _site_init.sh calls it before a
# fresh site installs its plugin bundle, whose packages are verified against
# these keys.
_host_files_append_key_lines() {  # $1 file, $2 label, then the lines
    local file="$1" label="$2" line added=0
    shift 2
    for line in "$@"; do
        [[ -n "${line}" ]] || continue
        if [[ -f "${file}" ]] && grep -qxF "${line}" "${file}" 2>/dev/null; then
            continue
        fi
        if printf '%s\n' "${line}" >> "${file}" 2>/dev/null; then
            added=$((added + 1))
        else
            echo "release key: WARNING - could not write ${file}" >&2
            return 0
        fi
    done
    if [[ -f "${file}" ]]; then
        # Asserted every time, so a sweep that loosened it is undone here
        # rather than at the next converge.
        chown root:root "${file}" 2>/dev/null || true
        chmod 644 "${file}" 2>/dev/null || true
    fi
    if (( added > 0 )); then
        echo "release key: config/$(basename "${file}") carries ${added} new ${label} from the agent bundle"
    fi
    return 0
}

host_files_write_release_verify_keys() {  # $1 the site root
    local site_root="$1"
    [[ "$(id -u)" == "0" ]] || return 0
    local manifest="${site_root}/public_html/agent_dist/manifest.json"
    [[ -f "${manifest}" ]] || return 0
    [[ -d "${site_root}/config" ]] || return 0
    command -v php >/dev/null 2>&1 || return 0
    local lines
    lines="$(php -r '
        $m = json_decode((string)@file_get_contents($argv[1]), true);
        if (!is_array($m)) { exit(0); }
        $release = array();
        foreach (array_merge(array((string)($m["signing_public_key"] ?? "")), is_array($m["release_keys"] ?? null) ? $m["release_keys"] : array()) as $k) {
            $raw = base64_decode(trim((string)$k), true);
            if ($raw !== false && strlen($raw) === 32) { $release[base64_encode($raw)] = true; }
        }
        foreach (array_keys($release) as $k) { echo "R " . $k . "\n"; }
        foreach (is_array($m["statement_keys"] ?? null) ? $m["statement_keys"] : array() as $k) {
            $der = base64_decode(trim((string)$k), true);
            $pem = $der === false ? "" : "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
            $key = $pem === "" ? false : @openssl_pkey_get_public($pem);
            $d = $key === false ? false : openssl_pkey_get_details($key);
            if ($d && ($d["type"] ?? null) === OPENSSL_KEYTYPE_EC && ($d["ec"]["curve_name"] ?? "") === "prime256v1") {
                echo "S " . base64_encode($der) . "\n";
            }
        }
        foreach (is_array($m["log_keys"] ?? null) ? $m["log_keys"] : array() as $p) {
            $origin = (string)($p["origin"] ?? "");
            $der = base64_decode(trim((string)($p["key"] ?? "")), true);
            if (preg_match("/^[a-z0-9.-]+$/", $origin) && $der !== false && strlen($der) === 44) {
                echo "L " . $origin . " " . base64_encode($der) . "\n";
            }
        }
    ' "${manifest}" 2>/dev/null || true)"
    [[ -n "${lines}" ]] || return 0

    local -a release=() statement=() log=()
    local kind rest
    while IFS=' ' read -r kind rest; do
        case "${kind}" in
            R) release+=("${rest}") ;;
            S) statement+=("${rest}") ;;
            L) log+=("${rest}") ;;
        esac
    done <<< "${lines}"

    # Once a verdict has recorded the trusted set (config/release_trust,
    # specs/release_key_rotation.md R1, F3), the release and statement keys
    # are that record's: changed only by a release the set's authority signed,
    # never from a bundle manifest any installed release could have put here.
    if [[ -f "${site_root}/config/release_trust" ]]; then
        chown root:root "${site_root}/config/release_trust" "${site_root}/config/release_verify_keys" \
            "${site_root}/config/release_statement_keys" 2>/dev/null || true
        chmod 644 "${site_root}/config/release_trust" "${site_root}/config/release_verify_keys" \
            "${site_root}/config/release_statement_keys" 2>/dev/null || true
    else
        _host_files_append_key_lines "${site_root}/config/release_verify_keys" "release key(s)" "${release[@]+"${release[@]}"}"
        _host_files_append_key_lines "${site_root}/config/release_statement_keys" "statement key(s)" "${statement[@]+"${statement[@]}"}"
    fi
    _host_files_append_key_lines "${site_root}/config/transparency_log_keys" "log key(s)" "${log[@]+"${log[@]}"}"

    local required="${site_root}/config/release_log_required"
    if [[ ! -f "${required}" && ! -f "${site_root}/config/release_log_optional" ]] \
       && [[ -s "${site_root}/config/release_statement_keys" && -s "${site_root}/config/transparency_log_keys" ]]; then
        if : > "${required}" 2>/dev/null; then
            chown root:root "${required}" 2>/dev/null || true
            chmod 644 "${required}" 2>/dev/null || true
            echo "release log: config/release_log_required written - this machine now installs only releases in the public log"
        else
            echo "release log: WARNING - could not write ${required}" >&2
        fi
    elif [[ -f "${required}" ]]; then
        chown root:root "${required}" 2>/dev/null || true
        chmod 644 "${required}" 2>/dev/null || true
    fi
}

# True when the php.ini at $1 holds allow_url_fopen off: at least one
# uncommented allow_url_fopen line, and every one of them an Off form (a
# trailing "; comment" allowed). PHP keeps the last line, so one line that is
# anything else means it is not held.
host_files_url_open_off() {
    local lines
    lines="$(grep -iE '^[[:space:]]*allow_url_fopen[[:space:]]*=' "$1" 2>/dev/null)" || return 1
    ! grep -qviE '^[[:space:]]*allow_url_fopen[[:space:]]*=[[:space:]]*"?(off|0|false|no)"?[[:space:]]*(;.*)?$' <<< "${lines}"
}

# The files beside the php.ini of the PHP-FPM folder $1 that turn
# allow_url_fopen back on, one a line: a conf.d settings file, or a pool's
# php_admin_value, php_admin_flag, php_value or php_flag. They are an owner's
# files; the caller names them and changes none.
host_files_url_open_overrides() {
    local f
    for f in "$1"/conf.d/*.ini; do
        [[ -f "${f}" ]] || continue
        grep -qviE '=[[:space:]]*"?(off|0|false|no)"?[[:space:]]*(;.*)?$' \
            < <(grep -iE '^[[:space:]]*allow_url_fopen[[:space:]]*=' "${f}" 2>/dev/null | tail -n 1) && printf '%s\n' "${f}"
    done
    for f in "$1"/pool.d/*.conf; do
        [[ -f "${f}" ]] || continue
        grep -qviE '=[[:space:]]*"?(off|0|false|no)"?[[:space:]]*(;.*)?$' \
            < <(grep -iE '^[[:space:]]*php_(admin_)?(value|flag)\[[[:space:]]*allow_url_fopen[[:space:]]*\][[:space:]]*=' "${f}" 2>/dev/null) \
            && printf '%s\n' "${f}"
    done
    return 0
}

# allow_url_fopen = Off, for web PHP only (the caller hands an FPM php.ini;
# command-line PHP keeps PHP's default). PHP's default is On, under which
# file_get_contents(), fopen(), copy() and their like open http://, https://
# and ftp:// addresses: a file name an attacker reaches becomes a fetch from
# anywhere, past every address check the platform's own fetches go through.
# The platform fetches with curl, which this does not touch; sockets (mail,
# TLS) are not touched either. Idempotent, written as
# host_files_ensure_upload_progress_off() writes: every existing line
# rewritten in place, otherwise under the commented default, otherwise under
# a [PHP] section appended at the end. A write that fails is not an error
# here: the caller checks afterwards.
host_files_ensure_url_open_off() {
    local ini="$1"
    [[ -f "${ini}" ]] || return 0
    host_files_url_open_off "${ini}" && return 0
    if grep -qE '^[[:space:]]*allow_url_fopen[[:space:]]*=' "${ini}"; then
        sed -i --follow-symlinks -E 's/^[[:space:]]*allow_url_fopen[[:space:]]*=.*$/allow_url_fopen = Off/' "${ini}" 2>/dev/null || true
    elif grep -qE '^;[[:space:]]*allow_url_fopen[[:space:]]*=' "${ini}"; then
        sed -i --follow-symlinks -E '0,/^;[[:space:]]*allow_url_fopen[[:space:]]*=.*$/s//&\nallow_url_fopen = Off/' "${ini}" 2>/dev/null || true
    else
        printf '\n[PHP]\nallow_url_fopen = Off\n' >> "${ini}" 2>/dev/null || true
    fi
    return 0
}

# A file under a folder that is not root's - a PostgreSQL cluster's settings
# folder above all: /etc/postgresql, the version folder, the cluster folder and
# its conf.d are all the database user's - is read, written and removed as
# that folder's owner, never by root. The owner can put a link where root is
# about to act, at the file or at any folder above it: root writing through it
# makes or overwrites whatever the link names, a chown through it hands that
# file over, a remove through it removes a file elsewhere, and root reading
# through it copies a file the owner may not see into one it may. Done as the
# owner, the act reaches nothing that account could not already reach, so the
# account is the defence and the link checks are tidiness.
#
# The account is taken from the whole path: from FILE's folder up to /, the
# first folder (or link) that is not root's names it. A path that is root's all
# the way up is acted on as the caller. A link on the way that is not root's is
# refused outright, and so is a folder whose owner has no account name.
host_files_path_owner() {  # FOLDER -> the account on stdout (nothing: as the caller); 1 when a link not root's is on the way
    local d="$1" owner found=""
    while :; do
        if [[ -e "${d}" || -L "${d}" ]]; then
            owner="$(stat -c %U "${d}" 2>/dev/null)"
            if [[ -L "${d}" && "${owner}" != root ]]; then
                return 1
            fi
            # An owner with no account name (a number nobody holds here: a
            # removed account, a container's remapped one) cannot be acted as,
            # and is not root: refused, never acted on as root.
            if [[ -z "${owner}" || "${owner}" == UNKNOWN ]]; then
                return 1
            fi
            if [[ -z "${found}" && "${owner}" != root ]]; then
                found="${owner}"
            fi
        fi
        [[ "${d}" == / || "${d}" == . || -z "${d}" ]] && break
        d="$(dirname "${d}")"
    done
    [[ "$(id -u)" == 0 ]] && printf '%s' "${found}"
    return 0
}

# Write stdin to FILE, mode MODE (644), making FILE's folder (755) when it is
# missing. The owner writes a new file beside it and moves that into place,
# which also replaces a file root wrote there earlier. A link in FILE's place
# is refused (1), nothing written.
host_files_owner_write() {  # FILE [MODE]
    local file="$1" mode="${2:-644}" dir owner
    dir="$(dirname "${file}")"
    [[ ! -L "${file}" && ! -d "${file}" ]] || return 1
    owner="$(host_files_path_owner "${dir}")" || return 1
    if [[ -n "${owner}" ]]; then
        runuser -u "${owner}" -- sh -c 'umask 077
            [ -d "$3" ] || mkdir -m 755 "$3" || exit 1
            rm -f -- "$1.joinery-new" && cat > "$1.joinery-new" && chmod "$2" "$1.joinery-new" && mv -fT -- "$1.joinery-new" "$1"' sh "${file}" "${mode}" "${dir}"
    else
        [[ -d "${dir}" ]] || mkdir -m 755 "${dir}" || return 1
        ( umask 077; cat > "${file}" && chmod "${mode}" "${file}" )
    fi
}

# FILE's text on stdout, read as the owner. A link is refused (1).
host_files_owner_read() {  # FILE
    local file="$1" owner
    [[ -f "${file}" && ! -L "${file}" ]] || return 1
    owner="$(host_files_path_owner "$(dirname "${file}")")" || return 1
    if [[ -n "${owner}" ]]; then
        runuser -u "${owner}" -- cat -- "${file}" </dev/null
    else
        cat -- "${file}"
    fi
}

# Remove FILE (a file or a link, never a folder) as the owner. 0 when it is gone.
host_files_owner_remove() {  # FILE
    local file="$1" owner
    [[ -e "${file}" || -L "${file}" ]] || return 0
    owner="$(host_files_path_owner "$(dirname "${file}")")" || return 1
    if [[ -n "${owner}" ]]; then
        runuser -u "${owner}" -- rm -f -- "${file}" </dev/null
    else
        rm -f -- "${file}"
    fi
}

# Remove the empty folder DIR as the owner. A folder that is not empty stays (1).
host_files_owner_rmdir() {  # DIR
    local dir="$1" owner
    [[ -d "${dir}" && ! -L "${dir}" ]] || return 1
    owner="$(host_files_path_owner "$(dirname "${dir}")")" || return 1
    if [[ -n "${owner}" ]]; then
        runuser -u "${owner}" -- rmdir -- "${dir}" </dev/null 2>/dev/null
    else
        rmdir -- "${dir}" 2>/dev/null
    fi
}

# PostgreSQL's connection logging for one cluster, written to the conf.d file
# $1: who connected and from where (%h is the client address), without which
# a sign-in that worked leaves no trace. The text install.sh writes at a first
# install; housekeeping writes it where a cluster has none (one made later:
# an OS upgrade's pg_upgradecluster copies no conf.d).
host_files_write_pg_logging() {
    host_files_owner_write "$1" << 'PGLOG'
# Managed by Joinery install.sh. Overwritten on reinstall.
# Attribution for connection attempts: %h is the client address.
log_connections = on
log_disconnections = off
log_line_prefix = '%m [%p] %q%u@%d %h '
PGLOG
}
