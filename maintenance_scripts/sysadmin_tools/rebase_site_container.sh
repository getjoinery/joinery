#!/usr/bin/env bash
# rebase_site_container.sh — move a Docker site onto a newer base image whose
# PostgreSQL is a newer major version, carrying its database across.
#
# Version: 1.25 - a rollback runs nothing of a site whose code root may not run (site_code_refusal)
# Version: 1.24 - the database is put back by restore_database.sh, as any backup is: read whole first, loaded by a
#                user with no other rights, never by postgres. prepare reads a trial dump the same way and
#                refuses a database that holds more than tables and rows. The database is made here, with the
#                encoding and locale it had. Every statement here names pg_catalog's own functions (search_path)
# Version: 1.23 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
# Version: 1.22 - the site's agent is held between two jobs before its writes stop or its container goes: a job it
#                had in hand, or had just been handed, died with it and was never reported. swap refuses
#                while it is at work, with nothing changed
# Version: 1.21 - comments only: the roles restore never carries the postgres role (its lines are left out of
#                roles.sql), so the rebuilt container's postgres role has no password from the start
# Version: 1.20 - The rebuilt container signs root in as postgres by peer (specs/postgres_superuser_peer_auth.md):
#                no password is handed to install.sh or set in it. The old container is still read with the
#                password its environment carries, when it has one
# Version: 1.19 - the rollback keeps the state volume (SITE_state, root's record of the site) when the
#                rebuilt container made one, as it keeps the agent's (_site_run_spec.sh 1.19)
# Version: 1.18 - a site recreate_site.sh is replacing (its lock held, or its mark under an hour old) is refused
#                (reviewer2 WP8 re-check (4)).
# Version: 1.17 - keeps the release manifest the code matches (run_spec_code_manifest), the site root's or
#                the copy its config keeps, not the site root's as found (B6)
# Version: 1.16 - a site its host holds quiet (a dormant copy, a frozen source) is refused before
#                anything changes: its own state is in its container (run_spec_quiet_refusal,
#                specs/site_container_engine.md D9).
# Version: 1.15 - reviewer2 V1, R9, R10, S2: on the site container engine the agent's identity is unpacked on
#                the host (the engine's archive carries the site's host ids, which an id-mapped helper
#                cannot set) and the volume's root takes the folder's owner and mode, a volume the carry did not fill is removed, and an id map with other than
#                its four arguments stops the helper rather than run it as the host's root.
# Version: 1.14 - Runs on the engine this host's sites run on (site_engine, through the run spec helper):
#                Docker, or the site container engine (specs/site_container_engine.md WP3). There each
#                site has ids of its own, so the helpers that write into its volumes (the agent's
#                identity, the log directory's owners) run under its id map (run_spec_idmap_args);
#                an image's id is shown without Docker's sha256: prefix, which Podman's lacks.
# Version: 1.13 - rollback puts the recreated database volume back in the site's disk allowance
#                (docker_disk_pool.sh allow, multi_tenant_docker_hosts WP4; reviewer2 N4)
# Version: 1.12 - the image's locales are read whole before a database's is looked for in them, so
#                 the match cannot be lost to SIGPIPE under pipefail
# Version: 1.11 - rollback hands PostgreSQL's log directory back inside a container of the old
#                 image, by name: the host-side chown wrote the container's ids, which are not
#                 the owners on a host that remaps user ids (userns-remap, WP5 item 3).
# Version: 1.10 - stop_site_writes holds the container's supervisor (_site_supervisor.sh,
#                 specs/multi_tenant_docker_hosts.md WP2) before it stops PHP-FPM and cron,
#                 so neither is started again while the database is dumped.
# Version: 1.9 - prepare, swap and rollback check the run spec against the CPUs Docker counts
#                before anything stops (run_spec_fits_host). swap removed the container and
#                the database volume before install.sh refused the ceiling, and rollback's
#                docker run was refused the same way. The plan says none for no process limit.
# Version: 1.8 - The container is rebuilt from its run spec (_site_run_spec.sh; specs/
#                multi_tenant_docker_hosts.md WP0), so its limits survive the move: install.sh
#                reads the spec, and rollback recreates the old container from the copy kept at
#                prepare. A container made before specs existed has its spec recorded at
#                prepare. The old container's environment is kept as an env file, not as run
#                arguments. swap and rollback check what they need before they change anything;
#                a move swapped by 1.7 rolls back from its run_args list. A port install.sh does
#                not publish itself no longer refuses prepare when the run spec carries it; one the
#                spec does not carry still does.
# Version: 1.7 - No database access can be declared (specs/dns_resolvers_read_over_https.md WP7):
#                config/postgres_access.conf is not read. prepare refuses any pg_hba line
#                admitting a network address other than the Docker host. A database port
#                published on an address other than 127.0.0.1 is named in the plan as
#                dropped, not refused: with no network pg_hba line nothing can use it, and
#                the rebuild publishes it on 127.0.0.1. Any other hand-made binding still
#                refuses.
# Version: 1.6 - rollback brings back the old container, not just its image (B25). What upgrades
#                and the core installers had added in its own layer was gone: getjoinery's
#                rollback came up without PHP apcu and sqlite3, without its agent and the
#                host converger's cron, and with the image's pg_hba admitting 0.0.0.0/0.
#                Once the old start command has run, rollback installs the PHP extensions
#                the site's code declares plus every PHP package prepare recorded, runs
#                every core installer as a current image's start command does, waits for
#                the agent, and checks the manifest again.
# Version: 1.5 - Two things the rebuild replaced outside the site's volumes, found moving
#                joinerydemo. (1) The domain comes from the host vhost that proxies to the
#                site's web port, not the container's DOMAIN_NAME: joinerydemo's said
#                joinerydemo.site while the host served demo.getjoinery.com, install.sh
#                rendered the host vhost for the stale name, and the site went dark behind
#                its edge (526). getjoinery_orgs's says getjoinery.com, another site's name.
#                prepare refuses a site served under several names and names any other
#                enabled vhost file on its port; swap disables those once install.sh has
#                written <site>.conf. (2) The signed release manifest sits in the
#                container's own layer, not on a volume, and install.sh lays in whatever
#                release its upgrade server serves (0.8.426 over a 0.8.430 tree): the agent
#                then refuses every backup. swap carries the old container's manifest into
#                the new one and stops unless every file matches it; prepare and swap refuse
#                a site whose files already do not. swap keeps the site's host vhost files,
#                and rollback puts them back along with the manifest.
# Version: 1.4 - The old image is kept by its id, not its name. install.sh rebuilds under the
#                same name (joinery-<site>), so after one swap the name meant the new image;
#                a second swap then tagged that as the rollback image, and rollback started
#                PostgreSQL 16 data on an 18 image (found in rehearsal R1). rollback ends at
#                'rolled_back', so another swap needs a fresh prepare; prepare refuses while
#                a move is in flight; swap refuses a container whose image changed since
#                prepare, or a rollback tag that already names another image. rollback hands
#                PostgreSQL's log directory back to the old image's postgres user first: the
#                new image's start command gave it to its own, whose ids differ.
# Version: 1.3 - Writes stop without stopping the container. Apache is the container's main
#                process, so "service apache2 stop" ended the container, its restart
#                policy started it again, and swap died on the next command (found in
#                rehearsal R1). stop_site_writes stops PHP-FPM, cron, the agent and
#                Postfix instead, and refuses to go on unless the container is still
#                up with no PHP-FPM left. A command that fails outside a die names its line
#                (it ended the run with no message). swap and rollback end by waiting up to
#                three minutes for the site to answer: a container spends its first minute
#                or two running its installers, and the front page read 000 (swap) or 502
#                (rollback) while it did, and a prepare run then saw the image's own
#                pg_hba before housekeeping had replaced it.
# Version: 1.2 - The web port on 127.0.0.1 (install.sh 2.82 publishes a proxied site there) and a
#                database port on 127.0.0.1 or on the address config/postgres_access.conf
#                declares are bindings install.sh recreates, so none is refused. pg_hba lines are no
#                longer carried across: host_housekeeping.sh rebuilds pg_hba from that
#                file at every container start, so prepare names any network line the
#                file does not declare, which a rebuild drops. The trial dump's size is
#                shown to a tenth of a MB; a small site read as "0 MB".
# Version: 1.1 - prepare refuses a container that publishes a port install.sh will not recreate
#                (scrolldaddy publishes its database on the private network for its DNS
#                resolvers; a rebuild would put it back on loopback and cut them off), and
#                names any environment variable install.sh does not set.
# Version: 1.0
#
# A site container keeps its database on the `<site>_postgres` volume, one
# cluster per major under /var/lib/postgresql/<major>/main. A base image that
# carries a newer PostgreSQL cannot open that cluster, and the start command
# refuses to try. This moves the data the one way that also rebuilds every
# index under the new image's collation: a dump from the old server, restored
# into the new one.
#
# Run as root on the Docker host, from the extracted release that carries the
# target base image — its install.sh is what rebuilds the container, so the new
# container is exactly what a fresh install of this site would be.
#
#   rebase_site_container.sh <site> prepare     nothing destructive; the site keeps serving
#   rebase_site_container.sh <site> swap [-- <install.sh site flags>]
#                                               the site is down until this finishes
#   rebase_site_container.sh <site> rollback    back onto the old image and the old database
#   rebase_site_container.sh <site> finish      remove the rollback copies (after a week)
#
# prepare records what the move will need and refuses anything it cannot do:
# the database's name, encoding and locale (refused when the new image lacks
# the locale), every table's row count, the roles the container carries beyond
# its image, pg_hba lines admitting another machine (none may; a rebuild
# drops them), the site's run spec (recorded from the container if it has none
# yet; kept for rollback), the name the host's vhost serves the site under (install.sh
# rewrites that vhost for the name it is given), that every file matches the
# site's signed release manifest, and a trial dump's size against the disk
# free here.
#
# swap stops the site's writes, dumps the database, keeps a copy of the old
# database volume and the old image, rebuilds the container with install.sh
# on a fresh database volume (root signs in as postgres by peer, the role has
# no password), restores the site's roles (never postgres itself) and database,
# and restarts the site
# with its data in place. It then compares every table's row count with the
# count taken after writes stopped, and prints the rollback command on any
# difference.
#
# Nothing here ever prints a password. The database password is read inside
# the container from its own environment, so it is never on a host command line.

set -euo pipefail
# A command that fails outside a die names itself instead of ending the run silently.
trap 'echo "FATAL: line ${LINENO} failed (exit $?); the stage recorded in /root/rebase/<site>/state says where the move stands" >&2' ERR

SITE="${1:-}"
STAGE="${2:-}"
shift 2 2>/dev/null || true
INSTALL_FLAGS=()
if [ "${1:-}" = "--" ]; then shift; INSTALL_FLAGS=("$@"); fi

case "$STAGE" in prepare|swap|rollback|finish) ;; *)
    echo "usage: $0 <site> prepare|swap|rollback|finish [-- <install.sh site flags>]" >&2
    exit 2
esac
[[ "$SITE" =~ ^[a-z0-9_-]{1,50}$ ]] || { echo "invalid site name: ${SITE}" >&2; exit 2; }

WORK="/root/rebase/${SITE}"
STATE="${WORK}/state"
TOOLS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INSTALL_SH="$(cd "${TOOLS_DIR}/../install_tools" 2>/dev/null && pwd)/install.sh"
# shellcheck source=../install_tools/_site_run_spec.sh
. "${TOOLS_DIR}/../install_tools/_site_run_spec.sh"

say() { echo "[$(date -u +%H:%M:%S)] $*"; }
die() { echo "FATAL: $*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "run as root on the container host"
ENGINE="$(site_engine_bin)" || die "this machine's container engine could not be named"
command -v "$ENGINE" > /dev/null || die "${ENGINE} is not installed here"
run_spec_quiet_refusal "$SITE" && die "${SITE} is quiet on this host and is not rebuilt"
# A site recreate_site.sh is replacing is its until it ends: its lock tried
# (never held: install.sh, which swap runs, takes it), and a mark under an hour old.
if [ -e "/run/joinery/recreate.${SITE}.lock" ] && ! flock -n "/run/joinery/recreate.${SITE}.lock" true 2> /dev/null; then
    die "${SITE}'s container is being replaced (recreate_site.sh); nothing was changed"
fi
[ -f "/etc/joinery/sites/${SITE}/replacing" ] && [ -n "$(find "/etc/joinery/sites/${SITE}/replacing" -mmin -60 2> /dev/null)" ] \
    && die "${SITE}'s container is being replaced (/etc/joinery/sites/${SITE}/replacing); nothing was changed"

# An image id, short: Docker's carry a sha256: prefix, Podman's do not.
short_id() { local i="${1#sha256:}"; echo "${i:0:12}"; }

# The id map a helper container needs to write into the site's volumes as the
# site: on the site container engine its own block (run_spec_idmap_args), so a
# volume it is the first to mount is given to the site's ids; nothing on Docker,
# whose daemon maps every container alike. Sets IDMAP.
helper_idmap() {
    IDMAP=()
    if site_engine_is_podman; then
        [ -n "$(run_spec_get "$SITE" idblock)" ] || die "${SITE}'s run spec has no id block (idblock=)"
        mapfile -d '' IDMAP < <(run_spec_idmap_args "$SITE")
        # A failure inside the substitution is not seen here; without the four
        # arguments the helper would run as the host's root.
        [ "${#IDMAP[@]}" -eq 4 ] || die "${SITE}'s id block ($(run_spec_get "$SITE" idblock)) gave no id map; nothing was changed by the helper"
    fi
}

# The agent's identity, from the old container into ${SITE}_agent (made, empty):
# on the site engine the archive carries the site's own host ids, unpacked on
# the host as they are, which a container under the site's map cannot set; on
# Docker it carries the container's ids, written back by the old image.
carry_agent_identity() {
    local mp
    if site_engine_is_podman; then
        mp="$(vol_mp "${SITE}_agent")" && [ -d "$mp" ] || return 1
        site_engine cp "${SITE}:/etc/joinery-agent" - | tar -x -p --numeric-owner -C "$mp" || return 1
        # The volume's root takes the folder's own owner and mode (the engine
        # leaves a volume it did not fill as host root's), and its contents.
        # A folder, never a link a tenant planted in its place (--reference follows one).
        [ -d "$mp/joinery-agent" ] && [ ! -L "$mp/joinery-agent" ] || return 1
        chown --reference="$mp/joinery-agent" "$mp" && chmod --reference="$mp/joinery-agent" "$mp" \
            && find "$mp/joinery-agent" -mindepth 1 -maxdepth 1 -exec mv -t "$mp" {} + && rmdir "$mp/joinery-agent"
    else
        site_engine cp "${SITE}:/etc/joinery-agent" - \
            | site_engine run --rm -i -v "${SITE}_agent:/dst" --entrypoint tar "$OLD_IMAGE" -x -p -C /dst --strip-components=1
    fi
}

state_get() { grep "^$1=" "$STATE" 2>/dev/null | tail -1 | cut -d= -f2-; }
state_set() {
    local tmp; tmp="$(mktemp "${WORK}/.state.XXXXXX")"
    { grep -v "^$1=" "$STATE" 2>/dev/null || true; printf '%s=%s\n' "$1" "$2"; } > "$tmp"
    mv "$tmp" "$STATE"
}
vol_mp() { site_engine volume inspect -f '{{ .Mountpoint }}' "$1"; }
disk_free() { df -B1 --output=avail "$1" | tail -1 | tr -d ' '; }

# SQL against the site's server as postgres, authenticated with the password the
# container was started with — read inside the container, never on this host's
# command line. The SQL arrives on stdin. What the site may have set for sessions
# in its own database does not reach this one: names are looked up in pg_catalog.
psql_in() {  # $1 database
    site_engine exec -i "$SITE" bash -c 'PGOPTIONS="-c search_path=pg_catalog -c role=none -c standard_conforming_strings=on -c client_encoding=UTF8" PGPASSWORD="$POSTGRES_PASSWORD" psql -U postgres -XtA -F "$(printf "\t")" -v ON_ERROR_STOP=1 -d "$1"' _ "$1"
}

# The site's database as a backup holds it: plain SQL, compressed.
dump_database() {
    site_engine exec "$SITE" bash -c 'set -o pipefail; PGPASSWORD="$POSTGRES_PASSWORD" pg_dump -U postgres "$1" | gzip -c' _ "$DB"
}

# Every table's exact row count, one "schema.table<TAB>count" line each.
count_rows() {  # $1 database
    printf '%s\n' "SELECT format('SELECT %L, count(*) FROM %I.%I', n.nspname || '.' || c.relname, n.nspname, c.relname)
FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE c.relkind IN ('r', 'p') AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg_toast%'
ORDER BY 1 \\gexec" | psql_in "$1" | sort
}

# This release's tools, in a folder of root's own inside the container, whose own
# copies may be older. Prints the folder.
put_tools() {
    tar -C "${TOOLS_DIR}/.." -czf - sysadmin_tools install_tools \
        | site_engine exec -i "$SITE" bash -c 'umask 077; d="$(mktemp -d /root/rebase.XXXXXX)" && tar -xz --no-same-owner -C "$d" && echo "$d"'
}
drop_tools() { site_engine exec "$SITE" bash -c 'case "$1" in /root/rebase.??????) rm -rf "$1" ;; esac' _ "$1" || true; }

# A plain dump on stdin, read as a restore reads it. Says what it found.
read_dump_in() {  # $1 the tools' folder in the container
    site_engine exec -i "$SITE" php -n -d memory_limit=1G -d display_errors=stderr "$1/sysadmin_tools/_dump_check.php" --in -
}

db_major() { site_engine exec "$SITE" bash -c 'cat /var/lib/postgresql/*/main/PG_VERSION 2>/dev/null' | tr -cd '0-9\n' | sort -n | tail -1; }
image_major() { site_engine run --rm --entrypoint ls "$1" /usr/lib/postgresql 2>/dev/null | sort -n | tail -1; }
target_base() {
    local v
    v="$(sed -n 's/^BASE_IMAGE_VERSION="\([^"]*\)".*/\1/p' "$INSTALL_SH" | head -1)"
    [ -n "$v" ] || die "could not read BASE_IMAGE_VERSION from ${INSTALL_SH}"
    echo "joinery-base:${v}"
}
norm_locale() { echo "$1" | tr 'A-Z' 'a-z' | tr -d '-'; }

# What rollback needs to recreate the old container: a copy of its run spec
# (install.sh rewrites the live one) and its environment as an env file, mode
# 600, since it carries the database password.
# Each step stands alone so a failure stops the run: in an && list bash
# exempts every command but the last from set -e and the ERR trap. A failed
# re-save leaves the copy already kept as it was.
save_run_spec() {
    local tmp
    tmp="$(mktemp "${WORK}/.run_spec.XXXXXX")" || return 1
    if ! cp "$(run_spec_path "$SITE")" "$tmp"; then rm -f "$tmp"; return 1; fi
    if ! run_spec_check_file "$tmp"; then rm -f "$tmp"; return 1; fi
    if ! run_spec_fits_host "$tmp"; then rm -f "$tmp"; return 1; fi
    chmod 600 "$tmp" || { rm -f "$tmp"; return 1; }
    mv -f "$tmp" "${WORK}/run_spec" || return 1
    run_spec_save_env "$SITE" "${WORK}/env"
}

# The container's pg_hba lines admitting a network address other than the
# Docker host (its gateway) and loopback. A Joinery database answers only its
# own machine, and host_housekeeping.sh strips such lines at every container
# start; one here was added by hand since, for something outside this machine,
# and the rebuild would silently drop it.
hba_network() {  # $1 major
    local f="/etc/postgresql/$1/main/pg_hba.conf" gw
    gw="$(site_engine inspect -f '{{range .NetworkSettings.Networks}}{{.Gateway}}{{end}}' "$SITE")"
    site_engine exec "$SITE" cat "$f" \
        | awk -v gw="${gw}/32" '$1 ~ /^host/ && $4 !~ /^(127\.0\.0\.1|::1)(\/|$)/ && $4 != "localhost" && $4 != "samehost" && $4 != gw' \
        | sed -E 's/[[:space:]]+/ /g; s/ $//' | sort -u
}

# The enabled host vhosts that proxy to this site's web port, one path each.
# install.sh renders the host vhost for the name it is given, so the name comes
# from what the host serves, never from the container's DOMAIN_NAME, which can
# be stale or another site's. A host with no Apache, or a site with no vhost,
# has none.
host_vhost_files() {  # $1 web port
    [ -d /etc/apache2/sites-enabled ] || return 0
    grep -lE "^[[:space:]]*ProxyPass[[:space:]]+/[[:space:]]+http://(127\.0\.0\.1|localhost):$1/" \
        /etc/apache2/sites-enabled/*.conf 2>/dev/null || true
}

# The names those vhosts serve, each www. folded into its apex, one per line.
host_domains() {  # vhost files...
    [ "$#" -gt 0 ] || return 0
    grep -hoE '^[[:space:]]*Server(Name|Alias)[[:space:]]+.*' "$@" \
        | awk '{ for (i = 2; i <= NF; i++) print $i }' | sed 's/^www\.//' | sort -u
}

# How many of the site's files do not match its signed release manifest, or
# "missing" when it has none. The agent verifies every script it runs as root
# against this file, so a tree that does not match has its backups refused.
manifest_failures() {
    site_engine exec "$SITE" bash -c 'cd "/var/www/html/$1" 2>/dev/null && [ -f RELEASE_MANIFEST ] || { echo missing; exit 0; }
        sha256sum -c --quiet RELEASE_MANIFEST 2>/dev/null | grep -c FAILED || true' _ "$SITE"
}

# The manifest lives in the container's own layer, not on a volume, so a
# rebuilt container carries whichever release its image was built from. The
# code volume comes across unchanged, and the manifest that described it before
# still does: put it back, and succeed only when every file matches.
put_manifest() {
    local f
    for f in RELEASE_MANIFEST RELEASE_MANIFEST.sig; do
        site_engine cp "${WORK}/${f}" "${SITE}:/var/www/html/${SITE}/${f}" || return 1
    done
    site_engine exec "$SITE" bash -c 'cd "/var/www/html/$1" && chown root:root RELEASE_MANIFEST RELEASE_MANIFEST.sig && chmod 644 RELEASE_MANIFEST RELEASE_MANIFEST.sig' _ "$SITE" || return 1
    [ "$(manifest_failures)" = "0" ]
}

# The host's vhost files for this site, as they are before the rebuild:
# <site>.conf (install.sh rewrites it) and every other enabled file on the
# site's port (swap disables them). rollback puts back exactly this.
save_host_vhosts() {
    local d="${WORK:?}/host_vhosts" b
    rm -rf "${d:?}"; mkdir -p "${d}/other"
    [ -d /etc/apache2/sites-available ] || return 0
    if [ -f "/etc/apache2/sites-available/${SITE}.conf" ]; then
        cp -p "/etc/apache2/sites-available/${SITE}.conf" "${d}/own.conf"
    fi
    if [ -e "/etc/apache2/sites-enabled/${SITE}.conf" ]; then touch "${d}/own.enabled"; fi
    for b in $(state_get other_vhosts); do
        if [ -L "/etc/apache2/sites-enabled/${b}" ]; then
            readlink "/etc/apache2/sites-enabled/${b}" > "${d}/other/${b}.link"
        else
            cp -p "/etc/apache2/sites-enabled/${b}" "${d}/other/${b}"
        fi
    done
}

# A rolled-back container starts from the old image, and the old container was
# more than its image. Upgrades had installed PHP extensions into its own
# layer, and the core installers (the agent, the host converger's cron,
# housekeeping's local-only pg_hba and PHP tuning) ran after it was created; an
# image that predates them does not run them at start. So they are put back
# the way a new container gets them: the extensions the site's code declares
# (the loop Dockerfile.template and upgrade.php run) plus any other PHP package
# the old container had, then every core installer, as the start command of a
# current image runs them. Returns 1 when the agent is not running afterwards.
restore_runtime() {
    local extra="" i
    if [ -s "${WORK}/php_packages.txt" ]; then
        extra="$(paste -sd' ' "${WORK}/php_packages.txt")"
    fi
    say "Reinstalling the PHP extensions the site declares and the old container had"
    site_engine exec -i "$SITE" bash -s -- "$SITE" $extra > "${WORK}/rollback_runtime.log" 2>&1 <<'EOS' || return 1
site="$1"; shift
installed=0
apt_ready=0
need() {  # install the first of the given packages when none is installed
    local p
    for p in "$@"; do dpkg -s "$p" > /dev/null 2>&1 && return 0; done
    if [ "$apt_ready" = 0 ]; then apt-get update -qq || return 1; apt_ready=1; fi
    for p in "$@"; do
        DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "$p" > /dev/null 2>&1 && { echo "installed $p"; installed=1; return 0; }
    done
    echo "WARNING: could not install any of: $*"
}
for spec in $(runuser -u www-data -- php "/var/www/html/${site}/public_html/utils/list_dependencies.php" --apt 2>/dev/null); do
    need "${spec%%|*}" "${spec##*|}"
done
for p in "$@"; do need "$p"; done
if [ "$installed" = 1 ]; then
    for s in /etc/init.d/php*-fpm; do [ -e "$s" ] && service "$(basename "$s")" restart; done
fi
true
EOS
    sed 's/^/  /' "${WORK}/rollback_runtime.log"
    local why
    if why="$(site_code_refusal "$SITE")"; then
        say "The core installers do not run: ${why}"
        return 1
    fi
    say "Running the core installers (the agent, the host converger, housekeeping)"
    site_engine exec "$SITE" bash "/var/www/html/${SITE}/maintenance_scripts/install_tools/_plugin_installers_start.sh" "$SITE" \
        > "${WORK}/rollback_installers.log" 2>&1 || true
    grep -E '^core installers: .*: (ok|FAILED|failed)' "${WORK}/rollback_installers.log" | sed 's/^/  /' || true
    # The agent is started by its cron supervisor, once a minute.
    for i in $(seq 1 45); do
        site_engine exec "$SITE" pgrep -x joinery-agent > /dev/null 2>&1 && return 0
        sleep 2
    done
    return 1
}

restore_host_vhosts() {
    local d="${WORK}/host_vhosts" f b
    [ -d "$d" ] || return 0
    if [ -f "${d}/own.conf" ]; then
        cp -p "${d}/own.conf" "/etc/apache2/sites-available/${SITE}.conf"
    else
        rm -f "/etc/apache2/sites-available/${SITE}.conf"
    fi
    if [ -f "${d}/own.enabled" ] && [ -f "/etc/apache2/sites-available/${SITE}.conf" ]; then
        ln -sfn "../sites-available/${SITE}.conf" "/etc/apache2/sites-enabled/${SITE}.conf"
    else
        rm -f "/etc/apache2/sites-enabled/${SITE}.conf"
    fi
    for f in "${d}/other/"*; do
        [ -e "$f" ] || continue
        b="$(basename "$f")"
        case "$b" in
            *.link) ln -sfn "$(cat "$f")" "/etc/apache2/sites-enabled/${b%.link}" ;;
            *) cp -p "$f" "/etc/apache2/sites-enabled/${b}" ;;
        esac
    done
    apache2ctl -t > /dev/null 2>&1 && apache2ctl graceful
}

# Stop everything in the container that writes to the site's database, and
# leave the container running: stopping its main process ends the container,
# and the restart policy starts it again with every writer back. PHP-FPM (every
# web request), cron (the site's tasks, and the agent's supervisor), the agent,
# and Postfix (inbound mail is delivered into the database) are what write.
# With PHP-FPM down, Apache answers 503. The container's supervisor
# (_site_supervisor.sh) is held first, or it would start PHP-FPM and cron again;
# the docker restart that ends a move, or a rollback, clears the hold.
stop_site_writes() {
    local started
    started="$(site_engine inspect -f '{{.State.StartedAt}}' "$SITE")"
    site_engine exec "$SITE" bash -c '
        mkdir -p /run/joinery && echo "rebase_site_container.sh: the site'"'"'s writes are stopped for a move" > /run/joinery/supervisor.hold
        for s in /etc/init.d/php*-fpm; do [ -e "$s" ] && service "$(basename "$s")" stop; done
        service cron stop; service postfix stop; pkill -x joinery-agent; true' > /dev/null 2>&1 || true
    if [ "$(site_engine inspect -f '{{.State.Running}} {{.State.StartedAt}}' "$SITE")" != "true ${started}" ]; then
        echo "${SITE} stopped or restarted while its writes were being stopped" >&2; return 1
    fi
    if site_engine exec "$SITE" pgrep -f '^php-fpm' > /dev/null 2>&1; then
        echo "PHP-FPM is still running in ${SITE}" >&2; return 1
    fi
}

# The front page's status once the container has finished starting: it runs
# its installers before Apache serves PHP, which takes a minute or two, and
# answers 000, 502 or 503 until then. Prints the last code seen.
wait_for_site() {
    local i code=000
    for i in $(seq 1 36); do
        code="$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H "Host: $(state_get domain)" "http://127.0.0.1:$(state_get port)/" || true)"
        case "$code" in 000|502|503) sleep 5 ;; *) break ;; esac
    done
    echo "$code"
}

wait_for_postgres() {
    local i
    for i in $(seq 1 60); do
        site_engine exec "$SITE" pg_isready -q 2>/dev/null && return 0
        sleep 2
    done
    return 1
}

mkdir -p "$WORK"; chmod 700 /root/rebase "$WORK"

# ─────────────────────────────────────────────────────────────────── prepare
if [ "$STAGE" = "prepare" ]; then
    [ -f "$INSTALL_SH" ] || die "no install.sh at ${INSTALL_SH} — run this from the extracted release that carries the new base image"
    [ "$(site_engine inspect -f '{{.State.Status}}' "$SITE" 2>/dev/null)" = "running" ] || die "container ${SITE} is not running"
    case "$(state_get stage)" in
        swapping|swapped) die "${SITE} is at stage '$(state_get stage)': a move is in flight. Roll it back, or finish it, first" ;;
    esac

    BASE="$(target_base)"
    if ! site_engine image inspect "$BASE" > /dev/null 2>&1; then
        say "Building ${BASE} (one-time per host, 5-10 minutes)"
        bash "$INSTALL_SH" build-base
    fi
    HAVE="$(db_major)"; WANT="$(image_major "$BASE")"
    [ -n "$HAVE" ] || die "could not read the PostgreSQL version of ${SITE}'s database"
    [ -n "$WANT" ] || die "could not read the PostgreSQL version inside ${BASE}"
    [ "$HAVE" != "$WANT" ] || die "${SITE} already runs PostgreSQL ${HAVE}, the version ${BASE} carries — nothing to move"
    [ "$HAVE" -lt "$WANT" ] || die "${SITE} runs PostgreSQL ${HAVE}, newer than the ${WANT} in ${BASE}"

    DB="$(site_engine exec "$SITE" bash -c "sed -n \"s/^\\\$this->settings\['dbname'\] = '\([^']*\)'.*/\1/p\" /var/www/html/${SITE}/config/Globalvars_site.php" | head -1)"
    [ -n "$DB" ] || die "could not read the database name from ${SITE}'s config"
    [[ "$DB" =~ ^[A-Za-z0-9_-]+$ ]] || die "${SITE}'s config names a database this cannot move: letters, digits, _ and - only"
    IFS=$'\t' read -r ENC COLL CTYPE PROVIDER < <(printf '%s\n' "SELECT pg_encoding_to_char(encoding), datcollate, datctype, datlocprovider FROM pg_database WHERE datname = '${DB}'" | psql_in postgres)
    [ -n "${ENC:-}" ] || die "database ${DB} not found in ${SITE}"
    [ "${PROVIDER:-}" = c ] || die "database ${DB} does not take its locale from the system (provider '${PROVIDER:-}'), and this would make it one that does"
    LOCALES="$(site_engine run --rm --entrypoint locale "$BASE" -a 2>/dev/null)"
    # Normalised whole before matching: a loop piped into grep -qx, which stops
    # at its first match, dies of SIGPIPE on its next line, and pipefail calls
    # a locale the image has missing.
    LOCALES_NORM="$(printf '%s\n' "$LOCALES" | while read -r l; do norm_locale "$l"; done)"
    for loc in "$COLL" "$CTYPE"; do
        case "$(norm_locale "$loc")" in c|posix|c.utf8) continue ;; esac
        grep -qx -- "$(norm_locale "$loc")" <<< "$LOCALES_NORM" \
            || die "database ${DB} uses locale ${loc}, which ${BASE} does not have"
    done

    DOMAIN="$(site_engine inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$SITE" | sed -n 's/^DOMAIN_NAME=//p' | head -1)"
    PORT="$(site_engine inspect -f '{{range $p, $conf := .HostConfig.PortBindings}}{{if eq $p "80/tcp"}}{{range $conf}}{{.HostPort}}{{end}}{{end}}{{end}}' "$SITE")"
    [ -n "$PORT" ] || die "could not read ${SITE}'s web port"

    # The name install.sh renders the host vhost for is the one the host serves
    # the site under now; the container's DOMAIN_NAME is only the fallback for
    # a site with no host vhost.
    ENV_DOMAIN="$DOMAIN"
    mapfile -t HOST_VHOSTS < <(host_vhost_files "$PORT")
    mapfile -t HOST_NAMES < <(host_domains ${HOST_VHOSTS[@]+"${HOST_VHOSTS[@]}"})
    [ "${#HOST_NAMES[@]}" -le 1 ] || die "the host serves ${SITE} (port ${PORT}) under several names: ${HOST_NAMES[*]}. install.sh renders a vhost for one; nothing was changed"
    [ "${#HOST_NAMES[@]}" -eq 0 ] || DOMAIN="${HOST_NAMES[0]}"
    OTHER_VHOSTS=""
    for f in ${HOST_VHOSTS[@]+"${HOST_VHOSTS[@]}"}; do
        [ "$(basename "$f")" = "${SITE}.conf" ] || OTHER_VHOSTS="${OTHER_VHOSTS:+${OTHER_VHOSTS} }$(basename "$f")"
    done

    MF_FAILED="$(manifest_failures)"
    [ "$MF_FAILED" = "0" ] || die "${SITE}'s files do not match its signed release manifest (${MF_FAILED}). Its agent refuses backups like this, and the move would carry it across. Apply the site's update first; nothing was changed"

    # install.sh recreates exactly two bindings: the web port (127.0.0.1 behind
    # the host proxy, every interface for a site with no domain) and the
    # database port (web + 1000) on 127.0.0.1. The database port on any other
    # address is named and dropped: no pg_hba line admits another machine, so
    # nothing can use it. Anything else was added by hand for something outside
    # this machine, and the rebuild would silently drop it.
    EXTRA_PORTS=""
    EXTRA_SPEC=""
    DROPPED_DB=""
    while IFS='|' read -r hip hport cport; do
        [ -z "$cport" ] && continue
        case "${cport%%/*}:${hip}:${hport}" in
            "80::${PORT}"|"80:0.0.0.0:${PORT}"|"80:127.0.0.1:${PORT}") ;;
            "5432:127.0.0.1:$((PORT + 1000))") ;;
            "5432:"*":$((PORT + 1000))") DROPPED_DB="${DROPPED_DB:+${DROPPED_DB} }${hip:-0.0.0.0}:${hport}" ;;
            *) EXTRA_PORTS="${EXTRA_PORTS} ${hip:-0.0.0.0}:${hport}->${cport}"
               ehip="$hip"; [[ "$ehip" == *:* ]] && ehip="[${ehip}]"
               eproto="${cport#*/}"
               if [ "$eproto" = "$cport" ] || [ "$eproto" = tcp ]; then eproto=""; else eproto="/${eproto}"; fi
               EXTRA_SPEC="${EXTRA_SPEC}publish=${ehip:+${ehip}:}${hport}:${cport%%/*}${eproto}"$'\n' ;;
        esac
    done < <(site_engine inspect -f '{{range $p, $conf := .HostConfig.PortBindings}}{{range $conf}}{{.HostIp}}|{{.HostPort}}|{{$p}}{{println}}{{end}}{{end}}' "$SITE")
    NETWORK_HBA="$(hba_network "$HAVE")"
    [ -z "$NETWORK_HBA" ] || die "${SITE}'s pg_hba admits from the network: $(printf '%s\n' "$NETWORK_HBA" | paste -sd ';' - | sed 's/;/; /g'). A Joinery database answers only its own machine and the rebuild drops these; find what uses them and remove them first. Nothing was changed."
    EXTRA_ENV="$(site_engine inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$SITE" | cut -d= -f1 \
        | grep -vxE 'PATH|DEBIAN_FRONTEND|SITENAME|DOMAIN_NAME|POSTGRES_PASSWORD|UPGRADE_SERVER|CLONE_FROM|CLONE_KEY|JOINERY_[A-Z_]+|BASE_IMAGE_VERSION|LANG|LC_ALL|TZ' || true)"
    # By id: install.sh rebuilds under the same name, so the name stops meaning
    # this image the moment the swap rebuilds.
    OLD_IMAGE="$(site_engine inspect -f '{{.Image}}' "$SITE")"

    # The rebuild runs from the run spec, so a binding install.sh does not make
    # survives exactly when the spec carries it as the site's own. One the
    # spec does not carry (the container was recreated by hand since the spec
    # was written, or it is a second binding of the web port) would be dropped.
    if ! run_spec_exists "$SITE"; then
        run_spec_adopt "$SITE" || die "could not record ${SITE}'s run spec from its container; nothing was changed"
        say "Recorded ${SITE}'s run spec from its container: $(run_spec_path "$SITE")"
    fi
    FOREIGN="$(run_spec_foreign_lines "$SITE")"
    NOT_CARRIED=""
    while IFS= read -r l; do
        [ -z "$l" ] && continue
        grep -qxF -- "$l" <<< "$FOREIGN" || NOT_CARRIED="${NOT_CARRIED} ${l#publish=}"
    done <<< "$EXTRA_SPEC"
    [ -z "$NOT_CARRIED" ] || die "${SITE} publishes${NOT_CARRIED}, which its run spec does not carry — the rebuild would drop it and whatever depends on it. Nothing was changed."
    save_run_spec || die "could not keep ${SITE}'s run spec and environment in ${WORK}; nothing was changed"

    : > "$STATE"; chmod 600 "$STATE"
    state_set stage prepared
    state_set base "$BASE"; state_set from_major "$HAVE"; state_set to_major "$WANT"
    state_set db "$DB"; state_set encoding "$ENC"; state_set collate "$COLL"; state_set ctype "$CTYPE"
    state_set domain "$DOMAIN"; state_set port "$PORT"; state_set old_image "$OLD_IMAGE"
    state_set other_vhosts "$OTHER_VHOSTS"

    site_engine exec "$SITE" bash -c 'PGPASSWORD="$POSTGRES_PASSWORD" pg_dumpall -U postgres --roles-only' \
        | grep -vE '^(CREATE|ALTER) ROLE postgres[ ;]' > "${WORK}/roles.sql"; chmod 600 "${WORK}/roles.sql"
    site_engine diff "$SITE" 2>/dev/null | grep -E ' /etc/(postgresql|cron\.d)|/var/spool/cron' > "${WORK}/layer_changes.txt" || true
    site_engine exec "$SITE" bash -c "dpkg -l 'php[0-9]*-*' 2>/dev/null | grep '^ii' | tr -s ' ' | cut -d' ' -f2 | sort" > "${WORK}/php_packages.txt" || true
    count_rows "$DB" > "${WORK}/counts.prepare.tsv"

    say "Trial dump of ${DB}..."
    T0=$(date +%s)
    DUMP_BYTES=$(dump_database | wc -c)
    T1=$(date +%s)
    TOOLS_IN="$(put_tools)" || die "could not put this release's tools in ${SITE}; nothing was changed"
    READ_RC=0; READ_SAID="$(dump_database | gunzip -c | LC_ALL=C dd bs=1M 2> "${WORK}/plain.size" | read_dump_in "$TOOLS_IN")" || READ_RC=$?
    drop_tools "$TOOLS_IN"
    [ "$READ_RC" = 0 ] || die "${DB} would not go back in: a restore takes tables and their rows, and it holds something else, or its dump could not be read. Nothing was changed.
${READ_SAID}"
    PLAIN_BYTES="$(sed -n 's/^\([0-9][0-9]*\) bytes.*/\1/p' "${WORK}/plain.size")"
    [ -n "$PLAIN_BYTES" ] || die "the size of ${DB}'s dump could not be read; nothing was changed"
    ENGINE_DISK="$(vol_mp "${SITE}_postgres")"
    PG_BYTES=$(du -sb "$ENGINE_DISK" | cut -f1)
    # /root holds the dump. The engine's disk holds the old database, kept for the
    # rollback in the place it leaves; the dump again, inside the container; and the
    # most a load has there at once: the plain dump with either a second one (as
    # unpacked, and as read) or the new database.
    NEED=$DUMP_BYTES
    NEED_ENGINE=$(( DUMP_BYTES + PLAIN_BYTES + (PLAIN_BYTES > PG_BYTES ? PLAIN_BYTES : PG_BYTES) + PG_BYTES / 10 ))
    FREE=$(disk_free /root); FREE_ENGINE=$(disk_free "$ENGINE_DISK")
    if [ "$(stat -c %d /root)" = "$(stat -c %d "$ENGINE_DISK")" ]; then
        NEED=$(( NEED + NEED_ENGINE )); NEED_ENGINE=0
    fi
    state_set dump_bytes "$DUMP_BYTES"; state_set dump_seconds "$((T1 - T0))"; state_set volume_bytes "$PG_BYTES"

    say "Plan for ${SITE}:"
    echo "  PostgreSQL ${HAVE} -> ${WANT} (${BASE}), database ${DB} (${ENC}, ${COLL})"
    echo "  domain ${DOMAIN:-?}, web port ${PORT}, image $(site_engine inspect -f '{{.Config.Image}}' "$SITE") ($(short_id "$OLD_IMAGE")) kept for rollback"
    if [ -n "$ENV_DOMAIN" ] && [ "$ENV_DOMAIN" != "$DOMAIN" ]; then
        echo "  the host serves ${DOMAIN}; the container's DOMAIN_NAME says ${ENV_DOMAIN}. The rebuild uses ${DOMAIN}"
    fi
    if [ "${#HOST_NAMES[@]}" -eq 0 ]; then
        echo "  no host vhost proxies to port ${PORT}; the domain is the container's DOMAIN_NAME"
    elif [ -f "/etc/letsencrypt/live/${DOMAIN}/fullchain.pem" ]; then
        echo "  certificate: the Let's Encrypt lineage for ${DOMAIN}"
    else
        echo "  certificate: none for ${DOMAIN} (install.sh answers with a placeholder until one is issued)"
    fi
    if [ -n "$OTHER_VHOSTS" ]; then
        echo "  also serving port ${PORT}: ${OTHER_VHOSTS}. swap disables them once install.sh has written ${SITE}.conf; rollback enables them again"
    fi
    echo "  every file matches the signed release manifest"
    if [ -n "$EXTRA_PORTS" ]; then
        echo "  also publishes${EXTRA_PORTS}: the run spec carries it, so the rebuild keeps it"
    fi
    echo "  limits (from the run spec, kept by the rebuild): memory $(run_spec_get "$SITE" memory | sed 's/^$/none/'), cpus $(run_spec_get "$SITE" cpus | sed 's/^$/none/'), processes $(run_spec_get "$SITE" pids_limit | sed 's/^$/none/')"
    echo "  $(wc -l < "${WORK}/counts.prepare.tsv") tables; trial dump $(awk -v b="$DUMP_BYTES" 'BEGIN { printf "%.1f", b / 1000000 }') MB in $((T1 - T0)) s"
    echo "  roles beyond postgres: $(grep -c '^CREATE ROLE' "${WORK}/roles.sql" || true)"
    if [ -n "$DROPPED_DB" ]; then
        echo "  database port published on ${DROPPED_DB}: dropped. The rebuild publishes it on 127.0.0.1 only; no pg_hba line admits another machine"
    else
        echo "  database published on 127.0.0.1"
    fi
    if [ -n "$EXTRA_ENV" ]; then
        echo "  environment install.sh does not set (review; the rebuild drops it):"
        printf '%s\n' "$EXTRA_ENV" | sed 's/^/    /'
    fi
    if [ -s "${WORK}/layer_changes.txt" ]; then
        echo "  changed in the container's own layer (review; the rebuild carries none of it):"
        sed 's/^/    /' "${WORK}/layer_changes.txt"
    fi
    echo "  disk: needs about $((NEED / 1000000)) MB here, $((FREE / 1000000)) MB free"
    [ "$NEED_ENGINE" = 0 ] || echo "  and about $((NEED_ENGINE / 1000000)) MB where the containers are, $((FREE_ENGINE / 1000000)) MB free"
    [ "$FREE" -gt "$NEED" ] && { [ "$NEED_ENGINE" = 0 ] || [ "$FREE_ENGINE" -gt "$NEED_ENGINE" ]; } \
        || die "not enough disk on this host for the dump, its load and the rollback copy"
    say "Prepared. Next: $0 ${SITE} swap"
    exit 0
fi

[ -f "$STATE" ] || die "no prepared state for ${SITE} — run prepare first"
DB="$(state_get db)"; FROM="$(state_get from_major)"; TO="$(state_get to_major)"
OLD_IMAGE="$(state_get old_image)"; BACKUP_VOL="${SITE}_postgres_pg${FROM}"
KEEP_IMAGE="joinery-${SITE}:pre-rebase-pg${FROM}"

# ─────────────────────────────────────────────────────────────────────── swap
if [ "$STAGE" = "swap" ]; then
    [ "$(state_get stage)" = "prepared" ] || die "${SITE} is at stage '$(state_get stage)', not prepared"
    [ -f "$INSTALL_SH" ] || die "no install.sh at ${INSTALL_SH}"
    [ "$(db_major)" = "$FROM" ] || die "${SITE}'s database is no longer PostgreSQL ${FROM}; prepare again"
    [ "$(site_engine inspect -f '{{.Image}}' "$SITE")" = "$OLD_IMAGE" ] || die "${SITE} runs another image than it did at prepare; prepare again"
    KEPT="$(site_engine image inspect -f '{{.Id}}' "$KEEP_IMAGE" 2>/dev/null || true)"
    [ -z "$KEPT" ] || [ "$KEPT" = "$OLD_IMAGE" ] || die "${KEEP_IMAGE} already names another image ($(short_id "$KEPT")); it may be the only copy of an earlier rollback image. Nothing was changed"
    ! site_engine volume inspect "$BACKUP_VOL" > /dev/null 2>&1 || die "${BACKUP_VOL} already exists — a previous swap was not finished or rolled back"
    MF_FAILED="$(manifest_failures)"
    [ "$MF_FAILED" = "0" ] || die "${SITE}'s files do not match its signed release manifest (${MF_FAILED}); apply its update, then prepare again. Nothing was changed"
    # A move prepared before run specs has none yet; the container is still
    # untouched, so it is read now.
    if ! run_spec_exists "$SITE"; then
        run_spec_adopt "$SITE" || die "could not record ${SITE}'s run spec from its container; nothing was changed"
        say "Recorded ${SITE}'s run spec from its container: $(run_spec_path "$SITE")"
    fi
    save_run_spec || die "could not keep ${SITE}'s run spec and environment in ${WORK}; nothing was changed"

    # The agent starts no job from here on. Nothing has stopped yet, so a job in hand
    # is a reason to come back later.
    AGENT_RC=0; site_agent_hold "$SITE" 60 || AGENT_RC=$?
    [ "$AGENT_RC" != 2 ] || die "${SITE}'s agent has a job in hand; nothing was changed. Run swap again when it has ended"
    [ "$AGENT_RC" = 0 ] || die "whether ${SITE}'s agent is at work could not be told; nothing was changed"
    say "Stopping the site's writes (PHP-FPM, cron, the agent, Postfix)"
    stop_site_writes || die "the site's writes could not be stopped; nothing was moved. Restart it with: ${ENGINE} restart ${SITE}"
    count_rows "$DB" > "${WORK}/counts.before.tsv"
    say "Dumping ${DB}"
    ( umask 077; dump_database > "${WORK}/${DB}.sql.gz" ) \
        || die "the dump failed; the site's writes are stopped — restart it with: ${ENGINE} restart ${SITE}"
    TOOLS_IN="$(put_tools)" || die "could not put this release's tools in ${SITE}; nothing was moved. Restart it with: ${ENGINE} restart ${SITE}"
    READ_RC=0; READ_SAID="$(gunzip -c "${WORK}/${DB}.sql.gz" | read_dump_in "$TOOLS_IN")" || READ_RC=$?
    drop_tools "$TOOLS_IN"
    [ "$READ_RC" = 0 ] || die "the dump would not go back in; nothing was moved. Restart it with: ${ENGINE} restart ${SITE}
${READ_SAID}"
    site_engine exec "$SITE" bash -c 'PGPASSWORD="$POSTGRES_PASSWORD" pg_dumpall -U postgres --roles-only' \
        | grep -vE '^(CREATE|ALTER) ROLE postgres[ ;]' > "${WORK}/roles.sql"
    # The manifest the code matches: the site root's, else the copy its config
    # keeps; the site root's as found when the code matches neither.
    MF_DIR="$(run_spec_code_manifest "$SITE")"
    MF_DIR="${MF_DIR:-/var/www/html/${SITE}}"
    for f in RELEASE_MANIFEST RELEASE_MANIFEST.sig; do
        site_engine cp "${SITE}:${MF_DIR}/${f}" "${WORK}/${f}" \
            || die "could not keep ${SITE}'s ${f}; nothing was moved. Restart it with: ${ENGINE} restart ${SITE}"
        [ -f "${WORK}/${f}" ] && [ ! -L "${WORK}/${f}" ] \
            || die "${SITE}'s ${f} is not a plain file; nothing was moved. Restart it with: ${ENGINE} restart ${SITE}"
    done
    save_host_vhosts

    # The agent's identity must outlive the old container. install.sh carries
    # it across its own rebuild, but this removes the container first, so the
    # volume is seeded here the same way.
    if ! site_engine volume inspect "${SITE}_agent" > /dev/null 2>&1 \
        && site_engine cp "${SITE}:/etc/joinery-agent" - > /dev/null 2>&1; then
        site_engine volume create "${SITE}_agent" > /dev/null
        if ! carry_agent_identity; then
            # An empty volume left behind would read as carried on the next run.
            site_engine volume rm "${SITE}_agent" > /dev/null 2>&1 || true
            die "could not carry ${SITE}'s agent identity into ${SITE}_agent; nothing was moved. Restart it with: ${ENGINE} restart ${SITE}"
        fi
        say "Carried the agent's identity into ${SITE}_agent"
    fi

    say "Keeping the old image as ${KEEP_IMAGE} and the old database volume as ${BACKUP_VOL}"
    site_engine tag "$OLD_IMAGE" "$KEEP_IMAGE"
    site_engine stop "$SITE" > /dev/null
    site_engine volume create "$BACKUP_VOL" > /dev/null
    cp -a "$(vol_mp "${SITE}_postgres")/." "$(vol_mp "$BACKUP_VOL")/"
    [ "$(find "$(vol_mp "${SITE}_postgres")" -type f | wc -l)" = "$(find "$(vol_mp "$BACKUP_VOL")" -type f | wc -l)" ] \
        || die "the copy of ${SITE}_postgres is incomplete; nothing removed. Roll back with: $0 ${SITE} rollback"
    state_set stage swapping
    site_engine rm "$SITE" > /dev/null
    site_engine volume rm "${SITE}_postgres" > /dev/null

    say "Rebuilding ${SITE} with install.sh on $(state_get base)"
    ( cd "$(dirname "$INSTALL_SH")" && bash "$INSTALL_SH" -y site --docker \
        ${INSTALL_FLAGS[@]+"${INSTALL_FLAGS[@]}"} "$SITE" "$(state_get domain)" "$(state_get port)" ) \
        || die "install.sh could not rebuild ${SITE}. Roll back with: $0 ${SITE} rollback"

    wait_for_postgres || die "PostgreSQL did not start in the rebuilt container. Roll back with: $0 ${SITE} rollback"
    [ "$(db_major)" = "$TO" ] || die "the rebuilt container runs PostgreSQL $(db_major), not ${TO}. Roll back with: $0 ${SITE} rollback"
    put_manifest || die "the site's files do not match the manifest carried from the old container. Roll back with: $0 ${SITE} rollback"
    say "Carried the signed release manifest across; every file matches it"
    OTHER="$(state_get other_vhosts)"
    if [ -n "$OTHER" ]; then
        for b in $OTHER; do rm -f "/etc/apache2/sites-enabled/${b}"; done
        apache2ctl -t > /dev/null 2>&1 && apache2ctl graceful \
            || die "Apache refuses its configuration without ${OTHER}. Roll back with: $0 ${SITE} rollback"
        say "Disabled ${OTHER}: ${SITE}.conf serves ${SITE} now (the files are kept for rollback)"
    fi
    # The database is about to be replaced under it, so a job that goes on is cut off.
    site_agent_hold_or_say "$SITE" 60
    stop_site_writes || die "the rebuilt site's writes could not be stopped. Roll back with: $0 ${SITE} rollback"

    say "Restoring roles, then ${DB}"
    psql_in postgres < "${WORK}/roles.sql" > /dev/null \
        || die "the roles did not restore. Roll back with: $0 ${SITE} rollback"
    if grep -q 1 < <(printf '%s\n' "SELECT 1 FROM pg_database WHERE datname = '${DB}'" | psql_in postgres); then
        # The rebuilt container's own first start may have made an empty one.
        printf '%s\n' "DROP DATABASE \"${DB}\";" | psql_in postgres > /dev/null
    fi
    printf '%s\n' "CREATE DATABASE \"${DB}\" TEMPLATE template0 LOCALE_PROVIDER libc ENCODING '$(state_get encoding)' LC_COLLATE '$(state_get collate)' LC_CTYPE '$(state_get ctype)';" \
        | psql_in postgres > /dev/null || die "the database could not be made. Roll back with: $0 ${SITE} rollback"
    TOOLS_IN="$(put_tools)" || die "could not put this release's tools in the rebuilt container. Roll back with: $0 ${SITE} rollback"
    site_engine exec -i "$SITE" bash -c 'umask 077; cat > "$1/database.sql.gz"' _ "$TOOLS_IN" < "${WORK}/${DB}.sql.gz" \
        || die "the dump could not be put in the rebuilt container. Roll back with: $0 ${SITE} rollback"
    LOADED="$(site_engine exec "$SITE" bash "${TOOLS_IN}/sysadmin_tools/restore_database.sh" "$DB" "${TOOLS_IN}/database.sql.gz" --non-interactive)" || true
    drop_tools "$TOOLS_IN"
    [ "$LOADED" = RESTORE_OK ] || die "the restore failed (${LOADED:-no answer}). Roll back with: $0 ${SITE} rollback"

    count_rows "$DB" > "${WORK}/counts.after.tsv"
    if ! diff -q "${WORK}/counts.before.tsv" "${WORK}/counts.after.tsv" > /dev/null; then
        # diff says 1 when they differ, which would end the script before the way back is told.
        diff "${WORK}/counts.before.tsv" "${WORK}/counts.after.tsv" | head -20 >&2 || true
        die "row counts differ after the restore (above). Roll back with: $0 ${SITE} rollback"
    fi
    say "Row counts match: $(wc -l < "${WORK}/counts.after.tsv") tables"

    say "Restarting ${SITE} with its data in place"
    site_engine restart "$SITE" > /dev/null
    wait_for_postgres || die "PostgreSQL did not come back after the restart. Roll back with: $0 ${SITE} rollback"
    CODE="$(wait_for_site)"
    say "Front page through the container's port: HTTP ${CODE}"
    case "$CODE" in 000|5*) say "WARNING: the site is not answering. Roll back with: $0 ${SITE} rollback" ;; esac
    MF_FAILED="$(manifest_failures)"
    [ "$MF_FAILED" = "0" ] || say "WARNING: after the restart, ${MF_FAILED} file(s) do not match the signed release manifest; the agent will refuse backups. Roll back with: $0 ${SITE} rollback"
    state_set stage swapped
    say "Swapped. Check the site, its login and admin, its agent on the management node,"
    say "and one backup. Roll back with: $0 ${SITE} rollback   Finish (after a week): $0 ${SITE} finish"
    exit 0
fi

# ─────────────────────────────────────────────────────────────────── rollback
if [ "$STAGE" = "rollback" ]; then
    case "$(state_get stage)" in swapping|swapped) ;; *) die "${SITE} is at stage '$(state_get stage)'; nothing to roll back" ;; esac
    site_engine volume inspect "$BACKUP_VOL" > /dev/null 2>&1 || die "no ${BACKUP_VOL} to roll back to"
    site_engine image inspect "$KEEP_IMAGE" > /dev/null 2>&1 || die "no ${KEEP_IMAGE} to roll back to"
    # What the old container is recreated from, checked before anything is
    # removed. A move begun before run specs kept a run_args list instead.
    if [ -f "${WORK}/run_args" ] && { [ ! -f "${WORK}/run_spec" ] || [ ! -f "${WORK}/env" ]; }; then
        run_spec_from_run_args "${WORK}/run_args" "${WORK}/run_spec" "${WORK}/env" \
            || die "could not read the old container's arguments from ${WORK}/run_args; nothing was changed"
        say "Read the old container's arguments from ${WORK}/run_args"
    fi
    [ -f "${WORK}/env" ] || die "no kept environment for ${SITE} in ${WORK}; nothing was changed"
    run_spec_check_file "${WORK}/run_spec" || die "no usable kept run spec for ${SITE} in ${WORK}; nothing was changed"
    run_spec_fits_host "${WORK}/run_spec" "Lower or remove the cpus= line in that kept copy" || die "this host cannot run ${SITE}'s kept run spec as it is; nothing was changed"
    say "Removing the rebuilt container and its database volume"
    site_agent_hold_or_say "$SITE" 60
    site_engine stop "$SITE" > /dev/null 2>&1 || true
    site_engine rm "$SITE" > /dev/null 2>&1 || true
    site_engine volume rm "${SITE}_postgres" > /dev/null 2>&1 || true
    site_engine volume create "${SITE}_postgres" > /dev/null
    cp -a "$(vol_mp "$BACKUP_VOL")/." "$(vol_mp "${SITE}_postgres")/"
    # The old container comes back from the spec it ran under, kept at prepare:
    # install.sh rewrote the live one for the rebuilt container.
    run_spec_write "$SITE" < <(grep -v '^#' "${WORK}/run_spec") \
        || die "could not put the old container's run spec back; the copy is still in ${BACKUP_VOL}, the spec in ${WORK}/run_spec"
    if site_engine volume inspect "${SITE}_agent" > /dev/null 2>&1; then
        run_spec_add_volume "$SITE" "${SITE}_agent" /etc/joinery-agent || die "could not add ${SITE}_agent to ${SITE}'s run spec"
    fi
    if site_engine volume inspect "${SITE}_state" > /dev/null 2>&1; then
        run_spec_add_volume "$SITE" "${SITE}_state" /var/lib/joinery/sites || die "could not add ${SITE}_state to ${SITE}'s run spec"
    fi
    mapfile -d '' ARGS < <(run_spec_args "$SITE")
    [ "${#ARGS[@]}" -gt 0 ] || die "${SITE}'s run spec gave no arguments; the copy is still in ${BACKUP_VOL}"
    # A recreated volume carries no XFS project, so the database would sit
    # outside the site's disk allowance until its next install; it joins it
    # again here (docker_disk_pool.sh, specs/multi_tenant_docker_hosts.md WP4).
    DISK_ALLOW="$(run_spec_get "$SITE" disk)"
    if [ -n "$DISK_ALLOW" ]; then
        bash "${TOOLS_DIR}/../install_tools/docker_disk_pool.sh" allow "$SITE" "$DISK_ALLOW" > /dev/null \
            || say "WARNING: ${SITE}'s database is outside its disk allowance; run: bash ${TOOLS_DIR}/../install_tools/docker_disk_pool.sh allow ${SITE} ${DISK_ALLOW}"
    fi
    # The new image's start command handed PostgreSQL's log directory to its own
    # postgres user; the old image's has other ids and predates that handoff, so
    # its server could not write its log and would not start. Hand it back, by
    # name, inside a container of the old image: a chown from the host would
    # write the container's ids, which are not its owners on a host that remaps
    # user ids (userns-remap, specs/multi_tenant_docker_hosts.md WP5), and on
    # the site container engine it runs under the site's own id map.
    LOG_VOL="$(run_spec_list "$SITE" volume | sed -n 's#^\([^:]*\):/var/log/postgresql$#\1#p' | head -1)"
    if [ -n "$LOG_VOL" ]; then
        helper_idmap
        site_engine run --rm ${IDMAP[@]+"${IDMAP[@]}"} -v "${LOG_VOL}:/pglog" --entrypoint bash "$KEEP_IMAGE" -c \
            'chown root:postgres /pglog && chmod 1775 /pglog && find /pglog -maxdepth 1 -type f -name "*.log" -exec chown postgres:adm {} +'
    fi
    say "Recreating ${SITE} on ${KEEP_IMAGE} with its old arguments"
    site_engine run -d "${ARGS[@]}" --env-file "${WORK}/env" "$KEEP_IMAGE" > /dev/null
    wait_for_postgres || die "PostgreSQL did not start on the old image; the copy is still in ${BACKUP_VOL}"
    [ "$(db_major)" = "$FROM" ] || die "the rolled-back container does not see PostgreSQL ${FROM}; the copy is still in ${BACKUP_VOL}"
    # The old image's own layer carries the manifest it was built with, not the
    # one that matched the code volume when the swap began.
    if [ -f "${WORK}/RELEASE_MANIFEST" ]; then
        put_manifest || say "WARNING: the site's files do not match the manifest kept from before the swap; its agent refuses backups until the site's update is applied again"
    fi
    restore_host_vhosts || say "WARNING: Apache refused the restored vhosts; the copies are in ${WORK}/host_vhosts"
    # The data is back in ${SITE}_postgres and running; the copy has done its job,
    # and leaving it would block the next swap.
    site_engine volume rm "$BACKUP_VOL" > /dev/null
    state_set stage rolled_back
    # The old start command runs to its end (Apache) before anything is added.
    say "Front page through the container's port: HTTP $(wait_for_site)"
    restore_runtime || say "WARNING: ${SITE}'s agent is not running after the core installers; see ${WORK}/rollback_installers.log"
    MF_FAILED="$(manifest_failures)"
    [ "$MF_FAILED" = "0" ] || say "WARNING: ${MF_FAILED} file(s) do not match the signed release manifest; the agent will refuse backups"
    say "Front page after the installers: HTTP $(wait_for_site)"
    say "Rolled back: ${SITE} runs PostgreSQL ${FROM} on ${KEEP_IMAGE} again. Prepare again before another swap."
    exit 0
fi

# ───────────────────────────────────────────────────────────────────── finish
if [ "$STAGE" = "finish" ]; then
    [ "$(state_get stage)" = "swapped" ] || die "${SITE} is at stage '$(state_get stage)', not swapped"
    site_engine volume rm "$BACKUP_VOL" > /dev/null
    site_engine rmi "$KEEP_IMAGE" > /dev/null 2>&1 || true
    rm -f "${WORK:?}/${DB:?}.sql.gz" "${WORK:?}/${DB:?}.dump" "${WORK}/run_spec" "${WORK}/env" "${WORK}/run_args" "${WORK}/roles.sql" "${WORK}/RELEASE_MANIFEST" "${WORK}/RELEASE_MANIFEST.sig"
    rm -rf "${WORK:?}/host_vhosts"
    state_set stage finished
    say "Finished: ${BACKUP_VOL}, ${KEEP_IMAGE} and the dump are gone. ${SITE} runs PostgreSQL ${TO}."
fi
