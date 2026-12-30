#!/usr/bin/env bash
#VERSION 2.33 - A container site whose container is being replaced is not removed: this takes recreate_site.sh's lock
#               for the length of the removal, and refuses with nothing changed while a replacement holds it. A
#               caller that holds it itself (install.sh) hands it down with its open descriptor
#VERSION 2.32 - The images recreate_site.sh keeps go with the site: the one to go back to (joinery-<site>:previous),
#               the last that failed (:failed) and one left half built (:next). So do its marks, the database
#               password a stopped run left (recreate.env) and its two logs, one of them the site's own words
#VERSION 2.31 - A site's certificates go with it when the script is run from the site's own tree too: the sibling
#               that removes them is read before the tree goes
#VERSION 2.30 - PostgreSQL that does not answer is no longer read as a site with no database: with nothing else left of
#               the site, a run on a machine that has a PostgreSQL server says it could not ask, removes nothing
#               and does not verify
#VERSION 2.29 - A bare-metal site's scheduled-task cron entry, log rotation file and mail-unlock service go with it,
#               and the verdict names one that stays; its own test site gets all of it too, with a run of the
#               plugins' host removers and root's records, and the machine's converger unit when it runs for it.
#               A site of which only such files are left counts as here, so a removal run again finishes it
#VERSION 2.28 - A site verified gone leaves no unfinished-install mark (install.sh's /etc/joinery/new-site/SITE): it
#               tells the next --new-site-only install of the name that what it finds there may be removed
#VERSION 2.27 - render_vhost.sh's records of the site's vhost (.SITE.conf.rendered, .SITE.conf.refused) go with
#               the vhost, and its own test site's: a new site of the same name was compared with the old
#               one's, read as edited by hand, and never took a template change
#VERSION 2.26 - root signs in as postgres by peer (_pg_admin.sh, specs/postgres_superuser_peer_auth.md); the
#               db_admin.php, config and /root/.joinery_postgres_password lookups go
#VERSION 2.25 - a site container's state volume (SITE_state) is one of the site's volumes and goes with it
#VERSION 2.24 - Root's records for the site under /var/lib/joinery/sites/SITE and its converger log under
#               /var/log/joinery go with the site (shell_command_audit D1)
#VERSION 2.23 - A bare-metal removal runs every plugin's declared host remover first (the host runner's
#               --remove-site mode, under the lock this removal holds, while the site's config is still here
#               for the removers to read), and a plugin that left machine state behind is named in the
#               verdict; a re-run whose config is already gone says the removers cannot run, with no
#               leftover; the postgres pair goes down to the removers as PGPASSWORD (specs/plugin_host_removal.md WP2)
#VERSION 2.22 - A site tree that cannot be removed (a folder of it still mounted) ends the removal with the
#               reason; under set -e it ended unsaid, with the databases and the role left behind. The role's
#               name is composed (joinery_{site}) like the database names, and the postgres pair falls back
#               to PGPASSWORD or /root/.joinery_postgres_password, so a removal run again after one that
#               stopped part way (config folder gone) still drops the databases and the role: a site whose
#               only remains are its database counts as present, and the verdict checks the role gone too
#VERSION 2.21 - The postgres password is read from the root-only config/db_admin.php before a config still on
#               postgres, and the site's own database role (joinery_{site}) is dropped with its databases (WP4)
#VERSION 2.20 - site_quiet_host.sh's 'forward' and site_certificate_stage.sh's 'certificate-staged' go with the
#               site's other marks: a switch-over's old container, removed, left its forward behind (C7's B53)
#VERSION 2.19 - A bare-metal site's databases are dropped without a prompt: the site's own config gives the
#               password (read before its folder goes), dropdb never asks (-w) and ends the site's open
#               connections (--force), a failure is said, and the verdict checks them gone. dropdb waited
#               forever at 'Password for user postgres:' (B2). The host converger is held off for the
#               removal (host_runner_lock.sh), so a tick cannot write the site's cache back (B3). A
#               companion test site with its own vhost (_site_init.sh 3.16) is this site's and goes with
#               it, vhost, certificates and databases too; it was kept as another site (B96). The
#               machine's host converger, when its unit runs for this site, goes with it: it ticked
#               every minute for a site that was gone, and held the unit's name, so the machine's own
#               converger (--machine) refused to take over; the agent's support bundle installs that
#               one at once when it is here (B97).
#VERSION 2.18 - the site's state folder goes once nothing is left in it: an empty one kept the name looking
#               like a site in its own right (another_site); one holding a kept id block stays (B24).
#VERSION 2.17 - site_quiet_host.sh's record of a quiet site ('quiet') goes with the site's other marks.
#               A certificate retry armed for any name the site's vhost served (arm_ssl_retry.sh)
#               is stopped with it: it kept waiting for a name whose site was gone, and would have
#               issued for it had the name reached the machine again (B15, se1 2026-10-14).
#VERSION 2.16 - reviewer2 R4, R8, S1: on the site container engine the site's id block is claimed
#               (sites/<site>/idblock) before anything of it is removed, and the claim stays until a
#               removal verifies it gone,
#               so no new site is given ids that own them; REMOVE_ACCOUNT_DATA_ROOT is a test's seam,
#               read only under REMOVE_ACCOUNT_ROOT.
#VERSION 2.15 - A site on the site container engine (specs/site_container_engine.md WP3) is removed
#               through the engine this host's sites run on (install_tools/_site_engine.sh), its
#               image read as install.sh named it (Podman reads it back as localhost/joinery-...).
#               With no daemon to answer, the engine sees only what its storage on the data root
#               holds, so a host whose data root is not mounted is refused, nothing removed.
#VERSION 2.14 - A site on a host with restrictions (install.sh docker --multi-tenant) mounts them
#               read-only (_site_run_spec.sh 1.9), and that bind made every such site 'not one
#               install.sh made': none could be removed. That one mount, exactly, is accepted.
#VERSION 2.13 - A site's backups and deploy projects are joinery_<site>.backups and .deploy
#               (docker_disk_pool.sh 2.4): removing site a took joinery_a_deploy, which is also
#               the project of a site named a_deploy. Run from a folder with no install_tools
#               beside it, the removal reaches its warning that joinery_data_root.sh is missing;
#               finding that folder ended it silently, halfway, under set -e.
#VERSION 2.12 - A bare-metal site on a data root (specs/one_data_root.md WP2): its folders are bind
#               mounts of /srv/joinery/sites/<site>, so before its directory goes,
#               joinery_data_root.sh remove-site takes those mounts away (the target first, so no
#               service stops) and removes its data there, and its own test site's too. rm -rf over
#               live mounts emptied them and then stopped the removal at the first mountpoint
#               (reviewer2 F2).
#VERSION 2.11 - A site's disk allowance goes with it (docker_disk_pool.sh, specs/
#               multi_tenant_docker_hosts.md WP4): its projects leave /etc/projid and
#               /etc/projects, and its disk_allowance mark goes; its volumes include deploy
#VERSION 2.10 - Touches nothing of another site: volumes are its own fifteen by exact name
#               (install.sh's ALL_SITE_VOLUMES) plus a rebase's kept database, never every volume
#               starting with its name (removing getjoinery reached for getjoinery_developers_*
#               and getjoinery_orgs_*); docker stop/rm only a container of exactly its name; its
#               <site>_test twin and <site>-le-ssl vhost only when no site of that name exists,
#               and no test twin or host database on a Docker host; the name is checked; Docker
#               installed but not answering refuses before anything is removed; held, suspended
#               and run_spec marks cleared on every path; a rebase's images and work dir go too;
#               REMOVE_ACCOUNT_ROOT runs it under a scratch root for its gate. A mark that is
#               not a plain file (a quiet bare-metal site's held/ folder) is left alone; a Docker
#               the PATH cannot find, or one that hangs, refuses too; a host whose vhost is a
#               proxy is treated as a Docker host even after its container is gone. A container
#               install.sh did not make (another image, a bind mount, any volume not one of the
#               site's own) is refused before anything is removed
#VERSION 2.9 - A site's suspended page mark (suspended_page.sh) goes with it
#VERSION 2.8 - The host's outbound limits stop naming the removed site (joinery-limits unit,
#              specs/node_outbound_and_transfer.md WP3)
#VERSION 2.7 - A switch-over's old container held stopped (hold_container.sh) loses its hold mark
#              with its run spec
#VERSION 2.5 - The site's own network goes with its container, and a network left alone counts as
#              a docker site still to remove (specs/node_outbound_and_transfer.md WP2)
#VERSION 2.4 - The site's HTTPS certificates go with its vhost: every Let's Encrypt lineage and
#              placeholder the vhost named is removed by the sibling remove_site_certificate.sh
#              once nothing on the machine uses it, so certbot stops renewing a domain that left.
#              The site's certbot-made <site>-le-ssl.conf and its vhost backups
#              (<site>.conf.<suffix>) go with its vhost
#VERSION 2.3 - The site's run spec on the Docker host goes with its container (specs/
#              multi_tenant_docker_hosts.md WP0)
#VERSION 2.2 - Self-verifying: after removal the script re-probes (container, volumes, vhost,
#              web root) and emits DECOMMISSION_VERIFIED or DECOMMISSION_FAILED_VERIFY (exit 1),
#              so one run carries its own verdict instead of needing a separate verify step.
#              Orphaned volumes count as a docker site during detection, so a re-run after a
#              failed volume removal removes them instead of reporting nothing to do
#VERSION 2.1 - Machine-readable terminal markers (REMOVE_ACCOUNT_OK / REMOVE_ACCOUNT_NOTHING);
#              nothing-to-remove is now idempotent success (exit 0) so re-runs are safe as a job step
#VERSION 2.0 - Added Docker support
#Usage:  ./remove_account.sh site_name [-y]
#
# Removes a Joinery site completely, whether Docker or bare-metal.
# Automatically detects the deployment type.
#
# Options:
#   -y, --yes    Skip confirmation prompt

set -e

# =============================================================================
# ARGUMENT PARSING
# =============================================================================

# Every path below sits under FS. Empty on a real run; remove_account_gate runs
# the whole script under a scratch root with stub commands, without root.
FS="${REMOVE_ACCOUNT_ROOT:-}"

if [ -z "$FS" ] && [ "$EUID" -ne 0 ]; then
    echo "ERROR: You must run as sudo or root."
    exit 1
fi

SITE_NAME=""
ASSUME_YES=false

while [[ $# -gt 0 ]]; do
    case $1 in
        -y|--yes)
            ASSUME_YES=true
            shift
            ;;
        -*)
            echo "Unknown option: $1"
            exit 1
            ;;
        *)
            if [ -z "$SITE_NAME" ]; then
                SITE_NAME="$1"
            else
                echo "ERROR: Unexpected argument: $1"
                exit 1
            fi
            shift
            ;;
    esac
done

if [ -z "$SITE_NAME" ]; then
    echo "Usage:  sudo ./remove_account.sh site_name [-y]"
    echo "ERROR: You must pass the site name to remove as the first argument."
    exit 1
fi

# The shape install.sh gives a site name. Every path and name below is composed
# from it, so anything else ('..', '/', '.') is refused before one is built.
if ! [[ "$SITE_NAME" =~ ^[a-z0-9][a-z0-9_-]{0,49}$ ]]; then
    echo "ERROR: '$SITE_NAME' is not a site name (lowercase letters, digits, _ and -, at most 50)."
    exit 1
fi

# =============================================================================
# DETECT DEPLOYMENT TYPE
# =============================================================================

# The engine this host's sites run on, from install_tools/_site_engine.sh beside
# this script's tree. Without the helper, Docker is the engine, as the helper
# itself answers, except on a machine with the site container engine installed,
# where nothing is removed.
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [ -f "$HERE/../install_tools/_site_engine.sh" ]; then
    . "$HERE/../install_tools/_site_engine.sh"
elif [ -L "${SITE_ENGINE_ROOT:-${JOINERY_SITE_ENGINE_ROOT:-}}/usr/local/lib/joinery-site-engine/current" ] || [ -e "${SITE_ENGINE_ROOT:-${JOINERY_SITE_ENGINE_ROOT:-}}/usr/local/lib/joinery-site-engine/current" ]; then
    echo "ERROR: this machine's sites run on the site container engine, and there is no install_tools/_site_engine.sh beside this script. Nothing was removed."
    exit 1
else
    site_engine_kind() { echo docker; }
    site_engine_bin() { echo docker; }
    site_engine_is_podman() { return 1; }
    site_engine_image() { printf '%s\n' "${1#localhost/}"; }
fi
ENGINE="$(site_engine_bin)" || { echo "ERROR: this machine's container engine could not be named. Nothing was removed."; exit 1; }

WEB_DIR="$FS/var/www/html"
APACHE_SITES="$FS/etc/apache2/sites-available"
SITES_STATE="$FS/etc/joinery/sites"
# On the site container engine the site's files are owned by its own id block
# (its run spec's idblock=, or an install's claim). Read before anything goes:
# the block stays taken while any of them is left (VERIFY GONE).
SITE_IDBLOCK=""
if site_engine_is_podman; then
    SITE_IDBLOCK="$(sed -n 's/^idblock=\([0-9]\{1,5\}\)$/\1/p' "$SITES_STATE/$SITE_NAME/run_spec" 2>/dev/null | tail -n 1)"
    [ -n "$SITE_IDBLOCK" ] || SITE_IDBLOCK="$(grep -x -E '[0-9]{1,5}' "$SITES_STATE/$SITE_NAME/idblock" 2>/dev/null | head -n 1)"
fi

SITE_ROOT="$WEB_DIR/$SITE_NAME"
TEST_SITE_ROOT="$WEB_DIR/${SITE_NAME}_test"
VIRTUALHOST_FILE="$APACHE_SITES/$SITE_NAME.conf"
# The SSL vhost certbot's Apache installer wrote beside it on older installs.
LE_SSL_FILE="$APACHE_SITES/$SITE_NAME-le-ssl.conf"

IS_DOCKER=false
IS_BAREMETAL=false

# The engine is used only when it answers. A Docker daemon that is installed and
# meant to run but does not answer hides every container and volume, and the
# run would remove the proxy and verify a site gone that is still there. The
# site container engine has no daemon: it reads its storage straight off the
# data root, so one not mounted hides them the same way.
DOCKER=false
if site_engine_is_podman; then
    # The seam is a test's, honoured only under its scratch root (REMOVE_ACCOUNT_ROOT).
    DATA_ROOT_MNT="$FS/srv/joinery"
    [ -n "$FS" ] && DATA_ROOT_MNT="${REMOVE_ACCOUNT_DATA_ROOT:-$DATA_ROOT_MNT}"
    if ! mountpoint -q "$DATA_ROOT_MNT" 2>/dev/null; then
        echo "ERROR: this machine's sites run on the site container engine, whose storage is on the data root"
        echo "(/srv/joinery), and the data root is not mounted, so this site's container and volumes cannot be"
        echo "seen. Nothing was removed; mount it (joinery_data_root.sh check says why) and run this again."
        exit 1
    fi
    if ! timeout 30 "$ENGINE" info > /dev/null 2>&1; then
        echo "ERROR: the site container engine is installed here but does not answer, so this site's container"
        echo "and volumes cannot be seen. Nothing was removed; run install_tools/install_site_engine.sh converge."
        exit 1
    fi
    DOCKER=true
elif command -v docker &> /dev/null && timeout 30 docker info > /dev/null 2>&1; then
    DOCKER=true
elif [ -S "$FS/var/run/docker.sock" ] || systemctl is-enabled --quiet docker 2>/dev/null; then
    echo "ERROR: Docker is installed here but not answering (or not on this PATH), so this site's"
    echo "container and volumes cannot be seen. Nothing was removed; start Docker and run this again."
    exit 1
fi

# The suffix of every volume a site owns: install.sh's ALL_SITE_VOLUMES and
# _site_run_spec.sh's RUN_SPEC_VOLUMES, spelled here because this script runs
# with or without install_tools beside it and sources only the engine helper
# (remove_account_gate checks the three agree).
SITE_VOLUME_SUFFIXES="code vendor scripts postgres uploads storage config backups static logs cache sessions apache_logs pg_logs agent deploy state"

# _site_run_spec.sh's RUN_SPEC_RESTRICTIONS_DIR: the host's restrictions, which
# every site on a host that has them mounts read-only (specs/host_restrictions.md).
HOST_RESTRICTIONS_DIR="/etc/joinery/host_restrictions"

# A site's volumes that exist, one per line, by exact name: its sixteen, and
# the old database rebase_site_container.sh keeps until a rebase finishes
# (<site>_postgres_pg<major>). Never a prefix match: another site may be named
# <site>_<word> (getjoinery_developers beside getjoinery), and its volumes start
# with this site's name too. A site name holds no regex character.
site_volumes() {
    local name="${1:-$SITE_NAME}" present suffix
    [ "$DOCKER" = true ] || return 0
    present=$("$ENGINE" volume ls --format '{{.Name}}' 2>/dev/null || true)
    for suffix in $SITE_VOLUME_SUFFIXES; do
        printf '%s\n' "$present" | grep -qxF "${name}_${suffix}" && echo "${name}_${suffix}"
    done
    printf '%s\n' "$present" | grep -xE "${name}_postgres_pg[0-9]+" || true
}

# Whether a container of exactly this name exists. Asked before docker stop or
# rm, which fall back to a container ID starting with the name when no
# container has it: a site named 'cafe' must never reach container cafe12...
container_exists() {
    [ "$DOCKER" = true ] || return 1
    "$ENGINE" ps -a --format '{{.Names}}' 2>/dev/null | grep -qxF "$1"
}

# Whether NAME is a site in its own right on this machine: its own container,
# volumes or state directory. A real site can be named <site>_test or
# <site>-le-ssl, which this site's test twin and certbot vhost are also named.
another_site() {
    container_exists "$1" || [ -n "$(site_volumes "$1")" ] || [ -d "$SITES_STATE/$1" ]
}

# Why the site's container is not one install.sh made, or nothing when it is:
# it runs the site's own image (joinery-<site>, any tag: a rebase's rollback
# runs pre-rebase-pg<major>) and every mount is one of the site's own named
# volumes, or the host's restrictions read-only. This script knows how to
# remove only that shape; a container made
# by hand may hold a database, a bind mount or another site's volume.
container_not_ours() {
    local image mounts m name suffix own
    image=$("$ENGINE" inspect -f '{{.Config.Image}}' "$SITE_NAME" 2>/dev/null) || { echo "it could not be inspected"; return 0; }
    image=$(site_engine_image "$image")
    case "$image" in
        "joinery-${SITE_NAME}"|"joinery-${SITE_NAME}:"*) ;;
        *) echo "it runs the image '${image}', not joinery-${SITE_NAME}"; return 0 ;;
    esac
    mounts=$("$ENGINE" inspect -f '{{range .Mounts}}{{.Type}}:{{.Name}}:{{.Source}}:{{.Destination}}:{{.RW}} {{end}}' "$SITE_NAME" 2>/dev/null) \
        || { echo "its mounts could not be read"; return 0; }
    local type src dest rw
    for m in $mounts; do
        IFS=: read -r type name src dest rw <<< "$m"
        # The host's restrictions, read-only, which install.sh gives every site
        # on a host that has them: the host's, not the site's, so it stays.
        if [[ "$type" == "bind" && "$dest" == "$HOST_RESTRICTIONS_DIR" && "$rw" == "false" \
            && "$src" == "${FS}${HOST_RESTRICTIONS_DIR}" ]]; then
            continue
        fi
        if [[ "$type" != volume ]]; then
            echo "it has a ${type} mount (${src})"; return 0
        fi
        own=false
        for suffix in $SITE_VOLUME_SUFFIXES; do
            [ "$name" = "${SITE_NAME}_${suffix}" ] && own=true
        done
        if [ "$own" = false ]; then
            echo "it mounts the volume '${name}', which is not one of this site's"; return 0
        fi
    done
}

# Check for Docker container — or its volumes. Volumes alone happen when an
# earlier removal deleted the container and then failed on `docker volume rm`;
# a re-run must see that as a docker site still needing removal, not as
# nothing (which would verify the site gone while its data sits orphaned).
if [ "$DOCKER" = true ]; then
    if container_exists "$SITE_NAME"; then
        IS_DOCKER=true
    elif [ -n "$(site_volumes)" ]; then
        IS_DOCKER=true
    elif "$ENGINE" network inspect "${SITE_NAME}_net" > /dev/null 2>&1; then
        IS_DOCKER=true
    fi
fi

# A container this script did not make is refused before anything is removed.
if container_exists "$SITE_NAME"; then
    NOT_OURS=$(container_not_ours)
    if [ -n "$NOT_OURS" ]; then
        echo "ERROR: the container '$SITE_NAME' is not one install.sh made: ${NOT_OURS}."
        echo "Nothing was removed. Remove it by hand, knowing what it holds."
        exit 1
    fi
fi

# certbot's SSL vhost is this site's only when no site of that name exists.
if [ -f "$LE_SSL_FILE" ] && { another_site "$SITE_NAME-le-ssl" || [ -d "$WEB_DIR/$SITE_NAME-le-ssl" ]; }; then
    LE_SSL_FILE=""
fi

# Whether the site's host part is a container's reverse proxy: its container
# was found, or its vhost proxies (default_proxy_vhost.conf) rather than
# serving a DocumentRoot. A re-run after the container went still finds the
# proxy vhost, and must not be taken for a bare-metal site.
HOST_PROXY="$IS_DOCKER"
if [ "$HOST_PROXY" = false ] && [ -f "$VIRTUALHOST_FILE" ] && grep -qE '^[[:space:]]*ProxyPass[[:space:]]+/[[:space:]]+http://127\.0\.0\.1:' "$VIRTUALHOST_FILE"; then
    HOST_PROXY=true
fi

# A bare-metal site's test twin (install.sh site --with-test-site). An older
# one shares the site's vhost; one made since _site_init.sh 3.16 has its own,
# <site>_test.conf, serving test.<this site's domain>. Behind a container's
# proxy there is none, and a <site>_test with its own container, volumes or
# state, or with a vhost serving anything else, is another site.
first_server_name() {
    sed -n -E 's/^[[:space:]]*[Ss][Ee][Rr][Vv][Ee][Rr][Nn][Aa][Mm][Ee][[:space:]]+([^[:space:]]+).*/\1/p' "$1" 2>/dev/null \
        | head -n 1 | tr 'A-Z' 'a-z'
}
TEST_VHOST_FILE="$APACHE_SITES/${SITE_NAME}_test.conf"
OWN_TEST_SITE=false
OWN_TEST_VHOST=false
if [ "$HOST_PROXY" = false ] && ! another_site "${SITE_NAME}_test"; then
    if [ ! -f "$TEST_VHOST_FILE" ]; then
        OWN_TEST_SITE=true
    else
        MAIN_SERVER_NAME="$(first_server_name "$VIRTUALHOST_FILE")"
        if [ -n "$MAIN_SERVER_NAME" ] && [ "$(first_server_name "$TEST_VHOST_FILE")" = "test.${MAIN_SERVER_NAME}" ]; then
            OWN_TEST_SITE=true
            OWN_TEST_VHOST=true
        fi
    fi
fi

# How root signs in as postgres: by peer, or on a machine not switched over yet
# with the password it had (_pg_admin.sh), read now, before the site's config
# goes. A fixture root (REMOVE_ACCOUNT_ROOT) uses the PGPASSWORD it is given.
ADMIN_PW_FALLBACK="${PGPASSWORD:-}"
PG_ADMIN_HELPER="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/../install_tools/_pg_admin.sh"
if [ -z "$FS" ] && [ -f "$PG_ADMIN_HELPER" ] && command -v psql >/dev/null 2>&1; then
    # shellcheck source=../install_tools/_pg_admin.sh
    . "$PG_ADMIN_HELPER"
    pg_admin_auth >/dev/null 2>&1 && ADMIN_PW_FALLBACK="${PGPASSWORD:-}"
fi
# A database named after the site on this machine's PostgreSQL, asked with that
# pair. When PostgreSQL gives no answer, DATABASE_UNASKED holds its words, on a
# machine that has a PostgreSQL server: a container host may have the client alone.
DATABASE_UNASKED=""
site_database_here() {
    local answer
    [ "$IS_DOCKER" = false ] || return 1
    command -v psql >/dev/null 2>&1 || return 1
    [[ "$SITE_NAME" =~ ^[a-z0-9][a-z0-9_-]*$ ]] || return 1
    if ! answer="$(PGPASSWORD="$ADMIN_PW_FALLBACK" timeout 30 psql -w -U postgres -d postgres -AtXc "SELECT 1 FROM pg_database WHERE datname = '$SITE_NAME'" < /dev/null 2>&1)"; then
        if compgen -G "$FS/etc/postgresql/*/main" > /dev/null; then
            DATABASE_UNASKED="$(printf '%s\n' "$answer" | grep -E '^(psql:|ERROR|FATAL)' | tail -n 1)"
            [ -n "$DATABASE_UNASKED" ] || DATABASE_UNASKED="$(printf '%s\n' "${answer:-psql gave no answer within 30 seconds}" | sed -n 1p)"
        fi
        return 1
    fi
    # By line: a server may warn and answer (a collation version mismatch after a system upgrade).
    printf '%s\n' "$answer" | grep -qx 1
}

# This site, and its own test site where it has one: what goes in this removal.
SITES_GOING="$SITE_NAME"
[ "$OWN_TEST_SITE" = true ] && SITES_GOING="$SITES_GOING ${SITE_NAME}_test"

# What core's host installers wrote for a bare-metal site outside its tree
# (site_housekeeping.sh, install_unseal_daemon.sh), one path a line, those that
# are there. A site may be called 'agent' or 'unseal-shop', and
# /etc/cron.d/joinery-agent is the agent's: a cron or rotation file is the
# site's only when it names the site's own folder.
site_host_files() {  # SITE
    local site="$1" f
    for f in "$FS/etc/cron.d/joinery-$site" "$FS/etc/logrotate.d/joinery-$site"; do
        if grep -qsF "/var/www/html/$site/" "$f"; then echo "$f"; fi
    done
    if grep -qsF "/var/lib/joinery-unseal/$site/" "$FS/etc/cron.d/joinery-unseal-$site"; then
        echo "$FS/etc/cron.d/joinery-unseal-$site"
    fi
    for f in "$FS/etc/systemd/system/joinery-unseal-$site.service" "$FS/etc/tmpfiles.d/joinery-unseal-$site.conf" \
             "$FS/etc/joinery-unseal/$site" "$FS/var/lib/joinery-unseal/$site" \
             "$FS/run/joinery-unseal/$site" "$FS/run/joinery-unseal/$site.hold" "$FS/var/log/joinery-unseal-$site.log"; do
        if [ -e "$f" ]; then echo "$f"; fi
    done
    return 0
}

# Stops the site's mail-unlock service, then takes site_host_files away. A
# service that does not stop keeps its files, so the verdict names them.
remove_site_host_files() {  # SITE
    local site="$1" f unit="joinery-unseal-$1.service" stays="" reload=""
    if [ -f "$FS/etc/systemd/system/$unit" ]; then
        if systemctl disable --now "$unit" > /dev/null 2>&1; then
            reload=yes
        else
            stays=yes
            echo "WARNING: $unit could not be stopped, so its files stay"
        fi
    elif [ -z "$FS" ] && [ -f "/var/lib/joinery-unseal/$site/launch" ]; then
        # Its keepalive first, or it starts again; a site 'unseal-shop' has a file of that name too.
        if grep -qsF "/var/lib/joinery-unseal/$site/" "/etc/cron.d/joinery-unseal-$site"; then
            rm -f "/etc/cron.d/joinery-unseal-$site"
        fi
        bash "/var/lib/joinery-unseal/$site/launch" stop "$site" > /dev/null 2>&1 || true
    fi
    while IFS= read -r f; do
        case "$f" in */joinery-unseal*) [ -z "$stays" ] || continue ;; esac
        rm -rf "${f:?}" && echo "Removed: $f"
    done < <(site_host_files "$site")
    if [ -n "$reload" ]; then systemctl daemon-reload > /dev/null 2>&1 || true; fi
}

# What is left outside the trees that are gone, of a site and its own test site.
# A tree that is still there keeps its files: asked to remove a 'foo' that was
# never here, a live foo_test is no trace of it. As with the database below, a
# container's name says nothing about this machine's own files.
host_files_left_here() {
    local going
    [ "$HOST_PROXY" = false ] || return 1
    for going in $SITES_GOING; do
        if [ ! -d "$WEB_DIR/$going" ] && [ -n "$(site_host_files "$going")" ]; then return 0; fi
    done
    return 1
}

# Check for bare-metal installation: its tree, its vhost, or (a removal that
# stopped part way) only its database, left on this machine's PostgreSQL, or
# only what was written for it outside its tree.
if [ -d "$SITE_ROOT" ] || [ -f "$VIRTUALHOST_FILE" ] || [ -f "$LE_SSL_FILE" ]; then
    IS_BAREMETAL=true
elif site_database_here; then
    IS_BAREMETAL=true
    echo "Only the database of '$SITE_NAME' is left on this machine (its tree and virtual host are gone): it goes, with its role."
elif host_files_left_here; then
    IS_BAREMETAL=true
    echo "Only files outside the tree of '$SITE_NAME' were found on this machine (its tree and virtual host are gone): they go."
fi

# A bare-metal site's databases on this machine's PostgreSQL: its own, and the
# test suite's (its config's dbname_test, test_<site>) when it names that; its
# test twin's the same way. Names this script composes, never a name a config
# supplies: a copied config may name another site's database.
# A sed, not _config_value.php: this script runs where PHP may not (its gate
# fixture, a box being torn down). A generated password is alphanumeric, so the
# literal has no escaped quote to misread; one set by hand with a quote in it
# would be read wrong here, and dropdb would then prompt or fail, never drop
# the wrong thing.
config_value() {  # FILE NAME
    sed -n "s/^[[:space:]]*\$this->settings\['$2'\][[:space:]]*=[[:space:]]*'\([^']*\)'.*/\1/p" "$1" 2>/dev/null | head -n 1
}
SITE_DATABASES=""
DB_PASSWORD=""
if [ "$IS_BAREMETAL" = true ] && [ "$HOST_PROXY" = false ]; then
    for db_site in $SITES_GOING; do
        db_config="$WEB_DIR/$db_site/config/Globalvars_site.php"
        SITE_DATABASES="$SITE_DATABASES $db_site"
        [ "$(config_value "$db_config" dbname_test)" = "test_${db_site}" ] && SITE_DATABASES="$SITE_DATABASES test_${db_site}"
        # The role goes with the databases.
        # The role is the name site_db_role.sh gives it, composed here like the
        # database names, so a site whose config is already gone (a removal
        # that stopped part way) still loses its role; IF EXISTS covers a site
        # that never had one.
        SITE_DB_ROLES="${SITE_DB_ROLES:-} joinery_${db_site}"
    done
    DB_PASSWORD="$ADMIN_PW_FALLBACK"
fi

# The machine's host converger unit, when it runs for this site or its own test
# site (whichever the runner was last run for): its service or cron line is install_host_converger.sh's '--when-changed SITE ROOT'.
CONVERGER_UNITS=("$FS/etc/systemd/system/joinery-host-converger.service" "$FS/etc/systemd/system/joinery-host-converger.timer" "$FS/etc/systemd/system/joinery-host-converger.path")
CONVERGER_CRON="$FS/etc/cron.d/joinery-host-converger"
converger_names_site() {  # FILE
    local going
    for going in $SITES_GOING; do
        if grep -qE -- " --when-changed ${going} /var/www/html/${going}( |\$)" "$1" 2>/dev/null; then return 0; fi
    done
    return 1
}
converger_runs_for_site() {
    converger_names_site "${CONVERGER_UNITS[0]}" || converger_names_site "$CONVERGER_CRON"
}

# The databases present, one per line; non-zero with PostgreSQL's words when
# it cannot be asked. Never prompts: -w, and no terminal to read from.
pg_databases() {
    PGPASSWORD="$DB_PASSWORD" timeout 60 psql -w -U postgres -d postgres -AtXc 'SELECT datname FROM pg_database' < /dev/null 2>&1
}

# render_vhost.sh's records beside a vhost: what it last wrote (.rendered) and
# the hash of a render that stopped Apache (.refused). Lists those left of this
# site's vhost, and of its own test site's, once the vhost itself is gone: a
# vhost still here is still compared with its record.
vhost_records() {
    local vh record
    for vh in "$VIRTUALHOST_FILE" $( [ "$OWN_TEST_SITE" = true ] && printf '%s' "$TEST_VHOST_FILE" ); do
        [ -f "$vh" ] && continue
        for record in "${vh%/*}/.${vh##*/}.rendered" "${vh%/*}/.${vh##*/}.refused"; do
            [ -f "$record" ] && printf '%s\n' "$record"
        done
    done
    return 0
}

# What an install that never finished is known by (install.sh new_site_mark).
# It says that what is there under the name may be removed, so it stays while
# anything is left and goes once the site is verified gone.
clear_unfinished_install_mark() {
    rm -f "$FS/etc/joinery/new-site/${SITE_NAME:?}" || echo "WARNING: $FS/etc/joinery/new-site/$SITE_NAME could not be removed"
}

# The marks other scripts leave for this site by exact path: hold_container.sh's
# 'held' (a switch-over's old container held stopped), site_quiet_host.sh's
# 'quiet' (the host's record of a dormant copy or a frozen source) and 'forward'
# (where it forwards a switched site's requests), site_certificate_stage.sh's
# 'certificate-staged', suspended_page.sh's 'suspended', and the run spec
# (_site_run_spec.sh's run_spec_path); what recreate_site.sh leaves when it is
# stopped part way ('replacing', and 'recreate.env', which holds the database
# password), its hold and its two logs; and the records above. Cleared on
# every path through this script, so a new site given this name starts clean.
# Only a plain file is a mark: on a bare-metal site held/ is _site_state.sh's
# folder of the site's cron files while it is quiet, which is not this
# script's, and rm -f on it would stop the run. The rest of the site's state
# directory is not this script's to remove.
clear_site_marks() {
    local mark path f
    for mark in held quiet forward certificate-staged suspended run_spec disk_allowance replacing; do
        path="${SITES_STATE:?}/${SITE_NAME:?}/${mark}"
        if [ -f "$path" ] || [ -L "$path" ]; then
            rm -f "$path"
        fi
    done
    rm -f "${SITES_STATE:?}/${SITE_NAME:?}/recreate.env" "$FS/var/lib/joinery/site-refresh/held/${SITE_NAME:?}" \
        "$FS/var/log/joinery/recreate/${SITE_NAME:?}.failed.log" "$FS/var/log/joinery/recreate/${SITE_NAME:?}.build.log" || echo "WARNING: what recreate_site.sh kept of ${SITE_NAME} could not be removed"
    for f in $(vhost_records); do
        rm -f "$f" || echo "WARNING: $f could not be removed"
    done
    # The site's XFS projects on a disk pool (docker_disk_pool.sh): the
    # allowance's and its own backups and deploy volumes', by exact name. Each
    # is joinery_<site> or joinery_<site>.<volume>, and no site name holds a
    # dot, so another site whose name begins with this one's keeps its own.
    local projid="${SITES_STATE%/joinery/sites}/projid" projects="${SITES_STATE%/joinery/sites}/projects" ids name
    [ -f "$projid" ] || return 0
    ids=""
    for name in "joinery_${SITE_NAME}" "joinery_${SITE_NAME}.backups" "joinery_${SITE_NAME}.deploy"; do
        ids="$ids $(awk -F: -v n="$name" '$1 == n { print $2 }' "$projid")"
    done
    for f in "$projid" "$projects"; do
        [ -f "$f" ] || continue
        awk -F: -v ids=" $ids " -v site="$SITE_NAME" '
            FILENAME ~ /projid$/ && ($1 == "joinery_" site || $1 == "joinery_" site ".backups" || $1 == "joinery_" site ".deploy") { next }
            FILENAME ~ /projects$/ && index(ids, " " $1 " ") { next }
            { print }' "$f" > "${f}.tmp.$$" && mv -f "${f}.tmp.$$" "$f"
    done
}

# The certificates the vhost serves with, read before the vhost goes: each
# Let's Encrypt lineage (/etc/letsencrypt/live/<name>/) and placeholder
# directory (/etc/ssl/joinery/<domain>) it names. Names only; the sibling
# script re-validates each and refuses one another enabled site still uses.
SITE_VHOSTS="$VIRTUALHOST_FILE $LE_SSL_FILE"
[ "$OWN_TEST_VHOST" = true ] && SITE_VHOSTS="$SITE_VHOSTS $TEST_VHOST_FILE"
CERT_NAMES=""
for vh in $SITE_VHOSTS; do
    [ -f "$vh" ] || continue
    CERT_NAMES="$CERT_NAMES"$'\n'$( { grep -oE '/etc/letsencrypt/live/[a-z0-9.-]+/' "$vh" | cut -d/ -f5
                    grep -oE '/etc/ssl/joinery/[a-z0-9.-]+' "$vh" | cut -d/ -f5; } 2>/dev/null )
done
CERT_NAMES=$(printf '%s\n' "$CERT_NAMES" | grep -v '^$' | sort -u)
# The sibling is read now: a site's own machine runs this from the tree it
# removes, and the certificates go only after the vhost, when that tree is gone.
CERT_TOOL=""
if [ -n "$CERT_NAMES" ] && [ -f "$HERE/remove_site_certificate.sh" ]; then
    CERT_TOOL="$(cat "$HERE/remove_site_certificate.sh")"
fi
# Every name the vhost served, for the certificate retry each may have armed.
SERVED_NAMES=""
for vh in $SITE_VHOSTS; do
    [ -f "$vh" ] || continue
    SERVED_NAMES="$SERVED_NAMES"$'\n'$(grep -iE '^[[:space:]]*Server(Name|Alias)[[:space:]]' "$vh" 2>/dev/null \
        | sed -E 's/^[[:space:]]*[Ss][Ee][Rr][Vv][Ee][Rr]([Nn][Aa][Mm][Ee]|[Aa][Ll][Ii][Aa][Ss])[[:space:]]+//' | tr ' \t' '\n\n' | tr 'A-Z' 'a-z')
done
SERVED_NAMES=$(printf '%s\n%s\n' "$SERVED_NAMES" "$CERT_NAMES" | grep -E '^[a-z0-9][a-z0-9.-]{0,252}$' | sort -u)

if [ "$IS_DOCKER" = false ] && [ "$IS_BAREMETAL" = false ] && [ -n "$DATABASE_UNASKED" ]; then
    echo "ERROR: nothing of '$SITE_NAME' was found here, but PostgreSQL did not answer, so its database may still be on this machine:"
    echo "  $DATABASE_UNASKED"
    echo "Nothing was removed. Start PostgreSQL and run this again; or, if this machine no longer has a PostgreSQL"
    echo "server and only its settings folder stayed, remove /etc/postgresql and run this again."
    echo "DECOMMISSION_FAILED_VERIFY $SITE_NAME"
    exit 1
fi
if [ "$IS_DOCKER" = false ] && [ "$IS_BAREMETAL" = false ]; then
    # Nothing to remove. This is idempotent success, not an error: a decommission
    # job re-run (or a teardown that already happened) must not fail here. The
    # marker lets the caller distinguish "already gone" from "removed just now".
    clear_site_marks
    clear_unfinished_install_mark
    # Nothing of the site is left under its id block: a claim on it goes too.
    rm -f "$SITES_STATE/$SITE_NAME/idblock"
    echo "No site found with name '$SITE_NAME':"
    echo "  - No Docker container or volumes named '$SITE_NAME'"
    echo "  - No directory at $SITE_ROOT"
    echo "  - No virtual host at $VIRTUALHOST_FILE"
    if [ "$IS_DOCKER" = false ] && command -v psql >/dev/null 2>&1; then
        echo "  - No PostgreSQL database named '$SITE_NAME' on this machine"
    fi
    echo "REMOVE_ACCOUNT_NOTHING $SITE_NAME"
    echo "DECOMMISSION_VERIFIED $SITE_NAME"
    exit 0
fi

# =============================================================================
# CONFIRMATION
# =============================================================================

echo "WARNING: This will completely remove site '$SITE_NAME' and all its data!"
echo ""

if [ "$IS_DOCKER" = true ]; then
    echo "Detected: DOCKER deployment"
    echo "This includes:"
    echo "  - Docker container: $SITE_NAME"
    echo "  - Docker volumes: ${SITE_NAME}_<name> for each of: $SITE_VOLUME_SUFFIXES"
    echo "  - Docker image: joinery-${SITE_NAME}:latest"
fi

if [ "$IS_BAREMETAL" = true ]; then
    if [ "$HOST_PROXY" = true ]; then
        echo ""
        # On a Docker host these are the container's reverse proxy: its vhost,
        # the host-side logs folder install.sh makes, and its certificates.
        echo "Also on the host: the container's proxy"
        echo "This includes:"
        echo "  - Host-side folder (proxy logs): $SITE_ROOT"
    else
        echo "Detected: BARE-METAL deployment"
        echo "This includes:"
        echo "  - Website files: $SITE_ROOT"
        if [ "$OWN_TEST_SITE" = true ]; then
            echo "  - Test site files: $TEST_SITE_ROOT"
        fi
        for db in $SITE_DATABASES; do
            echo "  - PostgreSQL database: $db"
        done
    fi
    echo "  - Apache virtual host: $VIRTUALHOST_FILE"
    if [ -f "$LE_SSL_FILE" ]; then
        echo "  - Apache SSL virtual host: $LE_SSL_FILE"
    fi
    if [ "$OWN_TEST_VHOST" = true ]; then
        echo "  - Test site's Apache virtual host: $TEST_VHOST_FILE"
    fi
    for cert in $CERT_NAMES; do
        echo "  - HTTPS certificate: $cert"
    done
fi

echo ""
echo "This action CANNOT be undone!"
echo ""

if [ "$ASSUME_YES" = false ]; then
    read -p "Are you sure you want to continue? (type 'yes' to confirm): " confirm
    if [ "$confirm" != "yes" ]; then
        echo "Operation cancelled."
        exit 0
    fi
fi

# recreate_site.sh replaces a site's container, some nights on its own: it
# takes the old one away and runs a new one on the same volumes, so a site
# removed meanwhile came back. Its lock is held here until this exits, and a
# replacement under way refuses the removal. install.sh runs this while it
# holds the lock itself: the lock's file is then open on a descriptor this run
# was given, and locking that descriptor again succeeds for its holder alone.
hold_replacement_lock() {
    local lock="$FS/run/joinery/recreate.${SITE_NAME}.lock" fd
    mkdir -p "$FS/run/joinery" && chmod 755 "$FS/run/joinery"
    for fd in /proc/self/fd/*; do
        [ "$fd" -ef "$lock" ] && flock -n "${fd##*/}" && return 0
    done
    exec 7>>"$lock" || { echo "ERROR: the lock ${lock} could not be opened. Nothing was removed."; return 1; }
    flock -n 7 && return 0
    echo "ERROR: the container of '$SITE_NAME' is being made, replaced or removed by another run (it holds ${lock}). Nothing was removed; run this again when it has finished."
    return 1
}
if [ "$IS_DOCKER" = true ]; then
    hold_replacement_lock || exit 1
fi

# The host converger runs the installers against this site every minute
# (_plugin_installers_start.sh). One that ran during the removal wrote the
# site's cache back after its folder went, a stray directory named like a site
# (B3). The removal holds the converger's own lock, as a restore does, until
# it exits.
if [ -f "$HERE/host_runner_lock.sh" ]; then
    # shellcheck source=host_runner_lock.sh
    . "$HERE/host_runner_lock.sh"
    hold_host_runner_lock "$SITE_NAME" "$SITE_ROOT" "Nothing was removed." || exit 1
else
    echo "WARNING: host_runner_lock.sh is not beside this script, so the host converger is not held off while ${SITE_NAME} is removed."
fi

# The site's id block is claimed before anything of it goes, so no run that
# stops part way (or an install beside this one) frees it while its files are
# still owned by it; only a removal verified gone drops the claim (VERIFY GONE).
if [ -n "$SITE_IDBLOCK" ]; then
    mkdir -p "$SITES_STATE/$SITE_NAME" && printf '%s\n' "$SITE_IDBLOCK" > "$SITES_STATE/$SITE_NAME/idblock"
fi

# =============================================================================
# DOCKER REMOVAL
# =============================================================================

if [ "$IS_DOCKER" = true ]; then
    echo ""
    echo "=== Removing Docker site ==="

    if container_exists "$SITE_NAME"; then
        echo "Stopping container..."
        if "$ENGINE" stop "$SITE_NAME" 2>/dev/null; then
            echo "Container stopped: $SITE_NAME"
        else
            echo "Container was not running or already stopped"
        fi

        echo "Removing container..."
        if "$ENGINE" rm "$SITE_NAME" 2>/dev/null; then
            echo "Container removed: $SITE_NAME"
        else
            echo "WARNING: Failed to remove container"
        fi
    else
        echo "No container named $SITE_NAME"
    fi

    # The site's own network (specs/node_outbound_and_transfer.md WP2): the one
    # its run spec names, or the one named for it when the spec is already gone.
    SITE_NETWORK=$(sed -n 's/^network=//p' "$SITES_STATE/${SITE_NAME}/run_spec" 2>/dev/null | tail -1)
    SITE_NETWORK="${SITE_NETWORK:-${SITE_NAME}_net}"
    if "$ENGINE" network inspect "$SITE_NETWORK" > /dev/null 2>&1; then
        if "$ENGINE" network rm "$SITE_NETWORK" > /dev/null 2>&1; then
            echo "Network removed: $SITE_NETWORK"
        else
            echo "WARNING: Failed to remove network: $SITE_NETWORK"
        fi
    fi

    # Remove volumes
    echo "Removing volumes..."
    VOLUMES=$(site_volumes)
    if [ -n "$VOLUMES" ]; then
        for vol in $VOLUMES; do
            if "$ENGINE" volume rm "$vol" 2>/dev/null; then
                echo "  Removed volume: $vol"
            else
                echo "  WARNING: Failed to remove volume: $vol"
            fi
        done
    else
        echo "  No volumes found for $SITE_NAME"
    fi

    # Its images: the one it runs, the ones recreate_site.sh keeps to go back to
    # (:previous), as the last that failed (:failed) or was building (:next), and
    # any rebase_site_container.sh kept (:pre-rebase-pg<major>).
    echo "Removing Docker images..."
    IMAGES=$("$ENGINE" images --format '{{.Repository}}:{{.Tag}}' 2>/dev/null \
        | while read -r i; do site_engine_image "$i"; done | grep -xE "joinery-${SITE_NAME}:(latest|previous|failed|next|pre-rebase-pg[0-9]+)" || true)
    if [ -n "$IMAGES" ]; then
        for image in $IMAGES; do
            if "$ENGINE" rmi "$image" > /dev/null 2>&1; then
                echo "Image removed: $image"
            else
                echo "WARNING: Failed to remove image: $image"
            fi
        done
    else
        echo "No image for $SITE_NAME"
    fi

    # The host's outbound limits stop naming the site (outbound_limits.sh;
    # the unit is spelled here because this script sources only the engine helper).
    clear_site_marks
    if [ -f "$FS/etc/systemd/system/joinery-limits.service" ]; then
        systemctl start joinery-limits.service > /dev/null 2>&1 \
            || echo "WARNING: the outbound limits did not follow the removal; their timer tries again within five minutes"
    fi

    # Its build directory, and a rebase's working directory (it holds a dump).
    for dir in "$FS/root/${SITE_NAME:?}-build" "$FS/root/rebase/${SITE_NAME:?}"; do
        if [ -d "$dir" ]; then
            rm -rf "${dir:?}"
            echo "Removed: $dir"
        fi
    done

    echo "Docker cleanup complete."
fi

# =============================================================================
# BARE-METAL REMOVAL
# =============================================================================

if [ "$IS_BAREMETAL" = true ]; then
    echo ""
    if [ "$HOST_PROXY" = true ]; then
        echo "=== Removing the container's proxy on the host ==="
    else
        echo "=== Removing bare-metal site ==="
    fi
    # What the plugins' host removers left, for the verdict (VERIFY GONE).
    PLUGIN_LEFTOVERS=""

    # Disable Apache site if enabled
    echo "Disabling Apache site..."
    if [ -f "$VIRTUALHOST_FILE" ]; then
        a2dissite "$SITE_NAME.conf" 2>/dev/null || echo "Site was not enabled or already disabled"
    else
        echo "Virtual host file does not exist, skipping Apache disable"
    fi
    if [ -f "$LE_SSL_FILE" ]; then
        a2dissite "$SITE_NAME-le-ssl.conf" 2>/dev/null || echo "SSL site was not enabled or already disabled"
    fi
    if [ "$OWN_TEST_VHOST" = true ]; then
        a2dissite "${SITE_NAME}_test.conf" 2>/dev/null || echo "Test site was not enabled or already disabled"
    fi

    # Test Apache configuration
    echo "Testing Apache configuration..."
    if ! apache2ctl configtest 2>/dev/null; then
        echo "WARNING: Apache configuration test failed, but continuing with cleanup"
    fi

    # Reload Apache
    echo "Reloading Apache..."
    if ! systemctl reload apache2 2>/dev/null; then
        echo "WARNING: Failed to reload Apache, but continuing with cleanup"
    fi

    # What runs for the site outside its tree stops before the tree goes: a
    # scheduled task started every minute would run half a site, then fail for ever.
    if [ "$HOST_PROXY" = false ]; then
        echo "Removing the site's scheduled tasks, log rotation and mail-unlock service..."
        for going in $SITES_GOING; do remove_site_host_files "$going"; done
    fi

    # The plugins' machine state goes before the tree. Every plugin on disk
    # with a declared host_remover (plugin.json) is run as root by the host
    # runner's --remove-site mode, under the lock this removal holds on
    # descriptor 9, while the site's config is still here for the removers to
    # read (a Postfix role and maps, DKIM keys, a gateway entry). A remover
    # that leaves something behind is named in the verdict below and the
    # removal goes on; the mode's own refusal (exit 2) is named too. A re-run
    # after a removal that stopped part way has no config: the removers cannot
    # run, and nothing a remover could do is left, so that is said with no
    # leftover. The site's own test site has a lock of its own, held for its
    # run; one with no config never ran an installer. A container site's plugins
    # install nothing on the host or converge from the host's own files, so the
    # proxy case runs none.
    run_plugin_removers() {  # SITE ROOT
        local site="$1" root="$2" of="" log rc left_plugin named=""
        [ "$site" = "$SITE_NAME" ] || of=" of its test site"
        echo "Running the plugins' host removers${of}..."
        log="$(mktemp)"
        # Through tee, so the transcript shows each remover as it runs; the
        # mode's exit is the pipeline's first. A password this script
        # signed in with (a machine not switched over to peer yet) goes down
        # as PGPASSWORD, so a remover does not have to find it again.
        (
            if [ "$site" != "$SITE_NAME" ] && ! hold_host_runner_lock "$site" "$root" "Its removers did not run."; then
                echo "plugin removers: the host runner lock of $site could not be held - refused, nothing ran"
                exit 2
            fi
            PGPASSWORD="${DB_PASSWORD:-$ADMIN_PW_FALLBACK}" bash "$PLUGIN_REMOVERS_TOOL" --remove-site "$site" "$root"
        ) 2>&1 | tee "$log"
        rc="${PIPESTATUS[0]}"
        case "$rc" in
            0) ;;
            1) while read -r left_plugin; do
                   named=yes
                   PLUGIN_LEFTOVERS="${PLUGIN_LEFTOVERS}  - plugin ${left_plugin}${of} left machine state behind; see its lines above"$'\n'
               done < <(sed -n 's/^plugin removers: \([a-z][a-z0-9_]*\): left something behind (.*/\1/p' "$log")
               [ -n "$named" ] || PLUGIN_LEFTOVERS="${PLUGIN_LEFTOVERS}  - a plugin${of} left machine state behind; see the removers' lines above"$'\n' ;;
            *) PLUGIN_LEFTOVERS="${PLUGIN_LEFTOVERS}  - the plugins' removers${of} did not run: $(grep '^plugin removers:' "$log" | tail -n 1 | sed 's/^plugin removers: //')"$'\n' ;;
        esac
        rm -f "$log"
    }
    if [ "$HOST_PROXY" = false ]; then
        PLUGIN_REMOVERS_TOOL="$HERE/../install_tools/_plugin_installers_start.sh"
        if [ ! -f "$SITE_ROOT/config/Globalvars_site.php" ]; then
            echo "The plugins' host removers cannot run: $SITE_ROOT/config/Globalvars_site.php is gone (a removal that stopped part way), and nothing a remover could do is left."
        elif [ ! -f "$PLUGIN_REMOVERS_TOOL" ]; then
            echo "WARNING: $PLUGIN_REMOVERS_TOOL is not beside this script, so the plugins' machine state was not taken off."
        else
            run_plugin_removers "$SITE_NAME" "$SITE_ROOT"
        fi
        if [ "$OWN_TEST_SITE" = true ] && [ -f "$TEST_SITE_ROOT/config/Globalvars_site.php" ] && [ -f "$PLUGIN_REMOVERS_TOOL" ]; then
            run_plugin_removers "${SITE_NAME}_test" "$TEST_SITE_ROOT"
        fi
    fi

    # Remove website directories. On a data root the site's folders are
    # mounts of /srv/joinery/sites/<site>: those go first, with the data
    # behind them, so rm meets ordinary directories.
    echo "Removing website directories..."
    # Not cd'd into: under set -e a missing directory would end the removal
    # here, unsaid, instead of at the warning below.
    DATA_ROOT_TOOL="$(dirname "${BASH_SOURCE[0]}")/../install_tools/joinery_data_root.sh"
    if [ -f "$DATA_ROOT_TOOL" ]; then
        for dr_site in $SITES_GOING; do
            JOINERY_HOST_ROOT="$FS" bash "$DATA_ROOT_TOOL" remove-site "$dr_site" \
                || { echo "ERROR: ${dr_site}'s folders on the data root could not be taken away (above); nothing more was removed."; exit 1; }
        done
    elif [ -f "$FS/etc/joinery/data_binds" ]; then
        echo "WARNING: this host has a data root, but $DATA_ROOT_TOOL is missing, so ${SITE_NAME}'s folders mounted from it cannot be taken away first."
    fi
    # A folder of the tree still mounted (a bind the data-root tool could not
    # take away) cannot be removed: said, and the removal stops here, so the
    # databases and the role are not dropped under a tree that is still there.
    if [ -d "$SITE_ROOT" ]; then
        rm -rf "${SITE_ROOT:?}" \
            || { echo "ERROR: $SITE_ROOT could not be removed (above): a folder of it is still mounted (findmnt -R $SITE_ROOT); nothing more was removed."; exit 1; }
        echo "Removed: $SITE_ROOT"
    else
        echo "Directory $SITE_ROOT does not exist"
    fi
    # Root's own records for the site (the request queue, transcripts, installer
    # records, the converge stamp): root's directory, beside no data of the site's.
    for going in $SITES_GOING; do
        if [ -d "$FS/var/lib/joinery/sites/${going:?}" ]; then
            rm -rf "$FS/var/lib/joinery/sites/${going:?}"
            echo "Removed: $FS/var/lib/joinery/sites/${going}"
        fi
        if [ -f "$FS/var/log/joinery/host_converger.${going:?}.log" ]; then
            rm -f "$FS/var/log/joinery/host_converger.${going:?}.log"*
        fi
    done

    if [ "$OWN_TEST_SITE" = true ]; then
        if [ -d "$TEST_SITE_ROOT" ]; then
            rm -rf "${TEST_SITE_ROOT:?}" \
                || { echo "ERROR: $TEST_SITE_ROOT could not be removed (above): a folder of it is still mounted (findmnt -R $TEST_SITE_ROOT); nothing more was removed."; exit 1; }
            echo "Removed: $TEST_SITE_ROOT"
        else
            echo "Directory $TEST_SITE_ROOT does not exist"
        fi
    elif [ -d "$TEST_SITE_ROOT" ]; then
        echo "Kept: $TEST_SITE_ROOT (not this site's test site)"
    fi

    # Remove Apache virtual host file
    echo "Removing Apache virtual host..."
    if [ -f "$VIRTUALHOST_FILE" ]; then
        rm -f "${VIRTUALHOST_FILE:?}"
        echo "Removed: $VIRTUALHOST_FILE"
    else
        echo "Virtual host file $VIRTUALHOST_FILE does not exist"
    fi
    if [ -f "$LE_SSL_FILE" ]; then
        rm -f "${LE_SSL_FILE:?}"
        echo "Removed: $LE_SSL_FILE"
    fi
    if [ "$OWN_TEST_VHOST" = true ]; then
        rm -f "${TEST_VHOST_FILE:?}"
        echo "Removed: $TEST_VHOST_FILE"
    fi
    # The vhost's backups (render_vhost.sh's .before-render.<time>, .bak, .new).
    for backup in "$VIRTUALHOST_FILE".* $( [ "$OWN_TEST_VHOST" = true ] && printf '%s ' "$TEST_VHOST_FILE".* ); do
        [ -f "$backup" ] || continue
        rm -f "${backup:?}"
        echo "Removed: $backup"
    done

    # Remove the certificates the vhost named, now that no vhost serves with
    # them: certbot stops renewing a domain that has left this machine.
    if [ -n "$CERT_NAMES" ]; then
        echo "Removing HTTPS certificates..."
        for cert in $CERT_NAMES; do
            if [ -n "$CERT_TOOL" ]; then
                if ! result=$(bash -c "$CERT_TOOL" remove_site_certificate.sh "$cert" 2>&1); then
                    echo "  WARNING: certificate $cert kept: $result"
                else
                    echo "  $result"
                fi
            else
                echo "  WARNING: certificate $cert kept: remove_site_certificate.sh is not beside this script"
            fi
        done
    fi
    # A certificate retry armed for any of its names (arm_ssl_retry.sh) stops:
    # left, it waits on for a name whose site is gone, and issues for it if the
    # name ever reaches this machine again.
    for name in $SERVED_NAMES; do
        if [ -f "$FS/etc/joinery/ssl-retry/${name}.conf" ] \
           || systemctl is-enabled --quiet "joinery-ssl-retry@${name}.timer" 2>/dev/null; then
            rm -f "$FS/etc/joinery/ssl-retry/${name}.conf"
            systemctl disable --now "joinery-ssl-retry@${name}.timer" > /dev/null 2>&1 || true
            echo "Stopped the certificate retry for ${name}"
        fi
    done

    # The site's databases live on the machine only for a bare-metal site; a
    # container's are in its volumes.
    # Each is dropped by name, its open connections ended (--force: the site
    # is going, and a cron run still holding one would refuse the drop). A
    # failure is said here and named again by the verdict below.
    if [ "$HOST_PROXY" = false ]; then
        echo "Removing PostgreSQL databases..."
        if ! PRESENT_DATABASES="$(pg_databases)"; then
            echo "WARNING: PostgreSQL could not be asked which databases are here: $(printf '%s' "$PRESENT_DATABASES" | head -n 1)"
            PRESENT_DATABASES="$SITE_DATABASES"
        fi
        for db in $SITE_DATABASES; do
            if ! printf '%s\n' $PRESENT_DATABASES | grep -qxF "$db"; then
                echo "Database '$db' does not exist or already removed"
            elif DROP_ERR="$(PGPASSWORD="$DB_PASSWORD" timeout 120 dropdb -w --force --if-exists -U postgres "$db" < /dev/null 2>&1)"; then
                echo "Removed database: $db"
            else
                echo "WARNING: database '$db' was not removed: $(printf '%s' "${DROP_ERR:-dropdb failed}" | head -n 1)"
            fi
        done
        # The site's own database role (site_db_role.sh) owns nothing once its
        # databases are gone; a role left behind is a login that opens nothing.
        for role in ${SITE_DB_ROLES:-}; do
            if [ "$(printf "SELECT 1 FROM pg_roles WHERE rolname = :'r';\n" | PGPASSWORD="$DB_PASSWORD" timeout 60 psql -w -U postgres -d postgres -AtX -v r="$role" 2>/dev/null)" != "1" ]; then
                echo "Database role '$role' does not exist or already removed"
            elif DROP_ERR="$(printf 'DROP ROLE IF EXISTS :"r";\n' | PGPASSWORD="$DB_PASSWORD" timeout 60 psql -w -U postgres -d postgres -XqA -v ON_ERROR_STOP=1 -v r="$role" 2>&1)"; then
                echo "Removed database role: $role"
            else
                echo "WARNING: database role '$role' was not removed: $(printf '%s' "${DROP_ERR:-psql failed}" | head -n 1)"
            fi
        done
    fi

    # The machine's host converger, when its unit runs for this site
    # (install_host_converger.sh writes one unit per machine, naming the site).
    # Left, it ticks every minute for a site that is gone, and it holds the
    # unit's name, so the machine's own converger (install_host_converger.sh
    # --machine, from the agent's support bundle) refuses to take it over and
    # the host is never converged again (B97). A run waiting on the lock this
    # removal holds is stopped with it.
    if [ "$HOST_PROXY" = false ] && converger_runs_for_site; then
        if converger_names_site "${CONVERGER_UNITS[0]}"; then
            systemctl stop joinery-host-converger.timer joinery-host-converger.path joinery-host-converger.service > /dev/null 2>&1 || true
            systemctl disable joinery-host-converger.timer joinery-host-converger.path > /dev/null 2>&1 || true
            rm -f "${CONVERGER_UNITS[@]}"
            systemctl daemon-reload > /dev/null 2>&1 || true
        fi
        if converger_names_site "$CONVERGER_CRON"; then
            rm -f "$CONVERGER_CRON"
        fi
        echo "Removed the host converger, which ran for ${SITE_NAME}"
        MACHINE_TREE="$FS/opt/joinery-agent/tree"
        if [ -f "$MACHINE_TREE/maintenance_scripts/install_tools/install_host_converger.sh" ]; then
            if bash "$MACHINE_TREE/maintenance_scripts/install_tools/install_host_converger.sh" --machine "$MACHINE_TREE"; then
                echo "The host converger runs for the machine (no site), from the agent's support bundle"
            else
                echo "WARNING: the host converger for the machine (no site) could not be installed from the agent's support bundle (above)"
            fi
        else
            echo "NOTE: the host converger for the machine (no site) comes with the agent's support bundle, which the agent fetches once it starts with no site here (systemctl restart joinery-agent)."
        fi
    fi

    clear_site_marks

    if [ "$HOST_PROXY" = true ]; then
        echo "Host proxy cleanup complete."
    else
        echo "Bare-metal cleanup complete."
    fi
fi

# =============================================================================
# VERIFY GONE
# =============================================================================
# Re-probe everything a removal is supposed to have taken away. The verdict
# marker is what a caller trusts — not the exit codes of the removal commands
# above, several of which warn-and-continue.

# A plugin whose host remover left machine state behind is a leftover like any
# other: the verdict names it, and the plane shows a failed decommission.
LEFTOVERS="${PLUGIN_LEFTOVERS:-}"
ENGINE_LEFT=false

if [ "$DOCKER" = true ]; then
    if ! timeout 30 "$ENGINE" info > /dev/null 2>&1; then
        LEFTOVERS="${LEFTOVERS}  - ${ENGINE} stopped answering, so its container and volumes could not be checked"$'\n'
        ENGINE_LEFT=true
    else
        if container_exists "$SITE_NAME"; then
            LEFTOVERS="${LEFTOVERS}  - Docker container still present: $SITE_NAME"$'\n'
            ENGINE_LEFT=true
        fi
        LEFT_VOLUMES=$(site_volumes)
        if [ -n "$LEFT_VOLUMES" ]; then
            LEFTOVERS="${LEFTOVERS}  - Docker volumes still present: $(echo "$LEFT_VOLUMES" | tr '\n' ' ')"$'\n'
            ENGINE_LEFT=true
        fi
        if "$ENGINE" network inspect "${SITE_NETWORK:-${SITE_NAME}_net}" > /dev/null 2>&1; then
            LEFTOVERS="${LEFTOVERS}  - Docker network still present: ${SITE_NETWORK:-${SITE_NAME}_net}"$'\n'
        fi
    fi
fi

# The site's id block stays taken while anything of it is left under its ids:
# a new site given the block would own what is left (site_container_engine D4).
# Its claim, made before the removal began, stays until a removal verifies it gone.
if [ -n "$SITE_IDBLOCK" ]; then
    if [ "$ENGINE_LEFT" = true ]; then
        LEFTOVERS="${LEFTOVERS}  - id block ${SITE_IDBLOCK} is kept for what is left of the site (${SITES_STATE#"$FS"}/${SITE_NAME}/idblock)"$'\n'
    else
        rm -f "$SITES_STATE/$SITE_NAME/idblock"
    fi
fi
# Its state folder goes once nothing is left in it, or the empty folder would
# keep the name looking like a site in its own right (another_site). A folder
# still holding a kept id block or anything else stays (B24).
rmdir "$SITES_STATE/$SITE_NAME" 2>/dev/null || true

for vh in $SITE_VHOSTS; do
    if [ -f "$vh" ]; then
        LEFTOVERS="${LEFTOVERS}  - Virtual host still present: $vh"$'\n'
    fi
done

for record in $(vhost_records); do
    LEFTOVERS="${LEFTOVERS}  - Record of its virtual host still present: $record"$'\n'
done

if [ -d "$SITE_ROOT" ]; then
    LEFTOVERS="${LEFTOVERS}  - Web root still present: $SITE_ROOT"$'\n'
fi
if [ "$OWN_TEST_SITE" = true ] && [ -d "$TEST_SITE_ROOT" ]; then
    LEFTOVERS="${LEFTOVERS}  - Test site still present: $TEST_SITE_ROOT"$'\n'
fi

if [ "$IS_BAREMETAL" = true ] && [ "$HOST_PROXY" = false ] && converger_runs_for_site; then
    LEFTOVERS="${LEFTOVERS}  - The host converger still runs for ${SITE_NAME}"$'\n'
fi

# What runs for it outside its tree, and what rotates its logs.
if [ "$IS_BAREMETAL" = true ] && [ "$HOST_PROXY" = false ]; then
    for going in $SITES_GOING; do
        while IFS= read -r left; do
            [ -n "$left" ] && LEFTOVERS="${LEFTOVERS}  - Still on the machine: $left"$'\n'
        done < <(site_host_files "$going")
    done
fi

# A bare-metal site's databases, asked of PostgreSQL itself.
if [ "$IS_BAREMETAL" = true ] && [ "$HOST_PROXY" = false ] && [ -n "$SITE_DATABASES" ]; then
    if ! LEFT_DATABASES="$(pg_databases)"; then
        LEFTOVERS="${LEFTOVERS}  - PostgreSQL could not be asked whether the databases are gone: $(printf '%s' "$LEFT_DATABASES" | head -n 1)"$'\n'
    else
        for db in $SITE_DATABASES; do
            if printf '%s\n' "$LEFT_DATABASES" | grep -qxF "$db"; then
                LEFTOVERS="${LEFTOVERS}  - Database still present: $db"$'\n'
            fi
        done
        for role in ${SITE_DB_ROLES:-}; do
            if [ "$(printf "SELECT 1 FROM pg_roles WHERE rolname = :'r';\n" | PGPASSWORD="$DB_PASSWORD" timeout 60 psql -w -U postgres -d postgres -AtX -v r="$role" 2>/dev/null)" = "1" ]; then
                LEFTOVERS="${LEFTOVERS}  - Database role still present: $role"$'\n'
            fi
        done
    fi
fi

# =============================================================================
# COMPLETE
# =============================================================================

echo ""
echo "=========================================="
echo "Site '$SITE_NAME' has been removed."
echo "=========================================="
echo ""
echo "REMOVE_ACCOUNT_OK $SITE_NAME"

if [ -n "$LEFTOVERS" ]; then
    echo "Removal ran but the site could not be verified gone:"
    printf '%s' "$LEFTOVERS"
    echo "DECOMMISSION_FAILED_VERIFY $SITE_NAME"
    exit 1
fi

clear_unfinished_install_mark
echo "DECOMMISSION_VERIFIED $SITE_NAME"
echo "You can now run 'install.sh site' to create a new site."
