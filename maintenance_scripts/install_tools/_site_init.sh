#!/usr/bin/env bash
# _site_init.sh - Internal site initialization
# VERSION: 3.39 - The install file is read before anything is made of it (_dump_check.php, as a restore reads a
#                 backup) and loaded as the site's own database user, in one transaction; a load that fails takes the
#                 database this run made away again, so the next run starts from the beginning
# VERSION: 3.38 - An install with no fix_permissions.sh beside it stops: what it did instead gave the web user the code
# VERSION: 3.37 - the site's tables are read and written as the site's own database user (_site_db.sh)
# VERSION: 3.36 - sets umask 022 first (see install.sh 3.74)
#                 A password that could not be set is recorded in config/admin_password_not_set, which fails the
#                 install; any later run that finds user 1 still locked sets it (--admin-password-only does only that)
# VERSION: 3.35 - JOINERY_BETA_ROOT_ACCESS is no longer read: no setting offers emergency root access
#                 (specs/remove_emergency_root_access.md)
# VERSION: 3.34 - An install from a release (RELEASE_MANIFEST lists the installed VERSION file) records the version it put down as
#                 upgrade_received_version, so a site that has not upgraded yet can pass its release on
# VERSION: 3.33 - In a container the first boot's inputs are read from /etc/joinery/first_boot_inputs, a root-only
#                 file install.sh puts there before the container starts, and the file is deleted once
#                 the site's config is written. They are no part of the container's environment, and cron,
#                 which this run starts in a container, is started with none of this run's.
# VERSION: 3.32 - The check that the database loaded asks only for theme_template: blog_active is the Joinery Blog
#                plugin's setting, seeded when that plugin is on, so a fresh database has none
# VERSION: 3.31 - A required theme that did not install is recorded as themes=failed: (which, why, the re-run), from
#                the bundle tool, which fetches it; a run whose only failure was a theme no longer records plugins=failed
# VERSION: 3.30 - A bundle that did not install is recorded as plugins=failed: in install_services.txt (which plugins,
#                why, and the command that runs it again), so the install summary and the wizard say it
# VERSION: 3.29 - With no --mail-hostname, a bare-metal site with its own mail server receives at its own domain
#                 (mailbox_mail_hostname = DOMAIN), so the MX record has a name to point at (B10)
# VERSION: 3.28 - No postgres password: root signs in as postgres by peer (_pg_admin.sh,
#                 specs/postgres_superuser_peer_auth.md). The PASSWORD positional and JOINERY_DB_PASSWORD
#                 are accepted and not used; a machine not yet switched over signs in with the password it had.
# VERSION: 3.27 - The site config is never given the postgres superuser password: it is written with an empty one
#                 and site_db_role.sh points it at the site's own role. A run that stopped between the two left the
#                 superuser password readable by the web server. A kept config is no longer given this run's
#                 password either (_set_site_config_password.php is gone): site_db_role.sh connects with this
#                 run's PGPASSWORD and rewrites the pair, so a stale password there is never used (3.18's B65)
# VERSION: 3.26 - JOINERY_ADMIN_FIRST_NAME / _LAST_NAME / _TIMEZONE name the admin account for its owner
# VERSION: 3.27 - A bare-metal install's first update_database runs as www-data, never as root: it loads
#                 the bundle's plugin code. The site's folders are given to the web user before it, and
#                 the run gets a clean environment: the install's carries its keys and passwords.
#                 The email setup tool runs the same way (it loads the active plugins' DNS drivers), with
#                 its four inputs handed over on standard input; the plugin bundle tool is root's for the
#                 fetch and hands each plugin's install and activation to the web user itself.
# VERSION: 3.26 - JOINERY_SERVICES_URL (install.sh site --services-url) writes services_url: where the site buys email
#                 and backup storage; JOINERY_MAIL_HOSTNAME (--mail-hostname) writes mailbox_mail_hostname
# VERSION: 3.25 - JOINERY_NO_MANAGER_BACKUPS=1 (install.sh site --no-manager-backups) writes manager_backups = none
# VERSION: 3.24 - JOINERY_NO_MAIL_SERVER=1 (install.sh site --no-mail-server) writes local_mail_server = none in a
#                bare-metal site's config: no mail server here, mail arrives through a relay
# VERSION: 3.23 - The site gets its own database role (site_db_role.sh): the website connects as joinery_{site},
#                 which owns the database and nothing else; the postgres pair goes to the root-only
#                 config/db_admin.php (mail_access_hardening WP4)
# VERSION: 3.22 - The seeded admin is user 1, username admin, with no email (spec optional_username):
#                found by id, never by an address; with no JOINERY_ADMIN_EMAIL, or one the account
#                refuses, it stays username-only instead of taking admin@example.com
# VERSION: 3.21 - JOINERY_BETA_ROOT_ACCESS=1 (install.sh site --beta-root-access) writes beta_root_access_offered = 1:
#                 the setup wizard offers the emergency root access checkbox (spec beta_break_glass_root_access 4.1)
# VERSION: 3.20 - An admin address the account refuses (a domain with no mail and no website) no longer leaves the
#                 seeded default password: the password goes on alone under the seeded address, the refusal is said,
#                 and the credentials file names the address to sign in with, a supplied password's too (B105)
# VERSION: 3.19 - Says so when a kept config's password could not be checked (reviewer2)
# VERSION: 3.18 - A config kept from an earlier run gets this run's database password when that one
#                 reaches the database (_set_site_config_password.php); a run after a failed first
#                 one built the database against a stale password and the site answered 500 (B65).
# VERSION: 3.17 - A theme that could not be installed signed is said truly: the site serves core's own
#                 pages until it is, and a copy's restore brings the site's own themes (B56 made that so)
# VERSION: 3.16 - A companion test site (install.sh site --with-test-site's <site>_test) makes no
#                 test site of its own: its vhost is rendered by _vhost_render.sh without the
#                 template's test-site host, and no <site>_test_test folders or logs bind are made
#                 (one_data_root B1).
# VERSION: 3.15 - A new site whose active theme is not on disk installs it at first boot through
#                 utils/install_extension.php, which installs only a package that verifies against
#                 the release keys this tree carries: a site built from its release tree alone
#                 (install.sh --release-tree-only, a copy onto a host) fetched no theme, and routing
#                 serves nothing without one (specs/site_container_engine.md D9, reviewer2 WP5 R1).
# VERSION: 3.14 - On an encrypted data root the site's config/ is on it too, moved in before
#                 anything here writes into it (specs/hosted_data_promise_disk_encryption.md D9).
# VERSION: 3.13 - On a host with a data root, a bare-metal site's uploads, static_files, storage,
#                 backups, logs and cache (and its test site's logs) are bind mounts of
#                 /srv/joinery/sites/<site>/<folder>, made before anything is put in them
#                 (specs/one_data_root.md WP2, D1). A site already holding data keeps it where it is.
# VERSION: 3.12 - JOINERY_ADMIN_PASSWORD_SHOWN=1 marks a supplied password as one a management node
#                 generated and shows on a page: it is replaced at first sign-in like a generated one
# VERSION: 3.11 - JOINERY_OUTBOUND_NOTICE_GB (install.sh site --outbound-notice-gb) is the
#                 monthly outbound notice's figure, outbound_monthly_notice_gb
#                 (specs/node_outbound_and_transfer.md WP5)
# VERSION: 3.10 - The Clone path is gone: no --clone-from, --clone-key or JOINERY_CLONE_KEY, and
#                 no clone block; a site moves to a new server by a site copy (specs/site_copy.md WP9)
# VERSION: 3.9 - A bare-metal install runs update_database once, after the plugin bundle, so a
#                new site has its sealed-secret registry, key canary and file signing key
#                (specs/site_copy.md B29). A container already runs it at every start.
# VERSION: 3.8 - The bare-metal vhost is rendered with no address: the template answers on any
#                address (default_virtualhost.conf 2.08, specs/site_copy.md B25)
# VERSION: 3.7 - The release verification key is written before the plugin bundle installs:
#               every package in it is verified against that key, and on a fresh site
#               nothing had written it yet, so the bundle was refused on every install.
# VERSION: 3.6 - A clone's export key is read from JOINERY_CLONE_KEY, and reaches curl in a
#                0600 header file and openssl in a 0600 key file, both removed on exit. It
#                was an argument to this script, to every curl and to openssl, where any
#                process on the machine could read it. --clone-key is still accepted.
# VERSION: 3.5 - A clone's database load stops at the first SQL error (ON_ERROR_STOP) and says
#                what psql said: it ran without it, with stderr discarded, so a load that
#                half-applied logged "Database cloned successfully". A dump from a newer
#                PostgreSQL than this server is refused before any of it is loaded.
# VERSION: 3.4 - The logrotate file and the cron entry come from site_housekeeping.sh, the core
#                installer the host timer also runs (specs/agent_recipes_and_vocabulary.md).
# VERSION: 3.3 - The sending provider is detected from the key when none is named.
# VERSION: 3.2 - Three optional services a fresh site can be handed at install,
#                honoured here so every path that reaches this script - bare
#                metal, Docker, the Linode StackScript - takes the same inputs:
#                a DNS credential kept for the mail records (JOINERY_DNS_CREDENTIAL),
#                a sending key that sets email up (JOINERY_MAIL_API_KEY), and a
#                bucket that becomes the backup target (JOINERY_BACKUP_*). The
#                outcomes are written to config/install_services.txt for the
#                closing summary, and the credentials file's first-task advice
#                says email is done when it is.
# VERSION: 3.1 - The secret_box_key generator comes from _config_secrets.sh,
#                shared with the root moments that mint it on a site older than
#                the key. The web side no longer writes config at all
#                (specs/read_only_tree.md).
# VERSION: 3.0 - A password the owner chose on the deploy form (JOINERY_ADMIN_PASSWORD)
#                is not marked for change at first login; only a generated one is.
# VERSION: 2.9 - Globalvars_site.php is filled by _write_site_config.php, so the
#                database password can be any string. sed needed its own escaping
#                and the result still had to parse as PHP; the union of the two
#                alphabets is where "never use ' \ $ ! in a password" came from.
# VERSION: 2.8 - a database that cannot be created, or a schema that cannot be
#                loaded, reports what PostgreSQL actually said. Both calls sent
#                stderr to /dev/null, so an authentication failure surfaced only
#                as "Failed to load database schema" with no cause anywhere.
# VERSION: 2.7 - creates the cache directory the code actually reads
#                ({site root}/cache/static_pages, not public_html/cache), and
#                writes the scheduled-task cron file only on bare metal — in a
#                container the start command owns it, since /etc/cron.d does
#                not survive a rebuild and this script runs once.
# VERSION: 2.6 - the database password may arrive in JOINERY_DB_PASSWORD instead
#                of argv, which is world-readable through ps for the life of
#                the process. The positional is still accepted.
# VERSION: 2.5 - create_config_file refuses to overwrite an existing
#                Globalvars_site.php. It generates a fresh secret_box_key, so a
#                re-run over a live site orphaned every secret encrypted at rest
#                while leaving the database intact.
# VERSION: 2.4 - Core half of spec linode_stackscript: honour JOINERY_ADMIN_EMAIL
#                so the admin account is recoverable by email from the start;
#                record upgrade_source as whatever endpoint this install came
#                from; install the default plugin bundle on fresh sites; point
#                the operator at email setup, which is the first thing a new
#                deployment needs and the thing that makes lockout recoverable.
# VERSION: 2.3 - Replace the seeded admin password with a per-site one on every
#                fresh install. Honours JOINERY_ADMIN_PASSWORD for unattended
#                installers; otherwise generates one and writes it to
#                config/admin_credentials.txt (mode 600).
# VERSION: 2.2 - Generate secret_box_key for SecretBox (secrets at rest) on install
#
# Called by install.sh and Dockerfile CMD
# Do not call directly - use install.sh site instead
#
# Usage (internal):
#   ./_site_init.sh SITENAME "" DOMAIN [OPTIONS]
#
# The second positional is where a database password once went. It is not used
# (root signs in as postgres by peer) but its slot stays, since three
# positionals are consumed before the option loop.
#
# Options:
#   --activate THEME       Set active theme
#   --docker-mode          Running inside Docker container (skips virtualhost, serve.php)
#   --skip-db-validation   Skip default admin/settings validation
#   -q, --quiet            Suppress most output
#
# Environment (all optional; secrets travel here, never on argv):
#   JOINERY_ADMIN_EMAIL      the admin account's address
#   JOINERY_ADMIN_PASSWORD   the admin password the owner chose (else generated)
#   JOINERY_INSTALL_BUNDLE   plugin bundle, default personal; none skips it
#   JOINERY_DNS_CREDENTIAL   a DNS credential kept for the wizard's one publish
#                            of the mail records, as the JSON object
#                            utils/install_dns_credential.php takes:
#                            {"driver":"linode","credential":{"access_token":"..."}}
#   JOINERY_MAIL_API_KEY     a sending provider's API key: email is set up now
#                            (utils/install_mail_provider.php). The provider is
#                            detected from the key unless JOINERY_MAIL_PROVIDER
#                            names it; JOINERY_MAIL_FROM (default derived)
#                            alongside
#   JOINERY_BACKUP_BUCKET    a bucket that becomes the scheduled backup target
#   JOINERY_BACKUP_KEY_ID    (utils/install_backup_target.php), with
#   JOINERY_BACKUP_KEY       JOINERY_BACKUP_PROVIDER (b2 default, or any in
#                            StorageProvider) and JOINERY_BACKUP_REGION or
#                            JOINERY_BACKUP_ENDPOINT where the provider asks
#   JOINERY_OUTBOUND_NOTICE_GB  the monthly outbound notice's figure in GB
#                            (outbound_monthly_notice_gb; 0 turns it off)

set -e
set +H  # Disable history expansion (prevents ! in passwords from being interpreted)

# What is made here is read by www-data; a restrictive umask (077) made it root-only (see install.sh 3.74).
umask 022

# Get script directory for finding template files
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# =============================================================================
# ARGUMENT PARSING
# =============================================================================

SITENAME="$1"
DOMAIN="$3"
shift 3 || true

# Defaults
DOCKER_MODE=false
ADMIN_PASSWORD_ONLY=false
ACTIVATE_THEME=""
QUIET=false
SKIP_DB_VALIDATION=false

# Parse options
while [[ $# -gt 0 ]]; do
    case $1 in
        --docker-mode)
            DOCKER_MODE=true
            ;;
        --admin-password-only)
            ADMIN_PASSWORD_ONLY=true
            ;;
        --activate)
            ACTIVATE_THEME="$2"
            shift
            ;;
        --skip-db-validation)
            SKIP_DB_VALIDATION=true
            ;;
        -q|--quiet)
            QUIET=true
            ;;
        *)
            echo "Unknown option: $1" >&2
            exit 1
            ;;
    esac
    shift
done

# =============================================================================
# FIRST BOOT INPUTS (container)
# =============================================================================

# In a container, what the install's owner chose (the admin password, the mail
# and backup keys, the upgrade source) is in a root-only file install.sh put
# here before the container started: NAME=value, one to a line, the value
# everything after the first = sign. Read as data, never run. It is deleted once
# the site's config is written (below), which is also when a restarted
# container stops running this script; a first boot that stopped before then
# finds it again.
FIRST_BOOT_INPUTS="/etc/joinery/first_boot_inputs"
if [ "$DOCKER_MODE" = true ] && [ -f "$FIRST_BOOT_INPUTS" ]; then
    while IFS= read -r _input || [ -n "$_input" ]; do
        _input_name="${_input%%=*}"
        [ "$_input_name" != "$_input" ] || continue
        case "$_input_name" in
            UPGRADE_SERVER|JOINERY_*)
                if [[ "$_input_name" =~ ^[A-Z][A-Z0-9_]*$ ]]; then export "${_input_name}=${_input#*=}"; fi ;;
        esac
    done < "$FIRST_BOOT_INPUTS"
    unset _input _input_name
fi

# =============================================================================
# HELPER FUNCTIONS
# =============================================================================

log() {
    if [ "$QUIET" = false ]; then
        echo "$1"
    fi
}

# A bare-metal site's data on the host's data root (specs/one_data_root.md
# D1): each folder a bind mount of /srv/joinery/sites/<dir>/<folder>, made
# before anything is put in it. A host with no data root keeps the folders in
# the site directory. A site with any folder already holding data keeps every
# one where it is - moving data is joinery_data_root.sh migrate's - so a site
# is never half on the data root. A declared data root that is not mounted
# stops the install: a folder made now would be on the root disk.
site_data_on_data_root() {  # SITE_DIR_NAME FOLDER...
    local name="$1" dir rc=0 d held=""
    shift
    dir="/var/www/html/${name}"
    bash "${SCRIPT_DIR}/joinery_data_root.sh" check >/dev/null 2>&1 || rc=$?
    case "$rc" in
        0) ;;
        2) return 0 ;;
        *) log_error "This host's data root is not mounted: $(bash "${SCRIPT_DIR}/joinery_data_root.sh" check 2>&1 | sed 's/^joinery_data_root: //')"
           log_error "The site's data would be made on the root disk; nothing more was done (joinery_data_root.sh status says why)"
           exit 1 ;;
    esac
    for d in "$@"; do
        if [ -d "$dir/$d" ] && ! findmnt -n --mountpoint "$dir/$d" >/dev/null 2>&1 \
            && [ -n "$(ls -A "$dir/$d" 2>/dev/null)" ]; then
            held="${held} ${d}"
        fi
    done
    if [ -n "$held" ]; then
        log "${name}'s data stays in ${dir}: it already holds data in${held} (joinery_data_root.sh migrate moves it)"
        return 0
    fi
    for d in "$@"; do
        bash "${SCRIPT_DIR}/joinery_data_root.sh" bind "sites/${name}/${d}" "$dir/$d" >/dev/null \
            || { log_error "$dir/$d could not be put on the data root (above)"; exit 1; }
    done
    log "${name}'s data is on the data root (/srv/joinery/sites/${name})"
}

# On an encrypted data root, config/ is on it too, before anything here
# writes into it (specs/hosted_data_promise_disk_encryption.md D9): what the
# release put there already moves in with it, and every key written later
# lands encrypted because of where it is written. A plain data root keeps
# config/ on the root disk.
site_config_on_data_root() {  # SITE_DIR_NAME
    local name="$1" dir
    dir="/var/www/html/${name}"
    grep -q '^backing=luks-' /etc/joinery/data_root 2>/dev/null || return 0
    mkdir -p "$dir/config"
    bash "${SCRIPT_DIR}/joinery_data_root.sh" move-in "sites/${name}/config" "$dir/config" >/dev/null \
        || { log_error "$dir/config could not be put on the encrypted data root (above); its keys would be written to the root disk, so nothing more was done"; exit 1; }
    log "${name}'s config is on the encrypted data root"
}

log_error() {
    echo "ERROR: $1" >&2
}

# =============================================================================
# VALIDATION
# =============================================================================

if [ -z "$SITENAME" ] || [ -z "$DOMAIN" ]; then
    log_error "Usage: _site_init.sh SITENAME \"\" DOMAIN [OPTIONS]"
    log_error "This script is for internal use only. Use install.sh site instead."
    exit 1
fi

if [ "$EUID" -ne 0 ]; then
    log_error "This script must be run as root"
    exit 1
fi

# =============================================================================
# CONFIGURATION
# =============================================================================

SITE_ROOT="/var/www/html/$SITENAME"

# Template files location
GLOBALVARS_TEMPLATE="${SCRIPT_DIR}/default_Globalvars_site.php"

# The per-site secrets that live in config/, and the one definition of how each
# is minted - shared with _plugin_installers_start.sh so an install and a root
# moment produce identical keys.
# shellcheck source=_config_secrets.sh
. "${SCRIPT_DIR}/_config_secrets.sh"
VIRTUALHOST_TEMPLATE="${SCRIPT_DIR}/default_virtualhost.conf"
SQL_RESTORE="${SCRIPT_DIR}/joinery-install.sql.gz"

# Verify required files exist
for file in "$GLOBALVARS_TEMPLATE" "$SQL_RESTORE"; do
    # The admin password alone needs neither: the site is already made.
    [ "$ADMIN_PASSWORD_ONLY" = true ] && continue
    if [ ! -f "$file" ]; then
        log_error "Required file not found: $file"
        exit 1
    fi
done

# =============================================================================
# ADMIN PASSWORD
# =============================================================================
#
# The seeded admin account (user 1) carries a locked password ('!'): nobody can
# sign in until this step gives it one. It runs on a new database, and again on
# any later run that finds the account still locked, so an install that could
# not set the password is put right by running it again.
ADMIN_EMAIL="${JOINERY_ADMIN_EMAIL:-}"
ADMIN_PW_MARKER="${SITE_ROOT}/config/admin_password_not_set"

# The site's tables are read and written as the site's own database user, never
# as postgres (_site_db.sh says why): from the step below that gives it one on.
# shellcheck source=_site_db.sh
. "${SCRIPT_DIR}/_site_db.sh"
site_sql() { site_psql "$SITE_ROOT/config/Globalvars_site.php" "$@"; }

admin_account_locked() {
    [ "$(site_sql -Atc "SELECT 1 FROM usr_users WHERE usr_user_id = 1 AND usr_password = '!'" 2>/dev/null)" = "1" ]
}

# The one record of a password that was not set (its reason, one line). The
# install's summary reads it and fails the install; a restarted container
# reads it and tries again.
admin_password_not_set() {  # REASON
    ( umask 077; printf '%s\n' "$1" > "$ADMIN_PW_MARKER" ) 2>/dev/null || true
    log_error "No admin password was set: $1"
    log_error "The admin account is locked: nobody can sign in until it has a password."
    log_error "Run the install again, which tries once more, or set one by hand:"
    log_error "  php ${SITE_ROOT}/maintenance_scripts/sysadmin_tools/reset_admin_password.php --user-id=1"
}

apply_admin_password() {
    RESET_TOOL="${SITE_ROOT}/maintenance_scripts/sysadmin_tools/reset_admin_password.php"

    if [ ! -f "$RESET_TOOL" ]; then
        admin_password_not_set "$RESET_TOOL is not in this release"
    else
        if [ -n "${JOINERY_ADMIN_PASSWORD:-}" ]; then
            ADMIN_PASSWORD="$JOINERY_ADMIN_PASSWORD"
            ADMIN_PASSWORD_SUPPLIED=true
        else
            ADMIN_PASSWORD=$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | cut -c1-24)
            ADMIN_PASSWORD_SUPPLIED=false
        fi

        # Handed over in a file, never as an argument — arguments show up in `ps`.
        ADMIN_PW_FILE=$(mktemp)
        chmod 600 "$ADMIN_PW_FILE"
        printf '%s\n' "$ADMIN_PASSWORD" > "$ADMIN_PW_FILE"

        RESET_BASE="--user-id=1 --password-file=$ADMIN_PW_FILE --yes"
        if [ "$ADMIN_PASSWORD_SUPPLIED" = true ] && [ "${JOINERY_ADMIN_PASSWORD_SHOWN:-}" != "1" ]; then
            # The owner chose it on the deploy form and nothing wrote it down,
            # so there is nothing to make them replace at first login. A
            # generated one is printed to a file and IS replaced, and so is
            # one a management node generated and shows the owner on a page
            # (JOINERY_ADMIN_PASSWORD_SHOWN=1).
            RESET_BASE="$RESET_BASE --chosen"
        fi
        RESET_ARGS="$RESET_BASE"
        if [ -n "$ADMIN_EMAIL" ]; then
            RESET_ARGS="$RESET_ARGS --set-email=$ADMIN_EMAIL"
        fi

        RESET_OK=false
        RESET_OUT=""
        ADMIN_EMAIL_REFUSED=""
        if RESET_OUT=$(php "$RESET_TOOL" $RESET_ARGS 2>&1); then
            RESET_OK=true
        elif [ -n "$ADMIN_EMAIL" ]; then
            # The account's save refuses an address whose domain has no mail
            # and no website, and the tool then writes nothing, which would
            # leave the seeded locked password: the password goes on alone,
            # the account stays username-only, and the refusal is said.
            ADMIN_EMAIL_REFUSED="$(printf '%s\n' "$RESET_OUT" | grep -v '^\s*$' | tail -n 1)"
            log_error "The admin address $ADMIN_EMAIL was not set: $ADMIN_EMAIL_REFUSED"
            log_error "Sign in with the username admin and add the address on the account's profile."
            ADMIN_EMAIL_REFUSED="$ADMIN_EMAIL: $ADMIN_EMAIL_REFUSED"
            ADMIN_EMAIL=""
            if RESET_OUT=$(php "$RESET_TOOL" $RESET_BASE 2>&1); then
                RESET_OK=true
            fi
        fi

        if [ "$RESET_OK" = true ]; then
            log "Per-site admin password applied"
            rm -f "$ADMIN_PW_MARKER"

            # The owner's name and timezone, when the install was told them
            # (install.sh site --admin-first-name= ...): the account is not
            # born "Admin" in UTC and asked for what its owner already gave.
            # Values arrive from a form somebody typed into, so they reach SQL
            # as psql variables, never as text in the statement, and a
            # timezone that is not a zone name is ignored.
            OWNER_FIRST="$(printf '%s' "${JOINERY_ADMIN_FIRST_NAME:-}" | tr -d '\000-\037' | cut -c1-32)"
            OWNER_LAST="$(printf '%s' "${JOINERY_ADMIN_LAST_NAME:-}" | tr -d '\000-\037' | cut -c1-32)"
            OWNER_ZONE="${JOINERY_ADMIN_TIMEZONE:-}"
            [[ "$OWNER_ZONE" =~ ^[A-Za-z][A-Za-z0-9_+/-]{1,31}$ ]] || OWNER_ZONE=""
            if [ -n "$OWNER_FIRST" ]; then
                site_sql -q -v fn="$OWNER_FIRST" -v ln="$OWNER_LAST" 2>/dev/null <<'SQL' || true
UPDATE usr_users SET usr_first_name = :'fn', usr_last_name = :'ln' WHERE usr_user_id = 1;
SQL
                log "Admin account named for its owner"
            fi
            if [ -n "$OWNER_ZONE" ]; then
                site_sql -q -v tz="$OWNER_ZONE" 2>/dev/null <<'SQL' || true
UPDATE usr_users SET usr_timezone = :'tz' WHERE usr_user_id = 1 AND EXISTS (SELECT 1 FROM pg_timezone_names WHERE name = :'tz');
SQL
            fi
            if [ -n "$ADMIN_EMAIL" ]; then
                log "Admin account address set to $ADMIN_EMAIL"
            fi

            if [ "$ADMIN_PASSWORD_SUPPLIED" = false ] || [ -n "$ADMIN_EMAIL_REFUSED" ]; then
                # Nobody chose this password, so it has to be legible somewhere;
                # and a refused address leaves a login at another address than
                # the one asked for, whoever chose the password. The install's
                # summary reads the address from here.
                CRED_FILE="${SITE_ROOT}/config/admin_credentials.txt"
                : > "$CRED_FILE"
                chmod 600 "$CRED_FILE"
                chown root:root "$CRED_FILE" 2>/dev/null || true
                {
                    printf 'Joinery admin login for %s\n\n' "$SITENAME"
                    printf 'URL:      http://%s/login\n' "$DOMAIN"
                    printf 'Username: admin\n'
                    if [ -n "$ADMIN_EMAIL" ]; then
                        printf 'Email:    %s\n' "$ADMIN_EMAIL"
                    fi
                    if [ "$ADMIN_PASSWORD_SUPPLIED" = false ]; then
                        printf 'Password: %s\n\n' "$ADMIN_PASSWORD"
                        printf 'You are asked to choose a new password at first sign-in.\n'
                    else
                        printf '\nThe password is the one supplied at install time.\n'
                    fi
                    if [ -n "$ADMIN_EMAIL_REFUSED" ]; then
                        printf 'The address asked for was not set (%s); change it on the account'"'"'s profile.\n' "$ADMIN_EMAIL_REFUSED"
                    fi
                    printf 'Delete this file once you have signed in.\n\n'
                } > "$CRED_FILE"
                # The first-task paragraph is appended by the OPTIONAL SERVICES
                # section below, which knows whether email was set up here.
                log "Admin credentials written to $CRED_FILE (mode 600)"
            fi
        else
            admin_password_not_set "$(printf '%s\n' "$RESET_OUT" | grep -v '^\s*$' | tail -n 1)"
        fi

        rm -f "$ADMIN_PW_FILE"
        # Both copies: this script starts cron in a container, and a daemon
        # keeps the environment it was started with for as long as it runs.
        unset ADMIN_PASSWORD JOINERY_ADMIN_PASSWORD
    fi
}

# A container that started with the account still locked runs only this step.
if [ "$ADMIN_PASSWORD_ONLY" = true ]; then
    if ! site_sql -c 'SELECT 1' >/dev/null 2>&1; then
        log_error "${SITENAME}'s own database user cannot sign in to PostgreSQL; the admin password was not tried again"
    elif admin_account_locked; then
        apply_admin_password
    else
        rm -f "$ADMIN_PW_MARKER"
        log "The admin account already has a password."
    fi
    exit 0
fi

# =============================================================================
# DIRECTORY CREATION
# =============================================================================

log "Creating directory structure..."

if [ "$DOCKER_MODE" = false ]; then
    site_data_on_data_root "$SITENAME" uploads static_files storage backups logs cache
    site_config_on_data_root "$SITENAME"
fi
mkdir -p "$SITE_ROOT/config"
mkdir -p "$SITE_ROOT/uploads/small"
mkdir -p "$SITE_ROOT/uploads/medium"
mkdir -p "$SITE_ROOT/uploads/large"
mkdir -p "$SITE_ROOT/uploads/thumbnail"
mkdir -p "$SITE_ROOT/uploads/lthumbnail"
# The page cache lives at {site root}/cache/static_pages — one level ABOVE
# public_html (StaticPageCache uses PathHelper::getSiteRoot()). There is no
# public_html/cache; creating one here would be a directory nothing reads.
mkdir -p "$SITE_ROOT/cache/static_pages"
mkdir -p "$SITE_ROOT/logs"
mkdir -p "$SITE_ROOT/static_files"
mkdir -p "$SITE_ROOT/backups"
# Durable runtime data (offloaded inbound-mail raw .eml lives here) — on par with
# uploads/ and backups/, NOT scratch like logs/. Must be backed by a persistent volume.
mkdir -p "$SITE_ROOT/storage"

# =============================================================================
# CONFIGURATION FILES
# =============================================================================

# Helper function to create config file
create_config_file() {
    # Never overwrite a config that is already there. It holds this deployment's
    # secret_box_key, and the block below mints a fresh one — so rewriting the
    # file leaves every secret encrypted at rest undecryptable: sealed vault
    # wrappings, stored credentials, DKIM keys. The database check further down
    # already skips a database that exists; this is the same guard for the file
    # that holds the keys to it. Silent, unrecoverable, and it looks like a clean
    # install right up until something tries to decrypt.
    if [ -f "$SITE_ROOT/config/Globalvars_site.php" ]; then
        log "Config already exists at $SITE_ROOT/config/Globalvars_site.php - leaving it."
        log "  (it carries this site's secret_box_key; regenerating it would orphan every encrypted secret)"
        # Its database pair is not repaired here. site_db_role.sh, below, connects
        # with this run's postgres password and points the file at the site's own
        # role, so whatever an earlier run left in it is never what the site uses.
        # This run's password is the superuser's and never goes into a file the
        # web server can read.
        return 0
    fi

    log "Configuring site..."
    # Record the deployment environment — single source of truth (spec deployment_environment_flag)
    if [ "$DOCKER_MODE" = true ]; then DEPLOY_ENV=docker; else DEPLOY_ENV=baremetal; fi
    # A bare-metal site installed with no mail server of its own (install.sh
    # site --no-mail-server, JOINERY_NO_MAIL_SERVER=1) says so in its config:
    # the mail installer reads it there and installs nothing, and the site
    # receives through a relay, as a container does.
    LOCAL_MAIL_SERVER=""
    if [ "$DOCKER_MODE" != true ] && [ "${JOINERY_NO_MAIL_SERVER:-0}" = "1" ]; then LOCAL_MAIL_SERVER=none; fi
    # Generate a per-environment SecretBox key (32 random bytes, base64) for
    # secrets at rest. The generator is shared with the root moments, which mint
    # the same key on a site installed before it existed, so the two cannot
    # drift apart on format (specs/read_only_tree.md).
    SECRET_BOX_KEY=$(joinery_generate_secret_box_key)
    # PHP fills the template, not sed: var_export() writes a correct literal
    # for any password, and the values travel in the environment so neither
    # secret is in argv. Written under an umask so the file is never readable
    # by everyone, even for the instant before the chmod below.
    if ! (umask 027 && \
          JOINERY_CFG_SITENAME="$SITENAME" \
          JOINERY_CFG_DOMAIN="$DOMAIN" \
          JOINERY_CFG_DEPLOY_ENV="$DEPLOY_ENV" \
          JOINERY_CFG_LOCAL_MAIL_SERVER="$LOCAL_MAIL_SERVER" \
          JOINERY_CFG_SECRET_BOX_KEY="$SECRET_BOX_KEY" \
          php "${SCRIPT_DIR}/_write_site_config.php" "$GLOBALVARS_TEMPLATE" "$SITE_ROOT/config/Globalvars_site.php"); then
        log_error "Failed to write $SITE_ROOT/config/Globalvars_site.php"
        exit 1
    fi
    # Restrict config file — contains database credentials
    chmod 640 "$SITE_ROOT/config/Globalvars_site.php"
    chown root:www-data "$SITE_ROOT/config/Globalvars_site.php" 2>/dev/null || true
}

create_config_file
# From here a restarted container no longer runs this script, so nothing reads
# the inputs file again; this run already holds what it carried.
if [ "$DOCKER_MODE" = true ] && [ -f "$SITE_ROOT/config/Globalvars_site.php" ]; then
    # Emptied where it cannot be removed; never a reason for first boot to stop.
    rm -f "$FIRST_BOOT_INPUTS" 2>/dev/null || : > "$FIRST_BOOT_INPUTS" \
        || log_error "Warning: $FIRST_BOOT_INPUTS could not be removed or emptied; remove it by hand."
fi

# =============================================================================
# DATABASE SETUP
# =============================================================================

log "Setting up database..."

# Every psql below is `-U postgres` over the socket: root signs in by peer, or,
# on a machine not switched over yet, with the password it had (exported).
# shellcheck source=_pg_admin.sh
. "${SCRIPT_DIR}/_pg_admin.sh"
if ! pg_admin_auth; then
    log_error "root cannot sign in to PostgreSQL as postgres (peer, or the password this machine had)"
    exit 1
fi

# Check if database already exists (handles container restarts with persistent volumes)
DB_EXISTS=false
if psql -U postgres -lqt 2>/dev/null | cut -d \| -f 1 | grep -qw "$SITENAME"; then
    DB_EXISTS=true
    log "Database '$SITENAME' already exists. Skipping creation and restore."
fi

# The run stops before the database is whole. One this run made goes with it: an
# empty or half-made one reads as a finished site to the next run. One that was
# there before is never touched.
MADE_DB=false
INSTALL_SQL=""
stop_database_setup() {
    [ -z "$INSTALL_SQL" ] || rm -f -- "$INSTALL_SQL"
    if [ "$MADE_DB" = true ] && ! dropdb -U postgres "$SITENAME" >/dev/null 2>&1; then
        log_error "The unfinished database '$SITENAME' could not be removed. Remove it before the next try: dropdb -U postgres $SITENAME"
    fi
    exit 1
}

if [ "$DB_EXISTS" = false ]; then
    # ==========================================================================
    # Load from SQL file
    # ==========================================================================

    # The file is read to its end first, by the reader a restore puts a backup
    # through: it refuses one that is cut short or holds anything but SQL and
    # rows, and writes the one to load.
    log "Reading the install file..."
    INSTALL_SQL="$(mktemp)"
    if ! READ_SAID="$(set -o pipefail; gunzip -c "$SQL_RESTORE" | php -n -d memory_limit=1G -d display_errors=stderr \
            "${SCRIPT_DIR}/../sysadmin_tools/_dump_check.php" --in - --out "$INSTALL_SQL" --allow-unlisted 2>&1)"; then
        log_error "The install file is damaged or cannot be loaded safely, so no database was made: $SQL_RESTORE"
        log_error "The reader said: $(printf '%s' "$READ_SAID" | head -3 | tr '\n' ' ')"
        stop_database_setup
    fi

    # Create database (ignore error if already exists)
    log "Creating PostgreSQL database '$SITENAME'..."
    # An existing database is the ordinary idempotent case. Anything else is the
    # reason the schema load below is about to fail, so it is reported here
    # rather than discarded — a create that failed on authentication used to
    # surface two lines later as "Failed to load database schema", which names
    # the symptom and hides the cause.
    if CREATEDB_ERR=$(createdb -T template0 "$SITENAME" -U postgres 2>&1); then
        MADE_DB=true
    elif printf '%s' "$CREATEDB_ERR" | grep -qi "already exists"; then
        log "Database '$SITENAME' already exists - reusing it."
    else
        log_error "Could not create database '$SITENAME': $CREATEDB_ERR"
        stop_database_setup
    fi

    # The site's own database user comes before its tables: they are loaded as it,
    # never as postgres, so nothing in the file can do more than the site can.
    if ! ROLE_OUT="$("${SCRIPT_DIR}/site_db_role.sh" "$SITENAME" --db-name "$SITENAME" --empty 2>&1)"; then
        printf '%s\n' "$ROLE_OUT" | sed 's/^/  /'
        log_error "Could not give '$SITENAME' its own database role (site_db_role.sh failed)"
        stop_database_setup
    fi

    # All of it or nothing, with psql's own commands shut by a key of this run's.
    log "Loading database schema..."
    RESTRICT_KEY="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    if ! SCHEMA_ERR="$(SITE_PSQL_SECONDS=0 site_sql -q -v ON_ERROR_STOP=1 --single-transaction \
            -c "\\restrict $RESTRICT_KEY" -f "$INSTALL_SQL" 2>&1 >/dev/null)"; then
        log_error "Failed to load database schema from $SQL_RESTORE"
        if [ -n "$SCHEMA_ERR" ]; then
            log_error "psql said: $(printf '%s' "$SCHEMA_ERR" | head -3 | tr '\n' ' ')"
        fi
        stop_database_setup
    fi
    rm -f -- "$INSTALL_SQL"
    INSTALL_SQL=""
    log "Database '$SITENAME' loaded successfully."
fi

# =============================================================================
# THE SITE'S OWN DATABASE ROLE
# =============================================================================
# The website connects as joinery_{site}, which owns the site's database and
# nothing else (mail_access_hardening WP4). Idempotent: a re-run re-asserts
# the role and keeps the config's password. On a new database it is the second
# run, and the one that proves the role reads the tables.
log "Giving the site its own database role..."
# Captured, not piped: a pipeline's status is its last command's, and this
# step is fatal on purpose, so the script's own exit decides it.
if ROLE_OUT="$("${SCRIPT_DIR}/site_db_role.sh" "$SITENAME" --db-name "$SITENAME" 2>&1)"; then
    printf '%s\n' "$ROLE_OUT" | sed 's/^/  /'
else
    printf '%s\n' "$ROLE_OUT" | sed 's/^/  /'
    log_error "Could not give '$SITENAME' its own database role (site_db_role.sh failed)"
    exit 1
fi

# =============================================================================
# DATABASE VALIDATION
# =============================================================================

if [ "$SKIP_DB_VALIDATION" = false ] && [ "$DB_EXISTS" = false ]; then
    log "Validating database initialization..."

    VALIDATION_FAILED=false

    # Check that key tables exist
    REQUIRED_TABLES="usr_users stg_settings"
    for table in $REQUIRED_TABLES; do
        TABLE_EXISTS=$(site_sql -tAc \
            "SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_name = '$table');" 2>/dev/null)
        if [ "$TABLE_EXISTS" != "t" ]; then
            log_error "Required table '$table' does not exist!"
            VALIDATION_FAILED=true
        fi
    done

    # Check that settings table has data
    SETTINGS_COUNT=$(site_sql -tAc \
        "SELECT COUNT(*) FROM stg_settings;" 2>/dev/null)
    if [ -z "$SETTINGS_COUNT" ] || [ "$SETTINGS_COUNT" -lt 10 ]; then
        log_error "Settings table is empty or has insufficient data (found: ${SETTINGS_COUNT:-0} rows, expected: 10+)"
        VALIDATION_FAILED=true
    else
        log "Settings table populated: $SETTINGS_COUNT rows"
    fi

    # Check for critical settings (these are always present in fresh installs)
    CRITICAL_SETTINGS="theme_template"
    for setting in $CRITICAL_SETTINGS; do
        SETTING_EXISTS=$(site_sql -tAc \
            "SELECT COUNT(*) FROM stg_settings WHERE stg_name = '$setting';" 2>/dev/null)
        if [ "$SETTING_EXISTS" != "1" ]; then
            log_error "Critical setting '$setting' not found in stg_settings!"
            VALIDATION_FAILED=true
        fi
    done
    log "Critical settings verified"

    # Check that users table has the admin user (user 1, username admin)
    ADMIN_EXISTS=$(site_sql -tAc \
        "SELECT COUNT(*) FROM usr_users WHERE usr_user_id = 1 AND usr_permission = 10;" 2>/dev/null)
    if [ "$ADMIN_EXISTS" != "1" ]; then
        log_error "Default admin user (user 1, username admin) not found!"
        VALIDATION_FAILED=true
    else
        log "Default admin user exists"
    fi

    # Check migrations table has entries (indicates SQL loaded properly)
    MIGRATIONS_COUNT=$(site_sql -tAc \
        "SELECT COUNT(*) FROM mig_migrations;" 2>/dev/null)
    if [ -z "$MIGRATIONS_COUNT" ] || [ "$MIGRATIONS_COUNT" -lt 1 ]; then
        log_error "Migrations table is empty - database may not have loaded correctly"
        VALIDATION_FAILED=true
    else
        log "Migrations table populated: $MIGRATIONS_COUNT entries"
    fi

    if [ "$VALIDATION_FAILED" = true ]; then
        log_error "DATABASE VALIDATION FAILED - The database was not initialized correctly."
        log_error "This usually indicates a problem with the SQL restore file or PostgreSQL."
        log_error "Check the logs above for specific errors."
        stop_database_setup
    fi

    log "Database validation passed"
fi

# =============================================================================
# ADMIN CREDENTIAL
# =============================================================================
#
# The shipped database seeds a well-known admin login. Give every fresh site its
# own password before it is reachable, so there is no window in which the login
# is guessable and nothing for the default homepage to publish.
#
# JOINERY_ADMIN_PASSWORD lets an unattended installer hand in a password the
# owner chose on a deploy form. When it is set, nothing is generated and nothing
# is written to disk — there is no file to go and read.
#
# JOINERY_ADMIN_EMAIL moves the account to the owner's real address in the same
# call. That ordering matters: a password reset needs a mailbox someone can
# actually receive at, so setting the address afterwards would leave a window
# where the only account on the site is unrecoverable. With none, the account
# is the username admin with no email: it signs in by username, and resets its
# password from the server (reset_admin_password.php) until it has an address.
if [ "$DB_EXISTS" = false ]; then
    apply_admin_password
# A database from a run that could not give the admin account a password.
elif admin_account_locked; then
    log "The admin account has no password yet; setting one."
    apply_admin_password
fi

# =============================================================================
# UPGRADE SOURCE
# =============================================================================
#
# Whatever endpoint this install fetched its code from is the endpoint it will
# fetch every future upgrade from. One rule covers both audiences: nobody
# overrides UPGRADE_SERVER, so a public install upgrades from the release site;
# we pass --upgrade-server, so ours upgrade from wherever we said. Without this
# a fresh site could come up believing it upgrades from somewhere it is already
# ahead of.
if [ -n "${UPGRADE_SERVER:-}" ]; then
    UPGRADE_SOURCE_VALUE="${UPGRADE_SERVER%/}"

    site_sql -q -c \
        "UPDATE stg_settings SET stg_value = '${UPGRADE_SOURCE_VALUE}' WHERE stg_name = 'upgrade_source';" \
        2>/dev/null || true

    site_sql -q -c \
        "INSERT INTO stg_settings (stg_name, stg_value)
         SELECT 'upgrade_source', '${UPGRADE_SOURCE_VALUE}'
         WHERE NOT EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'upgrade_source');" \
        2>/dev/null || true

    log "Upgrades will come from $UPGRADE_SOURCE_VALUE"

    # A tree that carries a release's signed manifest was delivered, not
    # written here. An upgrade records the version it received
    # (utils/upgrade.php); the install records the one it put down, so a site
    # that has not upgraded yet passes that release on under its own number
    # instead of minting one. The manifest must be this tree's: it lists the
    # VERSION file as installed. A tree with no manifest came from source (a
    # checkout), and a working tree can keep the manifest of a release it once
    # held; whoever installs either writes the code, and nothing is recorded.
    INSTALLED_VERSION="$(tr -d '[:space:]' < "$SITE_ROOT/public_html/VERSION" 2>/dev/null || true)"
    VERSION_LINE="$(cd "$SITE_ROOT" && sha256sum public_html/VERSION 2>/dev/null || true)"
    if [ -n "$VERSION_LINE" ] && grep -qxF -- "$VERSION_LINE" "$SITE_ROOT/RELEASE_MANIFEST" 2>/dev/null \
       && [[ "$INSTALLED_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
        site_sql -q -c \
            "UPDATE stg_settings SET stg_value = '${INSTALLED_VERSION}' WHERE stg_name = 'upgrade_received_version';" \
            2>/dev/null || true
        site_sql -q -c \
            "INSERT INTO stg_settings (stg_name, stg_value)
             SELECT 'upgrade_received_version', '${INSTALLED_VERSION}'
             WHERE NOT EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'upgrade_received_version');" \
            2>/dev/null || true
    fi
fi

# The monthly outbound notice's figure (install.sh site --outbound-notice-gb).
# A setting, not a limit: the site's admin can change it later.
if [[ "${JOINERY_OUTBOUND_NOTICE_GB:-}" =~ ^[0-9]{1,6}$ ]]; then
    site_sql -q -c \
        "UPDATE stg_settings SET stg_value = '${JOINERY_OUTBOUND_NOTICE_GB}' WHERE stg_name = 'outbound_monthly_notice_gb';" \
        2>/dev/null || true
    site_sql -q -c \
        "INSERT INTO stg_settings (stg_name, stg_value)
         SELECT 'outbound_monthly_notice_gb', '${JOINERY_OUTBOUND_NOTICE_GB}'
         WHERE NOT EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'outbound_monthly_notice_gb');" \
        2>/dev/null || true
    log "Monthly outbound notice: past ${JOINERY_OUTBOUND_NOTICE_GB} GB"
fi

# The name this site's own mail server receives at (install.sh site
# --mail-hostname): set at the build, the site's DNS list carries its MX
# record from the start instead of after a second trip to the registrar.
if [[ "${JOINERY_MAIL_HOSTNAME:-}" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$ ]] && [ "${JOINERY_NO_MAIL_SERVER:-}" != "1" ]; then
    site_sql -q -v host="$(printf '%s' "$JOINERY_MAIL_HOSTNAME" | tr 'A-Z' 'a-z')" 2>/dev/null <<'SQL' || true
UPDATE stg_settings SET stg_value = :'host' WHERE stg_name = 'mailbox_mail_hostname' AND coalesce(stg_value, '') = '';
INSERT INTO stg_settings (stg_name, stg_value)
  SELECT 'mailbox_mail_hostname', :'host' WHERE NOT EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'mailbox_mail_hostname');
SQL
    log "This site's mail server receives at $JOINERY_MAIL_HOSTNAME"
# With no name given, a bare-metal site's mail server receives at the site's
# own domain: an MX record names it, and the certificate the site already has
# covers the mail server's encrypted connections. A container, a site with no
# mail server of its own, and an address that is not a domain get none.
elif [ "$DOCKER_MODE" != true ] && [ "${JOINERY_NO_MAIL_SERVER:-}" != "1" ] \
        && [[ "$DOMAIN" == *.* && ! "$DOMAIN" =~ ^[0-9.]+$ && "$DOMAIN" != *:* ]]; then
    site_sql -q -v host="$(printf '%s' "$DOMAIN" | tr 'A-Z' 'a-z')" 2>/dev/null <<'SQL' || true
UPDATE stg_settings SET stg_value = :'host' WHERE stg_name = 'mailbox_mail_hostname' AND coalesce(stg_value, '') = '';
INSERT INTO stg_settings (stg_name, stg_value)
  SELECT 'mailbox_mail_hostname', :'host' WHERE NOT EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'mailbox_mail_hostname');
SQL
    log "This site's mail server receives at $DOMAIN"
fi

# Where this site buys email and backup storage (install.sh site
# --services-url): a management node that sells them names itself, so the
# site's Connect button goes to the store that built it, not to the default.
# The address reaches SQL as a psql variable, never as text in the statement.
if [[ "${JOINERY_SERVICES_URL:-}" =~ ^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?$ ]]; then
    site_sql -q -v url="$JOINERY_SERVICES_URL" 2>/dev/null <<'SQL' || true
UPDATE stg_settings SET stg_value = :'url' WHERE stg_name = 'services_url';
INSERT INTO stg_settings (stg_name, stg_value)
  SELECT 'services_url', :'url' WHERE NOT EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'services_url');
SQL
    log "Email and backup storage are bought from $JOINERY_SERVICES_URL"
fi

# The management node this site joins keeps no backup storage for it
# (install.sh site --no-manager-backups): the site's Backups pages offer the
# owner where backups go instead of saying the management node takes them.
if [ "${JOINERY_NO_MANAGER_BACKUPS:-}" = "1" ]; then
    site_sql -q -c \
        "UPDATE stg_settings SET stg_value = 'none' WHERE stg_name = 'manager_backups';" \
        2>/dev/null || true
    site_sql -q -c \
        "INSERT INTO stg_settings (stg_name, stg_value)
         SELECT 'manager_backups', 'none'
         WHERE NOT EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'manager_backups');" \
        2>/dev/null || true
    log "The management node keeps no backups for this site: its owner chooses where they go"
fi

# =============================================================================
# COMPOSER INSTALL
# =============================================================================

log "Installing PHP dependencies..."

cd "$SITE_ROOT/public_html"

# Use the existing composer_install_if_needed.php script if available
if [ -f "$SITE_ROOT/public_html/utils/composer_install_if_needed.php" ]; then
    php "$SITE_ROOT/public_html/utils/composer_install_if_needed.php" || {
        log_error "Composer install failed"
        # Don't exit - continue with setup even if composer fails
    }
else
    # Find composer (check common locations)
    COMPOSER_CMD=""
    if command -v composer &> /dev/null; then
        COMPOSER_CMD="composer"
    elif [ -f "/usr/local/bin/composer" ]; then
        COMPOSER_CMD="/usr/local/bin/composer"
    elif [ -f "$HOME/composer.phar" ]; then
        COMPOSER_CMD="php $HOME/composer.phar"
    fi

    if [ -n "$COMPOSER_CMD" ] && [ -f "$SITE_ROOT/public_html/composer.json" ]; then
        export COMPOSER_ALLOW_SUPERUSER=1
        $COMPOSER_CMD install --no-dev --optimize-autoloader --quiet 2>/dev/null || {
            log_error "Composer not found or install failed - skipping dependency installation"
        }
    fi
fi

# =============================================================================
# RUNNING PLUGIN CODE: AS THE WEB USER, NEVER AS ROOT
# =============================================================================
#
# web_user_run [VAR...] -- COMMAND...: COMMAND as www-data, from public_html,
# in a clean environment that carries only the named variables. Root's own
# carries this install's keys and passwords, which are not the web user's to
# read; the named ones are handed over on standard input, so no value is on a
# command line. COMMAND itself gets no standard input.
#
# web_user_folders: the site's folders are handed to the web user
# (fix_permissions.sh) before something runs as it; the PERMISSIONS step at the
# end runs it again once everything else is in place.
web_user_run() {
    local vars=() v
    while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do vars+=("$1"); shift; done
    shift
    { for v in "${vars[@]}"; do printf '%s\0' "${!v:-}"; done; } | \
        (cd "$SITE_ROOT/public_html" && runuser -u www-data -- env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HOME=/var/www LANG=C.UTF-8 /bin/bash -c '
            n="$1"; shift; names=("${@:1:$n}"); shift "$n"
            for name in "${names[@]}"; do IFS= read -r -d "" value; export "$name=$value"; done
            exec "$@" < /dev/null' _ "${#vars[@]}" "${vars[@]}" "$@")
}
web_user_folders() {
    if [ -f "${SCRIPT_DIR}/fix_permissions.sh" ]; then
        "${SCRIPT_DIR}/fix_permissions.sh" "$SITENAME" --production >/dev/null 2>&1 || true
    fi
}

# =============================================================================
# DEFAULT PLUGIN BUNDLE
# =============================================================================
#
# A new site otherwise arrives as the bare platform: every plugin's files are on
# disk and none of them are installed. The bundle is what makes the deployment
# the product someone thought they were installing.
#
# Fresh installs only: a site coming back up on an existing database has
# already been through this.
# Set JOINERY_INSTALL_BUNDLE=none to skip it.
BUNDLE_NAME="${JOINERY_INSTALL_BUNDLE:-personal}"
PLUGINS_OUTCOME=""
THEMES_OUTCOME=""

if [ "$DB_EXISTS" = false ] && [ "$BUNDLE_NAME" != "none" ]; then
    BUNDLE_TOOL="${SITE_ROOT}/maintenance_scripts/sysadmin_tools/install_bundle.php"

    if [ ! -f "$BUNDLE_TOOL" ]; then
        log_error "Warning: $BUNDLE_TOOL not found — no plugins were installed."
    else
        # Its packages are verified against config/release_verify_keys, which
        # the host installers write only after first boot; without this every
        # bundle package was refused ("no_keys").
        if [ -f "$SCRIPT_DIR/_host_files.sh" ]; then
            . "$SCRIPT_DIR/_host_files.sh"
            host_files_write_release_verify_keys "$SITE_ROOT"
        fi
        # The tool is root's for the fetch (it unpacks into the tree) and hands each
        # plugin's install and activation to the web user, which needs its folders.
        web_user_folders
        log "Installing the '$BUNDLE_NAME' plugin bundle..."
        # Non-fatal. A site with no plugins is a working site; the operator can
        # install them from /admin/admin_plugins. Losing the whole install over
        # it would be the wrong trade.
        BUNDLE_OUT=$(php "$BUNDLE_TOOL" --bundle="$BUNDLE_NAME" 2>&1) && BUNDLE_RC=0 || BUNDLE_RC=$?
        printf '%s\n' "$BUNDLE_OUT"
        if [ "$BUNDLE_RC" -eq 0 ]; then
            log "Plugin bundle installed"
        else
            # Recorded with the services below, so the install summary and the
            # setup wizard's first screen say it, not only this scrolled-past line.
            # The tool reports the site's required themes beside the plugins:
            # a theme install.sh could not download is fetched there.
            THEMES_MISSING=$(printf '%s\n' "$BUNDLE_OUT" | sed -n 's/^[0-9]* theme(s) did not install: //p' | head -1)
            THEMES_WHY=$(printf '%s\n' "$BUNDLE_OUT" | sed -n 's/^  theme [a-z0-9_-]*: FAILED — \(.*\)$/\1/p' | head -1)
            BUNDLE_MISSING=$(printf '%s\n' "$BUNDLE_OUT" | sed -n 's/^[0-9]* plugin(s) did not install: //p' | head -1)
            BUNDLE_WHY=$(printf '%s\n' "$BUNDLE_OUT" | sed -n 's/^  [a-z0-9_]*: \(.*\) — skipped$/\1/p; s/^  [a-z0-9_]*: FAILED — \(.*\)$/\1/p' | head -1)
            if [ -n "$THEMES_MISSING" ]; then
                THEMES_OUTCOME="failed: ${THEMES_MISSING} did not install${THEMES_WHY:+ ($THEMES_WHY)}; pages show without a theme until it does. Run again: sudo php $BUNDLE_TOOL --bundle=$BUNDLE_NAME"
            fi
            # A run whose only failure was a theme installed every plugin.
            if [ -n "$BUNDLE_MISSING" ] || [ -z "$THEMES_MISSING" ]; then
                PLUGINS_OUTCOME="failed: ${BUNDLE_MISSING:-the bundle} did not install${BUNDLE_WHY:+ ($BUNDLE_WHY)}. Run again: sudo php $BUNDLE_TOOL --bundle=$BUNDLE_NAME"
            fi
            log_error "Warning: the '$BUNDLE_NAME' bundle did not install cleanly (the reason is above)."
            log_error "Run it again once the reason has passed (safe to re-run): sudo php $BUNDLE_TOOL --bundle=$BUNDLE_NAME"
        fi
    fi
fi

# =============================================================================
# FIRST DATABASE UPDATE (bare metal)
# =============================================================================
#
# The shipped database is a schema and its seed rows; nothing in it is this
# site's own. The sealed-secret registry, the key canary and the file signing
# key are made by update_database from this site's secret_box_key, and until
# they exist the site cannot tell a wrong key from a corrupt value. A container
# runs update_database at every start, straight after this script; a bare-metal
# site runs it here, once, rather than at its first upgrade. After the bundle,
# so the registry covers the plugins it installed. Non-fatal: every upgrade
# runs it again.
#
# As the web user, never as root: it loads the code of every plugin the bundle
# installed (web_user_run above).
if [ "$DOCKER_MODE" = false ]; then
    log "Running update_database..."
    web_user_folders
    if web_user_run -- php "$SITE_ROOT/public_html/utils/update_database.php" --upgrade >/dev/null 2>&1; then
        log "Database updated: sealed-secret registry, key canary and signing key in place"
    else
        log_error "Warning: update_database did not finish cleanly. Run"
        log_error "  sudo -u www-data php $SITE_ROOT/public_html/utils/update_database.php"
        log_error "before storing any secret on this site."
    fi
fi

# =============================================================================
# OPTIONAL SERVICES
# =============================================================================
#
# What the deployer already had in hand when they started the install, done
# now so the setup wizard finds it done: a DNS credential kept for the one
# publish of the mail records, a sending key that configures email (the
# wizard's own ceremony, run by utils/install_mail_provider.php), and a bucket
# that becomes the backup target (utils/install_backup_target.php). Each is
# independent, none is a condition of the install, and a failure is recorded
# and left for the wizard to ask about. Fresh installs only, after the bundle,
# because the mail half needs the mailbox plugin the bundle installs.
#
# The outcomes land in config/install_services.txt, one key=value line each
# (mail=, backup=, dns_credential=, plugins= when the bundle did not install,
# and themes= when a theme the site cannot run without did not; values start
# done:, failed: or skipped:),
# which install.sh and the StackScript read for their closing summaries. The
# tools print their secrets nowhere, so their output is safe in the log.
SERVICES_FILE="${SITE_ROOT}/config/install_services.txt"
MAIL_OUTCOME=""
BACKUP_OUTCOME=""
DNS_CRED_OUTCOME=""

# The first line of a tool's output is its verdict; reason= says why on a failure.
tool_reason() {
    printf '%s\n' "$1" | sed -n 's/^reason=//p' | head -1
}

if [ "$DB_EXISTS" = false ]; then
    SITE_UTILS="${SITE_ROOT}/public_html/utils"

    if [ -n "${JOINERY_DNS_CREDENTIAL:-}" ]; then
        DNS_CRED_TOOL="$SITE_UTILS/install_dns_credential.php"
        if [ ! -f "$DNS_CRED_TOOL" ]; then
            DNS_CRED_OUTCOME="failed: install_dns_credential.php is not in this release"
        elif printf '%s' "$JOINERY_DNS_CREDENTIAL" | php "$DNS_CRED_TOOL" >/dev/null 2>&1; then
            DNS_CRED_OUTCOME="done: kept for the one publish of the mail records"
            log "DNS credential kept for the mail records (used once, then deleted)"
        else
            DNS_CRED_OUTCOME="failed: the credential could not be kept"
            log_error "Warning: the DNS credential could not be kept - the wizard will ask for it when it adds the mail records."
        fi
    fi
    unset JOINERY_DNS_CREDENTIAL

    if [ -n "${JOINERY_MAIL_API_KEY:-}" ]; then
        MAIL_TOOL="$SITE_UTILS/install_mail_provider.php"
        log "Setting up email with the supplied sending key${JOINERY_MAIL_PROVIDER:+ ($JOINERY_MAIL_PROVIDER)}..."
        if [ ! -f "$MAIL_TOOL" ]; then
            MAIL_OUTCOME="failed: install_mail_provider.php is not in this release"
        else
            # As the web user: the tool loads the active plugins' DNS drivers. It
            # reads its inputs from its environment, which gets these four alone.
            MAIL_OUT=$(web_user_run JOINERY_MAIL_API_KEY JOINERY_MAIL_PROVIDER JOINERY_MAIL_FROM JOINERY_ADMIN_EMAIL \
                -- php "$MAIL_TOOL" 2>&1) && MAIL_RC=0 || MAIL_RC=$?
            printf '%s\n' "$MAIL_OUT"
            if [ "$MAIL_RC" -eq 0 ]; then
                MAIL_FROM=$(printf '%s\n' "$MAIL_OUT" | sed -n 's/^from=//p' | head -1)
                MAIL_DNS=$(printf '%s\n' "$MAIL_OUT" | sed -n 's/^dns=//p' | head -1)
                MAIL_STATE=$(printf '%s\n' "$MAIL_OUT" | sed -n 's/^state=//p' | head -1)
                MAIL_OUTCOME="done: sending as ${MAIL_FROM}; DNS ${MAIL_DNS}; provider reports the domain ${MAIL_STATE}"
                log "Email set up: sending as $MAIL_FROM"
            else
                MAIL_OUTCOME="failed: $(tool_reason "$MAIL_OUT")"
                log_error "Warning: email was not set up - ${MAIL_OUTCOME#failed: }"
            fi
        fi
    fi
    unset JOINERY_MAIL_API_KEY

    if [ -n "${JOINERY_BACKUP_BUCKET:-}" ]; then
        BACKUP_TOOL="$SITE_UTILS/install_backup_target.php"
        log "Pointing backups at the supplied bucket..."
        if [ ! -f "$BACKUP_TOOL" ]; then
            BACKUP_OUTCOME="failed: install_backup_target.php is not in this release"
        else
            BACKUP_OUT=$(php "$BACKUP_TOOL" 2>&1) && BACKUP_RC=0 || BACKUP_RC=$?
            printf '%s\n' "$BACKUP_OUT"
            if [ "$BACKUP_RC" -eq 0 ]; then
                BACKUP_OUTCOME="done: ${JOINERY_BACKUP_PROVIDER:-b2} bucket ${JOINERY_BACKUP_BUCKET} is the backup target"
                log "Backups point at $JOINERY_BACKUP_BUCKET"
            else
                BACKUP_OUTCOME="failed: $(tool_reason "$BACKUP_OUT")"
                log_error "Warning: the backup bucket was not set - ${BACKUP_OUTCOME#failed: }"
            fi
        fi
    fi
    unset JOINERY_BACKUP_KEY

    if [ -n "$MAIL_OUTCOME$BACKUP_OUTCOME$DNS_CRED_OUTCOME$PLUGINS_OUTCOME$THEMES_OUTCOME" ]; then
        # Readable by the web user: the setup wizard shows these outcomes on
        # its first screen, and the values hold no secrets. Same ownership
        # as Globalvars_site.php.
        : > "$SERVICES_FILE"
        chmod 640 "$SERVICES_FILE"
        chown root:www-data "$SERVICES_FILE" 2>/dev/null || true
        {
            [ -n "$DNS_CRED_OUTCOME" ] && printf 'dns_credential=%s\n' "$DNS_CRED_OUTCOME"
            [ -n "$MAIL_OUTCOME" ]     && printf 'mail=%s\n' "$MAIL_OUTCOME"
            [ -n "$BACKUP_OUTCOME" ]   && printf 'backup=%s\n' "$BACKUP_OUTCOME"
            [ -n "$PLUGINS_OUTCOME" ]  && printf 'plugins=%s\n' "$PLUGINS_OUTCOME"
            [ -n "$THEMES_OUTCOME" ]   && printf 'themes=%s\n' "$THEMES_OUTCOME"
            true
        } >> "$SERVICES_FILE"
    fi

    # The credentials file's first task, written now that it is known whether
    # email is already set up. Only a generated password has a file.
    if [ -n "${CRED_FILE:-}" ] && [ -f "$CRED_FILE" ]; then
        case "$MAIL_OUTCOME" in
            done:*)
                {
                    printf 'Email is set up: %s\n' "${MAIL_OUTCOME#done: }"
                    printf 'The setup wizard will ask you to confirm a test message arrived.\n'
                } >> "$CRED_FILE"
                ;;
            *)
                {
                    printf 'FIRST TASK: set up email at\n'
                    printf '  http://%s/admin/admin_settings_email\n\n' "$DOMAIN"
                    printf 'A new site cannot send mail until you name a provider, and\n'
                    printf 'password reset is the only way back into this account once the\n'
                    printf 'password above stops working. Most hosts block outbound port 25,\n'
                    printf 'so a mail server on this machine is generally not an option.\n'
                } >> "$CRED_FILE"
                ;;
        esac
    fi
fi

# =============================================================================
# THEME ACTIVATION
# =============================================================================

if [ -n "$ACTIVATE_THEME" ]; then
    log "Activating theme: $ACTIVATE_THEME"

    # Check if theme exists
    if [ -d "$SITE_ROOT/public_html/theme/$ACTIVATE_THEME" ]; then
        # Update database setting
        site_sql -q -c \
            "UPDATE stg_settings SET stg_value = '$ACTIVATE_THEME' WHERE stg_name = 'theme_template';" 2>/dev/null || true

        # Insert if not exists
        site_sql -q -c \
            "INSERT INTO stg_settings (stg_name, stg_value)
             SELECT 'theme_template', '$ACTIVATE_THEME'
             WHERE NOT EXISTS (SELECT 1 FROM stg_settings WHERE stg_name = 'theme_template');" 2>/dev/null || true
    else
        log_error "Theme not found: $ACTIVATE_THEME"
    fi
fi

# =============================================================================
# THE ACTIVE THEME IS ON DISK
# =============================================================================
#
# A site whose active theme has no folder serves core's own views and page
# layout, not its theme's (PathHelper). A site built from its release tree alone
# (install.sh --release-tree-only) has none: nothing the upgrade server serves
# unsigned was laid into it. Its active theme comes here, from the upgrade
# source, through install_extension.php, which writes only a package that
# verifies against the release keys this tree carries. As root, at first boot.
# A copy's restore then brings the site's own themes, whether or not this did.

if [ "$DB_EXISTS" = false ]; then
    ACTIVE_THEME="$(site_sql -tAc \
        "SELECT stg_value FROM stg_settings WHERE stg_name = 'theme_template'" 2>/dev/null | head -1 | tr -d '[:space:]')"
    if [[ "$ACTIVE_THEME" =~ ^[a-z0-9][a-z0-9_-]{0,63}$ ]] && [ "$ACTIVE_THEME" != "plugin" ] \
            && [ ! -d "$SITE_ROOT/public_html/theme/$ACTIVE_THEME" ]; then
        log "The active theme ($ACTIVE_THEME) is not on disk; installing it from the upgrade source, signed..."
        if [ -f "$SCRIPT_DIR/_host_files.sh" ]; then
            . "$SCRIPT_DIR/_host_files.sh"
            host_files_write_release_verify_keys "$SITE_ROOT"
        fi
        if php "$SITE_ROOT/public_html/utils/install_extension.php" theme "$ACTIVE_THEME"; then
            log "Theme $ACTIVE_THEME installed"
        else
            log_error "Warning: the active theme $ACTIVE_THEME could not be installed signed; the site serves core's own pages, not its theme's, until it is. A copy's restore brings the site's own themes; any other site installs it again once the upgrade source answers."
        fi
    fi
fi

# =============================================================================
# VIRTUALHOST SETUP (bare-metal only)
# =============================================================================

if [ "$DOCKER_MODE" = false ]; then
    # shellcheck source=_vhost_render.sh
    . "${SCRIPT_DIR}/_vhost_render.sh"

    # Create test site directories FIRST — the virtualhost template references them, so
    # Apache reload will fail if they don't exist yet when the vhost is enabled. A
    # companion test site renders no test site of its own, so it makes none.
    if ! vhost_is_companion_test_site "$SITE_ROOT"; then
        log "Creating test site directories..."
        site_data_on_data_root "${SITENAME}_test" logs
        mkdir -p "/var/www/html/${SITENAME}_test/public_html"
        mkdir -p "/var/www/html/${SITENAME}_test/logs"
    fi

    log "Configuring Apache virtualhost..."

    if [ -f "$VIRTUALHOST_TEMPLATE" ]; then
        vhost_render "$VIRTUALHOST_TEMPLATE" "$SITE_ROOT" "$DOMAIN" > "/etc/apache2/sites-available/${SITENAME}.conf"

        # Disable default site
        a2dissite 000-default.conf 2>/dev/null || true

        # Enable the new site
        a2ensite "${SITENAME}.conf" > /dev/null

        # Reload Apache
        if systemctl is-active --quiet apache2 2>/dev/null; then
            systemctl reload apache2
        elif service apache2 status >/dev/null 2>&1; then
            service apache2 reload
        fi
    else
        log_error "Virtualhost template not found: $VIRTUALHOST_TEMPLATE"
    fi
fi

# =============================================================================
# PERMISSIONS
# =============================================================================

log "Setting permissions..."

# Use centralized fix_permissions script if available
if [ -f "${SCRIPT_DIR}/fix_permissions.sh" ]; then
    "${SCRIPT_DIR}/fix_permissions.sh" "$SITENAME" --production 2>/dev/null || true
    if [ "$DOCKER_MODE" = false ] && [ -d "/var/www/html/${SITENAME}_test" ]; then
        "${SCRIPT_DIR}/fix_permissions.sh" "${SITENAME}_test" --production 2>/dev/null || true
    fi
else
    # The one script that knows whose each folder is. A site without it would
    # have no owner its web server cannot write as.
    log_error "fix_permissions.sh is missing from ${SCRIPT_DIR}: this copy of the release is not whole. Unpack it again and run the install again."
    exit 1
fi

# =============================================================================
# LOG ROTATION AND CRON
# =============================================================================
# One implementation: site_housekeeping.sh, the core installer the host timer
# also runs, writes the site's logrotate file and (on bare metal) its cron
# entry. In a container the start command in Dockerfile.template owns the cron
# entry, because /etc/cron.d does not survive a rebuild; --no-cron says so.

log "Setting up log rotation and scheduled tasks..."
SITE_HK_ARGS=()
[ "$DOCKER_MODE" = true ] && SITE_HK_ARGS+=(--no-cron)
if bash "${SCRIPT_DIR}/site_housekeeping.sh" "${SITE_HK_ARGS[@]}" "$SITENAME" "$SITE_ROOT"; then
    log "Log rotation and scheduled tasks configured"
else
    log_error "Warning: site housekeeping reported a problem (non-fatal; the host timer retries)"
fi
if [ "$DOCKER_MODE" = true ]; then
    log "Docker mode: cron entry is written by the container start command"
    # In Docker, cron isn't started automatically — ensure it's running.
    # A daemon keeps the environment it was started with for as long as it
    # runs, and this run's still holds what first boot was given: cron gets none of it.
    env -i PATH="$PATH" service cron start 2>/dev/null || true
fi

# =============================================================================
# COMPLETE
# =============================================================================

log "Site initialization complete."
log "Site: $SITENAME"
log "Domain: $DOMAIN"
if [ "$DOCKER_MODE" = false ]; then
    log "Main site: http://${DOMAIN}"
    vhost_is_companion_test_site "$SITE_ROOT" || log "Test site: http://test.${DOMAIN}"
fi
