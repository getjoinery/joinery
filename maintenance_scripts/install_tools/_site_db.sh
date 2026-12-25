#!/usr/bin/env bash
# _site_db.sh - root asks a site's database as the site, never as postgres (sourced).
#
# VERSION: 1.0
#
# A site's own database user owns its database, and may put anything it likes
# where a table was: a view of that name with a function behind it, a function
# in public named like one of PostgreSQL's. Whoever then reads the table runs
# that function with the rights they signed in with. So a script of root's that
# reads or writes a site's tables signs in as the site's user, the one in the
# site's config, and the most such a function can do is what the site can do
# already. postgres is for what only it may do (roles, owners, a new database),
# with the session settings of PG_ADMIN_PINS (_pg_admin.sh).
#
#   site_psql CONFIG [PSQL ARGUMENTS...]
#       psql in the database the site config CONFIG names, as the user it names,
#       over localhost, as the site itself signs in. No psqlrc is read. The
#       password travels in psql's environment, never in an argument. Exits 3
#       with nothing asked when the config names no database or cannot be read,
#       else as psql does. A statement ends after SITE_PSQL_SECONDS (60; 0 is no
#       limit), so a slow answer cannot hold a root script.
#
# What comes back is the web user's to write: check it as any value from outside.
# A site still on the postgres user is read as postgres.

SITE_DB_READER="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/_config_value.php"

site_psql() {
    local config="$1" name user pass
    shift
    [[ -r "$config" && -f "$SITE_DB_READER" ]] && command -v php >/dev/null && command -v psql >/dev/null || return 3
    name="$(php "$SITE_DB_READER" "$config" dbname 2>/dev/null </dev/null)"
    user="$(php "$SITE_DB_READER" "$config" dbusername 2>/dev/null </dev/null)"
    pass="$(php "$SITE_DB_READER" "$config" dbpassword 2>/dev/null </dev/null)"
    # A plain name only: psql reads a -d with an = or a :// in it as a whole connection.
    [[ "$name" =~ ^[A-Za-z0-9_][A-Za-z0-9_-]*$ && "$user" =~ ^[A-Za-z0-9_][A-Za-z0-9_-]*$ ]] || return 3
    PGPASSWORD="$pass" PGCONNECT_TIMEOUT=10 PGOPTIONS="-c statement_timeout=${SITE_PSQL_SECONDS:-60}s" \
        psql -X -w -h localhost -U "$user" -d "$name" "$@"
}
