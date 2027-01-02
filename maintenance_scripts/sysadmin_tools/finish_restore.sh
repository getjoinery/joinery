#!/usr/bin/env bash

# finish_restore.sh - bring a site up on a database a restore has loaded
# Version: 1.0.0
#
# The last steps of restore_chain.sh and restore_project.sh where the server keeps
# its own code (restore_bring_up, _restore_guard.sh): Joinery's copy makes way for
# a local fork in the backup, the database is brought up to the code, packages the
# data names and this server has none of are fetched, and what waits for the owner
# is said. A restore that could not finish them prints the command to run.
#
# Usage: bash finish_restore.sh SITE [plugin:NAME | theme:NAME ...]
#   The names are the packages whose copy on this server makes way.

set -uo pipefail

SITE="${1:-}"
if [[ ! "$SITE" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]]; then
    echo "Usage: bash finish_restore.sh SITE [plugin:NAME | theme:NAME ...]" >&2
    exit 1
fi
shift
SITE_DIR="/var/www/html/${SITE}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [[ ! -f "${SITE_DIR}/public_html/utils/restored_packages.php" ]]; then
    echo "finish_restore: there is no current site at ${SITE_DIR}" >&2
    exit 1
fi

SUDO=""
if [[ "$(id -u)" -ne 0 ]] && command -v sudo > /dev/null 2>&1 \
   && grep -Eq 'NOPASSWD:([[:space:]]*[A-Z]+:)*[[:space:]]*ALL([[:space:]]|$)' < <(sudo -n -l 2>/dev/null); then
    SUDO="sudo"
fi

# shellcheck source=host_runner_lock.sh
source "${HERE}/host_runner_lock.sh"
hold_host_runner_lock "$SITE" "$SITE_DIR" "Nothing was changed." || exit 1
# shellcheck source=../install_tools/_restore_guard.sh
. "${HERE}/../install_tools/_restore_guard.sh"

for one in "$@"; do
    if [[ ! "$one" =~ ^(plugin|theme):[A-Za-z][A-Za-z0-9_-]*$ ]]; then
        echo "finish_restore: '${one}' names no package; write plugin:NAME or theme:NAME" >&2
        exit 1
    fi
    RESTORE_STEP_OUT+=("$one")
done

restore_bring_up "$SITE" "$SITE_DIR" || exit 1
echo "RESTORE_FINISHED"
