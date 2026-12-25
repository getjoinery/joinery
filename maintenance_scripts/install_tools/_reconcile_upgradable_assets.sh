#!/bin/bash
# _reconcile_upgradable_assets.sh
#
# NARROW PURPOSE: bridge a specific drift case we've actually hit.
#
# When a site is cloned or restored, _site_init.sh streams the source's
# DATABASE (which contains plg_plugins / thm_themes rows naming the source's
# extensions) but does NOT stream the source's theme/ or plugins/ DIRECTORIES.
# The build context only contains whatever was on the admin machine at
# `install.sh site` time. If the source had upgradable items the admin
# machine didn't have, the cloned DB references plugins/themes whose files
# don't exist — PluginManager / ThemeManager can't download at activation
# time, so those rows point at nothing until this script fetches them.
#
# This script runs at container startup (CMD), after update_database but
# before Apache starts, and downloads ONLY items registered in the local DB
# that are marked receives_upgrades=true (plg_receives_upgrades /
# thm_receives_upgrades). Preserved-on-deploy items aren't on the upgrade
# server and must be brought over by whoever did the clone.
#
# A row that says uninstalled is not fetched: an admin took that plugin or
# theme off, and its files are gone or root's to remove. Every other status
# (active, inactive, installed, error, stale, or none) means it belongs here.
#
# On a FRESH install (no clone), the fresh SQL dump has no extension rows
# beyond the joinery-system theme row, so this script does nothing — by
# design. Keep that behavior: fresh installs get their system theme baked in
# at build time and nothing else until the admin activates something.
#
# Always exits 0 — a failed sync is non-fatal; Apache starts regardless.
#
# Every package is fetched and verified by utils/install_extension.php
# (--files-only): only one signed by a release key this machine trusts is put
# in the tree.
#
# Requires env var: SITENAME (set in Dockerfile.template).
#
# The site's tables are read as the site's own database user (_site_db.sh).
# root's own sign-in as postgres is put in place first all the same
# (_pg_admin.sh): a container recreated from an image older than its peer line
# starts with that image's line, and this runs before housekeeping does.

PUBLIC_HTML="/var/www/html/${SITENAME}/public_html"
SITE_CONFIG="${PUBLIC_HTML%/public_html}/config/Globalvars_site.php"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=_pg_admin.sh
. "$HERE/_pg_admin.sh"
# shellcheck source=_site_db.sh
. "$HERE/_site_db.sh"
pg_peer_converge "" 1 || true

# Read upgrade_source from the site database
# (printed below and nothing else: only an address's characters are kept)
UPGRADE_SOURCE=$(site_psql "$SITE_CONFIG" -t -A \
    -c "SELECT stg_value FROM stg_settings WHERE stg_name = 'upgrade_source'" 2>/dev/null \
    | tr -cd 'A-Za-z0-9.:/_~%[]-' | cut -c1-300)

if [ -z "$UPGRADE_SOURCE" ]; then
    echo "[sync] upgrade_source not set in database — skipping upgradable asset sync"
    exit 0
fi

echo "[sync] Syncing upgradable assets from ${UPGRADE_SOURCE}..."

FETCHED=0

# Download upgradable items registered in the local DB that are missing from disk.
# Args: TYPE_LABEL (plugin|theme)  TARGET_DIR  SQL_QUERY
sync_items() {
    local type_label="$1"
    local target_dir="$2"
    local sql_query="$3"

    local names
    names=$(site_psql "$SITE_CONFIG" -t -A \
        -c "$sql_query" 2>/dev/null)

    if [ -z "$names" ]; then
        echo "[sync] No upgradable ${type_label}s registered in site database — nothing to fetch"
        return
    fi

    while IFS= read -r name; do
        [ -z "$name" ] && continue
        # The database's words, used in a path and an argument below.
        [[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$ ]] || continue

        if [ -d "${target_dir}/${name}" ]; then
            continue  # already present
        fi

        # Nothing goes into the tree unverified: the name and the upgrade
        # source both come from the site's database, which the web user
        # writes. install_extension.php fetches the package, checks it against
        # this machine's release keys and refuses anything else; --files-only
        # leaves its database half to update_database, which is not root's.
        echo "[sync] Fetching missing ${type_label}: ${name}"
        if php "${PUBLIC_HTML}/utils/install_extension.php" "${type_label}" "${name}" --files-only 2>&1 \
                | sed 's/^/[sync]   /' \
            && [ -d "${target_dir}/${name}" ]; then
            echo "[sync] Installed ${name}"
            FETCHED=1
        else
            echo "[sync] Did not install ${name}"
        fi
    done <<< "$names"
}

sync_items "plugin" "${PUBLIC_HTML}/plugins" \
    "SELECT plg_name FROM plg_plugins WHERE plg_receives_upgrades = true AND plg_status IS DISTINCT FROM 'uninstalled'"

sync_items "theme"  "${PUBLIC_HTML}/theme" \
    "SELECT thm_name FROM thm_themes WHERE thm_receives_upgrades = true AND thm_status IS DISTINCT FROM 'uninstalled'"

# update_database ran just before this with those files missing: it switched
# off a plugin that was on, and the page blocks of a theme. Run again, it
# switches them back on (PluginManager::sync(), ThemeManager::sync()). As the
# web user, for it loads the plugins' code.
if [ "$FETCHED" = 1 ]; then
    echo "[sync] Running update_database again, for the files that are back"
    (cd "$PUBLIC_HTML" && \
        runuser -u www-data -- env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HOME=/var/www LANG=C.UTF-8 php "$PUBLIC_HTML/utils/update_database.php" >/dev/null 2>&1) \
        || echo "[sync] WARNING: update_database did not finish; what it switched off comes back on at its next run"
fi

echo "[sync] Upgradable asset sync complete"
exit 0
