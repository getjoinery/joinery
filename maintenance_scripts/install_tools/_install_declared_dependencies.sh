#!/usr/bin/env bash
# _install_declared_dependencies.sh - install every package the deployed
# source declares: PHP extensions (root composer.json ext-* plus plugin
# requires.extensions) and system packages beyond them (composer.json
# extra.joinery-system-packages plus plugin requires.packages), resolved by
# utils/list_dependencies.php.
#
# VERSION: 1.6 - the resolver is started with descriptor 9 closed: a caller's runner lock is never handed to a
#   site script (specs/root_loads_no_plugin_class.md WP9)
# VERSION: 1.5 - runs _remove_refused_packages.sh first: what the deployed code refuses comes off at the
#                same root moments what it declares goes on (specs/imagemagick_package_removal.md WP2)
# VERSION: 1.4 - a declared package a package run is upgrading (dpkg reads it "unpacked" for a moment),
#                or one held, is present: reading it as missing ran apt-get update mid-upgrade
#                (fleet_security_patching WP3, the lost .deb); the downloads are cleared after installing
# VERSION: 1.3 - apt waits up to five minutes for the package lock instead of failing at once
#                (APT_LOCK_WAIT): an upgrade's install lost to the converger's own apt-get, or
#                to unattended-upgrades, and the package stayed missing. A failed warning names
#                apt's last line.
# VERSION: 1.2 - system packages ride the same list (the resolver emits them
#                as "name|name"); wording follows.
# VERSION: 1.1 - presence is "install ok installed", not "dpkg knows the name":
#                a removed-but-not-purged package read as present and never
#                got reinstalled.
#
# Called by install.sh (bare metal, at install time) and by the Dockerfile CMD
# (every container start).
#
# Why every container start: in Docker these extensions are apt packages living
# in the container's writable layer, because that is where utils/upgrade.php
# installs them when a release declares a new one. `docker rm` destroys that
# layer, so a rebuilt container comes back without the extensions its own code
# declares. Composer validation then fails, update_database is skipped, and the
# only symptom is a site quietly running an unmigrated schema. Re-asserting the
# declared set at start puts them back before anything depends on them.
#
# Cost when nothing is missing: one php invocation and one dpkg query per
# package. apt is only touched when something actually has to be installed.
#
# Never fatal — a missing extension is reported and left. The plugin activation
# gate is the runtime backstop, and a site that cannot reach apt must still
# start.
#
# Usage: _install_declared_dependencies.sh /var/www/html/SITENAME/public_html

set -u

PUBLIC_HTML="${1:-}"
RESOLVER="${PUBLIC_HTML}/utils/list_dependencies.php"

say() { echo "declared-deps: $*"; }

if [ -z "$PUBLIC_HTML" ] || [ ! -d "$PUBLIC_HTML" ]; then
    say "no public_html given - skipping"
    exit 0
fi

if [ "$(id -u)" != "0" ]; then
    say "not running as root - skipping"
    exit 0
fi

if [ ! -f "$RESOLVER" ]; then
    say "resolver not found at ${RESOLVER} - skipping"
    exit 0
fi

command -v php >/dev/null 2>&1 || { say "php-cli not available - skipping"; exit 0; }
command -v apt-get >/dev/null 2>&1 || { say "apt-get not available - skipping"; exit 0; }

# First take off what the deployed code refuses (ImageMagick): an extension an
# earlier install left, or one put back by hand. Its own script, never fatal.
bash "$(dirname "${BASH_SOURCE[0]}")/_remove_refused_packages.sh" "$PUBLIC_HTML" || true

# The resolver emits one "primary|fallback" apt package pair per line.
# 9>&-: a caller's runner lock, open on 9, is never handed to the resolver, a
# site script.
SPECS="$(php "$RESOLVER" --apt 2>/dev/null 9>&- || true)"
if [ -z "$SPECS" ]; then
    say "nothing declared"
    exit 0
fi

# Is the package present, as opposed to merely known to dpkg?
#
# `dpkg -s` exits 0 for a package that apt removed but did not purge — it stays
# in the database as "deinstall ok config-files" with its files gone. Treating
# that as present is how a node gets stuck: the extension is never reinstalled,
# composer validation then fails on the missing ext-*, and the deployment rolls
# back on every attempt while the one step that could fix it declines to act.
#
# A package dpkg wants installed (or held) is present unless it is absent: one a
# package run is upgrading reads "unpacked" or "half-configured" for a moment,
# and reading that as missing ran apt-get update in the middle of the upgrade
# (fleet_security_patching WP3, the lost .deb).
pkg_installed() {
    [ -n "${1:-}" ] || return 1
    dpkg-query -W -f='${Status}' "$1" 2>/dev/null \
        | grep -Eq '^(install|hold) [a-z]+ (installed|unpacked|half-configured|half-installed|triggers-awaited|triggers-pending)$'
}

# Work out what is missing before touching apt, so the common case (everything
# already present) costs no network and no apt-get update.
MISSING=""
for spec in $SPECS; do
    primary="${spec%%|*}"
    fallback="${spec##*|}"
    if pkg_installed "$primary" || pkg_installed "$fallback"; then
        continue
    fi
    MISSING="${MISSING} ${spec}"
done

if [ -z "$MISSING" ]; then
    say "all declared packages present"
    exit 0
fi

# Every apt call waits for the package lock: the host converger, an upgrade and
# unattended-upgrades all take it, and apt's default is to fail at once. apt
# honours the wait for install, not for update's list lock, so a failed update
# is only noted: whoever holds that lock is refreshing the lists.
APT_LOCK_WAIT=(-o DPkg::Lock::Timeout=300)

say "missing:${MISSING}"
apt-get "${APT_LOCK_WAIT[@]}" update -qq 2>/dev/null || say "WARNING - apt-get update failed; trying the installs anyway"

for spec in $MISSING; do
    primary="${spec%%|*}"
    fallback="${spec##*|}"
    if out="$(apt-get "${APT_LOCK_WAIT[@]}" install -y "$primary" 2>&1)"; then
        say "installed ${primary}"
    elif out="$(apt-get "${APT_LOCK_WAIT[@]}" install -y "$fallback" 2>&1)"; then
        say "installed ${fallback}"
    else
        say "WARNING - could not install ${primary} (or ${fallback}): $(printf '%s\n' "$out" | grep -v '^\s*$' | tail -1); the host converger tries again every minute"
    fi
done
# The downloads are spent; nothing else clears them in a site container, whose
# image runs no daily apt job (Dockerfile.template).
apt-get -q clean >/dev/null 2>&1 || true

exit 0
