#!/usr/bin/env bash
#VERSION 4.21 - no change of mode or owner follows a link: each entry is opened from its root folder by folder
#              (_own_entry.pl) and what was opened is changed, so a link the web user swaps in while the
#              walk runs, or one a restored archive carries, never takes root's change outside the site
#              (security_inventory S50). config/release_manifest is root's (S57): root copies out of it.
#VERSION 4.20 - config/code_check and config/disk_allowance stay root's: the config/ data sweep handed them to the
#              web user, who could then write that changed code was fine (security_inventory S106)
#VERSION 4.19 - colours only on a terminal: captured output carries no escape codes
#VERSION 4.18 - config/backup-ledger is made when missing: every backup runs as the web user, which cannot
#               create it in config/ (shell_command_audit D3, reviewer2 B12)
#VERSION 4.17 - cache/plugin_installers, logs/plugin_installers and logs/root_requests are no longer pinned: root
#               keeps them in /var/lib/joinery/sites/SITENAME, outside the data set (shell_command_audit D1)
#VERSION 4.16 - config/db_admin.php (the postgres pair, site_db_role.sh) is pinned 600 root:root and left out of
#               the config/*.php sweep, so no run hands the web server user the superuser password (WP4)
#VERSION 4.15 - A setgid data directory (2770) is no longer picked on every run: chmod 770 keeps the bit, so the exact test churned its ctime each minute (reviewer2 B2)
#VERSION 4.14 - The data set and config/'s data are fixed in one walk, mode then owner per entry: an entry made between two walks was handed to www-data at its birth mode, locking its maker out for a minute
#VERSION 4.13 - backup_site_key.retired* is no longer pinned: nothing writes or reads one
#VERSION 4.12 - config/backup_site_key.retired* (an old X25519 site key moved aside, specs/post_quantum_sealing.md R7) is pinned 640 like the live key
#VERSION 4.11 - cache/plugin_installers, logs/plugin_installers and logs/root_requests are pinned out of the data-set sweep: root writes them and the pool only reads them (plugin_installer_from_the_browser, reviewer2 B2)
#VERSION 4.10 - config/release_trust (the trusted set and its authority, specs/release_key_rotation.md R1)
#               is pinned root:root 0644 and pruned from the config/ sweep like the key files it records
#VERSION 4.9 - On a host that refuses unsigned code (host_restrictions.sh) the tree owner is root,
#              whatever config/tree_owner records or the mode asks (specs/host_restrictions.md D6).
#VERSION 4.8 - A site whose folders are on the data root waits for it: while it is not mounted
#              (an encrypted one locked) this exits 0 saying so, and changes nothing
#              (specs/hosted_data_promise_disk_encryption.md D9).
#VERSION 4.7 - config/release_statement_keys, transparency_log_keys, release_log_required and
#              release_log_optional are pinned root:root 0644 and pruned from the config/ sweep
#              (release_transparency D5, D6)
#VERSION 4.6 - config/release_statement_key (the P-256 key that signs every
#              release statement written to the public log) is pinned 600
#              root:root beside agent_signing_key and pruned from the config/
#              data sweep, which would otherwise hand it to the web user 0770
#              within a minute of it being minted (spec release_transparency).
#VERSION 4.5 - Every sweep sets the mode before the owner. Owner first left each entry, between the
#              two walks, owned by its new owner at its old mode: a 0700 directory or 0600 file
#              handed to www-data before the chmod reached it could be read by nobody in the
#              group, so a developer's process in cache/ lost its own files for seconds, and a
#              config/*.php or a tree file re-owned before its 0640/0644 was unreadable to the pool.
#              Mode first, no entry is ever at a mode its new owner's group cannot use.
#VERSION 4.4 - The tree sweeps go through sweep_find: an entry removed while the
#              walk is in progress (a test fixture's plugin directory) is not a
#              failure. findutils 4.9's -ignore_readdir_race covers a file
#              that vanishes before its stat, not a directory that vanishes
#              before it is opened, and under set -e that ended the run with a
#              false "the tree may still be writable" alarm.
#VERSION 4.3 - config/release_verify_keys is pinned root:root 0644 and pruned
#              from the config/ data sweep, which would otherwise hand it to
#              the web user 0770 - a key file the pool can write is one the
#              pool can add a key to (specs/package_signing.md WP1).
#VERSION 4.2 - The record is authoritative once written. --dev and --production
#              decide only what is recorded the first time. upgrade.php passes
#              --production on every site it upgrades, developer checkout
#              included, so a mode read as an instruction would hand the
#              developer's tree to root at the next upgrade. A box is told once
#              whose it is, and it stays told.
#VERSION 4.1 - Records the tree owner in {site}/config/tree_owner, because the
#              root actor has to know the answer at a moment when it cannot be
#              read off the tree. The host converger asserts ownership before it
#              executes anything, and the state it fires in - public_html owned
#              by www-data - is exactly the state where "look at who owns
#              public_html" returns the wrong answer. Hardcoding root there took
#              a developer checkout to root the first time it ran. The record is
#              written here and only here: this script is already told which
#              mode the install is in, so it needs no cleverness, and nothing on
#              the web side can create or change the file. Root and the tree
#              owner are the only accounts that can (config/ is 0750 and this
#              file is root-owned 0644).
#VERSION 4.0 - Two sets, one rule each (specs/read_only_tree.md, S10).
#
#              EXECUTABLE SET - the site directory itself, public_html,
#              maintenance_scripts, vendor, RELEASE_MANIFEST(.sig) and
#              config/*.php: everything the PHP pool executes or includes. It is
#              owned by the TREE OWNER (root on a node, the developer account on
#              the developer box) at 755/644, and the pool has read and nothing
#              else. A bug that makes the web server write one file can no
#              longer put PHP where the web server will run it.
#
#              DATA SET - uploads, static_files, cache, logs, storage, backups
#              and the non-PHP contents of config/: www-data:www-data 0770 in
#              BOTH modes. Nothing here is ever executed, so the pool keeps
#              write access to exactly the files that are data. The dev-mode 777
#              sweep is gone with it, which also closes uploads/ to every other
#              local account on the box.
#
#              config/ itself belongs to the tree owner (group www-data, 0750):
#              the pool reads and traverses it, and only the tree owner can
#              create or remove a file in it. Directory write would be enough to
#              unlink Globalvars_site.php and put a new one in its place, and
#              that file is `require`d PHP.
#
#              Anything else under the site root - a developer checkout's .git,
#              android/, ios/, sync/ - is in neither set and is left alone.
#VERSION 3.3 - config/agent_signing_key is pinned 600 root:root. Publishing is a job of the
#              management node's own agent, which runs as root, so root is the key's only
#              reader; an operator login on the box can no longer copy the fleet trust root
#              (specs/agent_local_queue_retirement.md, G1). The CLI publish is sudo.
#VERSION 3.2 - config/provisioning_key is no longer pinned or pruned: the platform holds no SSH
#              key, so nothing in config/ is one (specs/agent_management_first_principles.md
#              item 5). An operator's troubleshooting key lives in that operator's ~/.ssh.
#VERSION 3.1 - config/backup-ledger is pruned from the sweep and pinned to 700/600. The sweep
#              made it 770 (prod) or 777 (dev), so anyone with a shell could rewrite the one
#              file a restore consults to decide whether bytes are this machine's own
#VERSION 3.0 - The recursive chown -R / chmod -R sweep became a find that changes only files
#              whose owner or mode is actually wrong, and skips symlinks. An unconditional -R
#              bumped every file's ctime on every deploy, and GNU tar incremental re-dumps on
#              ctime, so the first backup after any upgrade re-captured the whole tree unchanged.
#              The individually pinned secret files are pruned from the sweep (it no longer
#              corrects them to 770 then re-tightens them); the pins below are unchanged. The
#              redundant uploads/ and storage/ 770 passes are dropped — the main sweep sets 770.
#VERSION 2.9 - node_exec.php is retired (A1), so the second reader of the provisioning
#              key is gone. The 640 pin is UNCHANGED here on purpose — tightening a
#              live fleet key is a deliberate act, not a side effect of deleting a
#              script — but the reason for the group bit is now one caller short.
#              See the pin's comment.
#VERSION 2.8 - Pin config/agent_signing_key (the fleet trust root — whoever reads it can
#              sign agent releases every node installs as root) to 600 user1:user1, and
#              config/provisioning_key (the fleet SSH key) to 640 www-data:user1.
#              The sweep left both open; the signing key was found 640 group-www-data.
#VERSION 2.7 - Guarantee cache/static_pages exists before the sweep, so page
#              caching is on after every permissions run. It sits under a
#              Docker named volume, is created at run time, and a root-run PHP
#              process getting there first left it unwritable by www-data —
#              StaticPageCache then logged "caching disabled" on every request.
#VERSION 2.6 - Pin config/backup_site_key to 640 www-data:www-data so the deploy account
#              can run a backup from a shell; 600 locked out every caller but the web user
#VERSION 2.5 - Pin config/backup_site_key alongside the relay SSH key (the dev-mode 777
#              sweep would otherwise expose the key that opens this site's backups)
#VERSION 2.4 - Re-pin config/admin_credentials.txt to 600 root:root after the sweep, alongside the SSH key
#VERSION 2.3 - Re-pin SSH private keys to 600 after the blanket sweep (ssh refuses group-accessible keys; the relay mail pull broke on every deploy)
#
# Fix permissions for a Joinery site
#
# Usage:
#   ./fix_permissions.sh site_name [--production|--dev]
#
# Modes:
#   --production  (default) The tree owner is root. Use for ALL sites on
#                 production/staging servers (including _test sites).
#   --dev         The tree owner is the developer account that already owns
#                 public_html (falling back to the invoking sudo user). Use ONLY
#                 on the single development server (e.g., joinerytest).
#
# The two modes differ in exactly one thing: who owns the executable set. The
# modes and the data set are identical in both.
#
# Examples:
#   sudo ./fix_permissions.sh mysite              # Production mode (root owns the tree)
#   sudo ./fix_permissions.sh mysite --production # Same as above
#   sudo ./fix_permissions.sh mysite --dev        # Dev mode (the developer owns the tree)

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color
[ -t 1 ] && [ -t 2 ] || { RED=''; GREEN=''; YELLOW=''; BLUE=''; CYAN=''; NC=''; }  # colours only on a terminal

# Check for root
if [ "$EUID" -ne 0 ]; then
    echo -e "${RED}ERROR: You must run as sudo or root.${NC}"
    exit 1
fi

# Check for site name argument
if [ -z "$1" ]; then
    echo "Usage: sudo ./fix_permissions.sh site_name [--production|--dev]"
    echo ""
    echo "Modes:"
    echo "  --production  (default) root owns the executable set (prod & staging)"
    echo "  --dev         the developer account owns it (dev server only)"
    exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SITE_NAME="$1"
MODE="production"  # Default mode

# Parse optional mode argument
if [ "$2" == "--dev" ]; then
    MODE="dev"
elif [ "$2" == "--production" ]; then
    MODE="production"
elif [ -n "$2" ]; then
    echo -e "${RED}ERROR: Unknown option '$2'. Use --production or --dev.${NC}"
    exit 1
fi

# Verify site exists
SITE_ROOT="/var/www/html/$SITE_NAME"
if [ ! -d "$SITE_ROOT" ]; then
    echo -e "${RED}ERROR: Site directory $SITE_ROOT does not exist.${NC}"
    exit 1
fi

# A site whose folders are on the data root waits for it. While it is not
# mounted (an encrypted one locked, or one still starting) those folders,
# config/ among them on an encrypted machine, are locked empty mountpoints,
# nothing serves, and a chmod on them would fail
# (specs/hosted_data_promise_disk_encryption.md D9).
if grep -q " ${SITE_ROOT}/" /etc/joinery/data_binds 2>/dev/null \
   && [ -f "$SCRIPT_DIR/joinery_data_root.sh" ] && ! bash "$SCRIPT_DIR/joinery_data_root.sh" check >/dev/null 2>&1; then
    echo "fix_permissions: ${SITE_NAME}'s folders are on the data root, which is not mounted yet; nothing to fix until it is"
    exit 0
fi

echo -e "${GREEN}Fixing permissions for $SITE_NAME (mode: $MODE)${NC}"

# --- Who owns the executable set ---------------------------------------------
# The record wins wherever there is one. {site}/config/tree_owner is written
# here, by root, and by nothing else; once it exists it is the answer, and --dev
# and --production decide only what gets recorded the first time.
#
# That matters because this script is run by things that pass a mode without
# knowing the box: upgrade.php passes --production on every site it upgrades,
# including a developer checkout, and honouring that would hand the developer's
# tree to root on the next upgrade. The mode is a default, not an instruction.
#
# With no record: on a node it is root. On the developer box it is whichever
# account already owns public_html — a checkout the developer edits with their
# own editor, git and CLI test runner. www-data is not an answer in either mode:
# it is the account the whole spec is taking write access away from, so finding
# it there means the tree has not been re-owned yet and the invoking sudo user
# is the best available stand-in.
TREE_OWNER=""
TRUST_HELPER="$SCRIPT_DIR/_tree_trust.sh"
if [ -f "$TRUST_HELPER" ]; then
    # shellcheck source=_tree_trust.sh
    . "$TRUST_HELPER"
    if RECORDED="$(joinery_tree_owner_record "$SITE_ROOT")"; then
        TREE_OWNER="$RECORDED"
        if { [ "$MODE" == "production" ] && [ "$TREE_OWNER" != "root" ]; } \
           || { [ "$MODE" == "dev" ] && [ "$TREE_OWNER" == "root" ]; }; then
            echo "  Tree owner is recorded as '${TREE_OWNER}'; --${MODE} does not change it."
        fi
    fi
fi

if [ -z "$TREE_OWNER" ]; then
    if [ "$MODE" == "production" ]; then
        TREE_OWNER="root"
    else
        TREE_OWNER="$(stat -c '%U' "$SITE_ROOT/public_html" 2>/dev/null || true)"
        if [ -z "$TREE_OWNER" ] || [ "$TREE_OWNER" == "www-data" ] || [ "$TREE_OWNER" == "UNKNOWN" ]; then
            TREE_OWNER="${SUDO_USER:-root}"
        fi
    fi
fi
if ! id "$TREE_OWNER" >/dev/null 2>&1; then
    echo -e "${YELLOW}  WARNING: '$TREE_OWNER' is not an account here; falling back to root.${NC}"
    TREE_OWNER="root"
fi
# On a host that refuses unsigned code the tree is root's, whatever a record
# says or the mode asks: its owner is what keeps the web user from writing code
# into it (specs/host_restrictions.md D6). The record written below says root too.
if [ "$TREE_OWNER" != "root" ] && [ -f "$SCRIPT_DIR/_host_restrictions.sh" ]; then
    # shellcheck source=_host_restrictions.sh
    . "$SCRIPT_DIR/_host_restrictions.sh"
    if host_restriction_on "$SITE_ROOT/public_html" unsigned_packages; then
        echo "  This host refuses unsigned code ($(host_restrictions_file)): the tree is root's, not '${TREE_OWNER}'."
        TREE_OWNER="root"
    fi
fi
TREE_GROUP="$(id -gn "$TREE_OWNER")"
echo "  Tree owner: ${TREE_OWNER}:${TREE_GROUP}"

# The page cache the code reads is {site root}/cache/static_pages. Create it
# before the sweep so the ownership and mode fixes below always cover it —
# a missing or root-owned cache dir silently disables page caching.
mkdir -p "$SITE_ROOT/cache/static_pages" 2>/dev/null \
    || echo -e "${YELLOW}  WARNING: $SITE_ROOT/cache/static_pages is not a folder and could not be made one; pages are not cached.${NC}"

# Files with deliberately tighter, non-sweep permissions — the secret keys and
# the admin credentials, each re-pinned individually at the end. They are pruned
# from the sweeps below so those do not keep "correcting" them and then
# re-tightening them on every run, which changed their ctime on every deploy.
PINNED=(
    # Written at the end of this run, root:root 0644. Pruned so the data-set
    # sweep does not make it group-writable in between — the converger refuses
    # to trust a tree_owner file anyone but root or the owner could have written.
    "$SITE_ROOT/config/tree_owner"
    # Root's alone for the same reason: PackageSignature refuses a key file
    # anyone but root or the tree owner could have written.
    "$SITE_ROOT/config/release_verify_keys"
    "$SITE_ROOT/config/release_statement_keys"
    "$SITE_ROOT/config/release_trust"
    "$SITE_ROOT/config/transparency_log_keys"
    "$SITE_ROOT/config/release_log_required"
    "$SITE_ROOT/config/release_log_optional"
    # What root found of this site's code, and the disk space its host gives
    # it: written by root and read by the pool, which must not answer for it.
    "$SITE_ROOT/config/code_check"
    "$SITE_ROOT/config/disk_allowance"
    "$SITE_ROOT/config/relay_pull_key"
    "$SITE_ROOT/config/backup_site_key"
    "$SITE_ROOT/config/agent_signing_key"
    "$SITE_ROOT/config/release_statement_key"
    "$SITE_ROOT/config/admin_credentials.txt"
    # The database superuser pair (site_db_role.sh): root's alone, never the
    # pool's, or the role split protects nothing. A *.php under config/, so the
    # config sweep below names it too and leaves it out.
    "$SITE_ROOT/config/db_admin.php"
)

# Directories with deliberately tighter permissions. Separate from PINNED
# because a directory needs BOTH itself and its contents pruned — a lone
# -not -path skips the directory and then walks straight into it.
PINNED_DIRS=(
    "$SITE_ROOT/config/backup-ledger"
    # This release's manifest, kept for a container rebuilt from its image:
    # root writes it and root copies out of it (site_housekeeping.sh).
    "$SITE_ROOT/config/release_manifest"
)
# Root writes nothing under cache/ or logs/: its records for the site live in
# /var/lib/joinery/sites/SITENAME (specs/shell_command_audit.md D1), so the
# data set needs no pins for them.

PRUNE=()
for p in "${PINNED[@]}"; do PRUNE+=( -not -path "$p" ); done
for d in "${PINNED_DIRS[@]}"; do PRUNE+=( -not -path "$d" -not -path "$d/*" ); done
# Root's new folder for the kept manifest, before it takes that name.
PRUNE+=( -not -path "$SITE_ROOT/config/.release_manifest.*" )
# A developer checkout's object store is not part of either set. Re-owning it
# would rewrite tens of thousands of files' ctimes for nothing, and git is run
# by the developer, not by the web server.
PRUNE+=( -not -path "*/.git" -not -path "*/.git/*" )

# What changes a mode or an owner: _own_entry.pl, never chmod or chown by path.
OWN_ENTRY="$SCRIPT_DIR/_own_entry.pl"
if [ ! -f "$OWN_ENTRY" ] || ! command -v perl >/dev/null 2>&1; then
    echo -e "${RED}ERROR: $OWN_ENTRY or perl is missing; no permission was changed.${NC}" >&2
    exit 1
fi

# own_sweep MODE OWNER ROOT... EXPRESSION... — give what find picks under the
# sweep roots that mode and owner. An entry removed while the walk is in
# progress is not a failure: a directory can vanish between find listing it and
# opening it (findutils 4.9's -ignore_readdir_race does not cover that), which
# says "No such file or directory", and one the web user put a link or a file in
# the place of says "Not a directory". That is tolerated only for a path strictly
# under one of the roots: a missing root means the sweep is pointed somewhere
# wrong. Any other message, a failure with no message, or a change that was
# refused still fails the run. An entry _own_entry.pl names and passes over (its
# owner holds it, and it stays its owner's) is shown and fails nothing.
own_sweep() {
    local mode="$1" owner="$2"
    shift 2
    local roots=() arg
    for arg in "$@"; do
        case "$arg" in -*|'('|')'|'!'|',') break ;; esac
        roots+=( "${arg%/}" )
    done
    # find's messages, then a last line with both exit codes. _own_entry.pl speaks for itself: find writes a
    # message in pieces, and in one pipe the two were now and then mixed into a line that is neither's.
    local said found changed line path root under
    said="$( { LC_ALL=C find "$@" -printf '%H\0%P\0' 2>&3 | perl "$OWN_ENTRY" "$mode" "$owner"
               printf 'exit %s %s\n' "${PIPESTATUS[@]}"; } 3>&1 )" || true
    line="${said##*$'\n'}"
    said="${said%"$line"}"; said="${said%$'\n'}"
    read -r _ found changed <<< "$line"
    if [ "$found" = 0 ] && [ "$changed" = 0 ]; then
        [ -z "$said" ] || printf '%s\n' "$said" >&2
        return 0
    fi
    if [ "$changed" != 0 ] || [ -z "$said" ]; then
        [ -z "$said" ] || printf '%s\n' "$said" >&2
        return 1
    fi
    while IFS= read -r line; do
        path="$(printf '%s\n' "$line" | sed -n "s/^[^']*'\(.*\)': \(No such file or directory\|Not a directory\|Too many levels of symbolic links\)\$/\1/p")"
        under=false
        for root in "${roots[@]}"; do
            case "$path" in "$root"/?*) under=true; break ;; esac
        done
        if [ "$under" = false ]; then
            printf '%s\n' "$said" >&2
            return 1
        fi
    done <<< "$said"
    return 0
}

# own_one FILE|FOLDER MODE OWNER [pin] — one entry the script names itself. A
# link in its place is left as it is and said: what it names is not ours.
own_one() {
    local name="$1" mode="$2" owner="$3"
    if [ -L "$name" ]; then
        echo -e "${YELLOW}  WARNING: $name is a link; what it names was not changed.${NC}"
        return 0
    fi
    [ -f "$name" ] || [ -d "$name" ] || return 0
    [ "${4:-}" != pin ] || echo "  Pinning $name to $mode $owner..."
    printf '%s\0' "$(dirname "$name")" "$(basename "$name")" | perl "$OWN_ENTRY" "$mode" "$owner"
}

# Ownership and permissions are corrected with find, matching only what is
# ALREADY wrong — not a blanket chown -R / chmod -R. A recursive chown/chmod
# updates a file's ctime even when its owner and mode are unchanged, and GNU
# tar's incremental backup treats a ctime change as a content change. So an
# unconditional sweep on every deploy made the very next backup re-capture the
# whole tree, byte-for-byte unchanged. Touching only the files that actually need
# it keeps incrementals proportional to real change. Symlinks are skipped: their
# own mode is meaningless and following one could reach outside the tree (vendor),
# and an entry that became one after find saw it is passed over (_own_entry.pl).

# =============================================================================
# THE EXECUTABLE SET
# =============================================================================
# Everything the PHP pool executes or includes. Owned by the tree owner,
# readable by everyone (the pool among them), writable by nobody else.

EXEC_ROOTS=()
for d in public_html maintenance_scripts vendor; do
    [ -d "$SITE_ROOT/$d" ] && EXEC_ROOTS+=( "$SITE_ROOT/$d" )
done

# The site directory itself, and only itself: renaming public_html or dropping a
# replacement RELEASE_MANIFEST beside it needs write here, so the pool must not
# have it. Its other children (a checkout's .git, android/, ios/) are in neither
# set and are not walked.
echo "  Executable set: the site directory, public_html, maintenance_scripts, vendor..."
# Every sweep below sets an entry's mode BEFORE its owner, in one walk. Owner
# first, an entry sits between the two owned by its new owner at its old mode —
# a 0600 file handed to a new owner is readable by nobody in the group — and
# the walks over a large tree take seconds.
own_one "$SITE_ROOT" 755 "${TREE_OWNER}:${TREE_GROUP}"
for mf in RELEASE_MANIFEST RELEASE_MANIFEST.sig; do
    own_one "$SITE_ROOT/$mf" 644 "${TREE_OWNER}:${TREE_GROUP}"
done

if [ ${#EXEC_ROOTS[@]} -gt 0 ]; then
    TREE_OWNER_WRONG=( -not -user "$TREE_OWNER" -o -not -group "$TREE_GROUP" )
    own_sweep 755 "${TREE_OWNER}:${TREE_GROUP}" "${EXEC_ROOTS[@]}" -ignore_readdir_race "${PRUNE[@]}" -type d \
         \( -not -perm 755 -o "${TREE_OWNER_WRONG[@]}" \)

    # 644 for everything, 755 for shell scripts. install.sh, _site_init.sh and
    # this script are invoked as commands rather than as `bash <path>`, so the
    # execute bit is load-bearing on exactly that set. It grants nobody write.
    own_sweep 755 "${TREE_OWNER}:${TREE_GROUP}" "${EXEC_ROOTS[@]}" -ignore_readdir_race "${PRUNE[@]}" -type f -name '*.sh' \
         \( -not -perm 755 -o "${TREE_OWNER_WRONG[@]}" \)
    own_sweep 644 "${TREE_OWNER}:${TREE_GROUP}" "${EXEC_ROOTS[@]}" -ignore_readdir_race "${PRUNE[@]}" -type f -not -name '*.sh' \
         \( -not -perm 644 -o "${TREE_OWNER_WRONG[@]}" \)
fi

# config/ holds `require`d PHP. The directory belongs to the tree owner with
# group www-data at 0750 — the pool reads and traverses, and creating or
# removing a file in it takes the tree owner. Directory write alone would be
# enough to unlink Globalvars_site.php and leave a different one in its place.
CONFIG_DIR="$SITE_ROOT/config"
if [ -d "$CONFIG_DIR" ]; then
    echo "  Executable set: config/*.php to root:www-data 0640..."
    own_one "$CONFIG_DIR" 750 "${TREE_OWNER}:www-data"
    # root, not the tree owner: the pool has to read it and nobody else needs
    # to. On the developer box the developer is in the www-data group, so the
    # file is still readable from a shell and still not writable from one.
    # Not db_admin.php: the postgres pair is root's alone (re-pinned below).
    own_sweep 640 root:www-data "$CONFIG_DIR" -maxdepth 1 -type f -name '*.php' -not -name 'db_admin.php' \
         \( -not -perm 640 -o -not -user root -o -not -group www-data \)
fi

# =============================================================================
# THE DATA SET
# =============================================================================
# What the pool writes, and what nothing ever executes. www-data:www-data 0770
# in both modes: the web server owns its own data, and no other local account on
# the box can read an upload.

# A data entry's mode is wrong unless it is 770. A directory may also carry
# setgid (MailboxIndex and BackupDownload set 2770 so two accounts share the
# group); chmod 770 keeps that bit on a directory, so an exact 770 test would
# pick such a directory on every run and rewrite its ctime for nothing.
DATA_MODE_WRONG=( -not -perm -770 -o -perm /5007 -o \( -type f -perm /2000 \) )

DATA_ROOTS=()
for d in uploads static_files cache logs storage backups; do
    [ -d "$SITE_ROOT/$d" ] && DATA_ROOTS+=( "$SITE_ROOT/$d" )
done

echo "  Data set: uploads, static_files, cache, logs, storage, backups to www-data:www-data 0770..."
if [ ${#DATA_ROOTS[@]} -gt 0 ]; then
    # One walk, mode then owner on each entry it picks: two walks let an entry
    # made between them be handed to www-data with its birth mode (0755), which
    # locks its maker out until the next run.
    own_sweep 770 www-data:www-data "${DATA_ROOTS[@]}" -ignore_readdir_race "${PRUNE[@]}" \( -type f -o -type d \) \
         \( "${DATA_MODE_WRONG[@]}" -o -not -user www-data -o -not -group www-data \)
fi

# The non-PHP contents of config/ are data the pool reads and writes: this
# site's backup key, the relay pull key, the ledger. The pins below re-tighten
# the ones that need it.
if [ -d "$CONFIG_DIR" ]; then
    own_sweep 770 www-data:www-data "$CONFIG_DIR" -ignore_readdir_race -mindepth 1 "${PRUNE[@]}" \( -type f -o -type d \) \
         -not -name '*.php' \
         \( "${DATA_MODE_WRONG[@]}" -o -not -user www-data -o -not -group www-data \)
fi

# =============================================================================
# THE PINS
# =============================================================================

# SSH private keys demand 0600 and caller-only ownership — a group-readable key
# is one ssh refuses, silently breaking the relay mail pull on every deploy.
own_one "$SITE_ROOT/config/relay_pull_key" 600 www-data:www-data pin

# config/backup_site_key opens this site's own backups, so a wider mode would
# hand every backup this site ever made to anyone with a shell on the box. It
# stops at 640 rather than 600 because backups run under more than one account —
# the web user on the scheduled run, the deploy account from a shell — and both
# live in www-data.
own_one "$SITE_ROOT/config/backup_site_key" 640 www-data:www-data pin

# config/backup-ledger records what this machine uploaded, and a restore checks
# an archive against it before loading it as root over live data. A 770 sweep
# would not be "the web user owns it", it would be "anyone with a shell on this
# box can vouch for any bytes they like", on the one file whose entire job is
# vouching. That turns a management node's forged or replayed archive into an
# accepted one.
#
# 0700/0600 www-data:www-data, the same posture and the same reasoning as
# config/backup_site_key above: backups run as the web user (scheduled, and the
# agent's), and an operator may run one as root from a shell; both are parties
# already trusted to make a backup. What is closed is everybody else. It is made
# here when missing: the web user cannot create it in config/, and a backup
# with no ledger to record in refuses.
# The agent refuses a ledger that is group- or other-writable, so a future sweep
# that widened this again would fail restores loudly rather than silently
# accepting whatever it found.
LEDGER_DIR="$SITE_ROOT/config/backup-ledger"
if [ -d "$SITE_ROOT/config" ] && [ ! -e "$LEDGER_DIR" ] && [ ! -L "$LEDGER_DIR" ]; then
    mkdir "$LEDGER_DIR"
fi
own_one "$LEDGER_DIR" 700 www-data:www-data pin
if [ -d "$LEDGER_DIR" ] && [ ! -L "$LEDGER_DIR" ]; then
    own_sweep 700 www-data:www-data "$LEDGER_DIR" -ignore_readdir_race -mindepth 1 -type d
    own_sweep 600 www-data:www-data "$LEDGER_DIR" -ignore_readdir_race -type f
fi

# config/release_manifest: a container rebuilt from its image gets this
# release's signed file list back from here, copied by root. Root's alone, or
# the web user could put a link where root is about to write or read. One that
# is not root's yet is left as it is here: site_housekeeping.sh makes a new one
# in its place (_kept_manifest.sh).
KEPT_MANIFEST_DIR="$SITE_ROOT/config/release_manifest"
if [ ! -L "$KEPT_MANIFEST_DIR" ] && [ -n "$(find "$KEPT_MANIFEST_DIR" -maxdepth 0 -type d -user root 2>/dev/null)" ]; then
    own_one "$KEPT_MANIFEST_DIR" 755 root:root pin
    own_sweep 644 root:root "$KEPT_MANIFEST_DIR" -ignore_readdir_race -maxdepth 1 -type f
fi

# The agent release signing key — the fleet trust root. Anyone who can read it
# can sign agent updates that every node installs and runs as root. Publishing
# is a job of this management node's own agent, which runs as root, so root is
# the only reader the key needs: 600 root:root, and an operator's login on this
# box cannot copy it. The web stack never reads it (the health panel only calls
# is_file), and the CLI publish is `sudo php .../publish_upgrade.php`. Exists
# only on the publishing box.
SIGNING_KEY="$SITE_ROOT/config/agent_signing_key"
own_one "$SIGNING_KEY" 600 root:root pin

# The release statement key signs the statement every release writes to the
# public log. Same reader, same reason as the agent signing key: only a root
# publish uses it. Exists only on the publishing box.
STATEMENT_KEY="$SITE_ROOT/config/release_statement_key"
own_one "$STATEMENT_KEY" 600 root:root pin

# The install-time admin password, for whoever can already reach the server as
# root. The sweep above would hand it to the web server user, so re-pin it last.
CRED_FILE="$SITE_ROOT/config/admin_credentials.txt"
own_one "$CRED_FILE" 600 root:root pin

# The database superuser pair (site_db_role.sh, mail_access_hardening WP4): the
# shell tools run as root read it, and no PHP process may. Re-pinned last for
# the same reason as the credentials file.
DB_ADMIN_FILE="$SITE_ROOT/config/db_admin.php"
own_one "$DB_ADMIN_FILE" 600 root:root pin

# The keys root verifies every package against before it goes into the tree.
# Public keys, so the pool may read them; root:root 0644 so only root can
# change which keys count. Written by the host converger; re-pinned here.
VERIFY_KEYS="$SITE_ROOT/config/release_verify_keys"
own_one "$VERIFY_KEYS" 644 root:root pin

# The release log's keys, and the switch that requires it (release_transparency
# D5, D6): root's for the same reason. A statement or log key file anyone else
# can write is a file anyone else can add a key to, and the verifier ignores an
# opt-out it cannot trust to be root's. The code check and the disk allowance
# are root's word on this site, so they are root's too.
for LOG_FILE in release_statement_keys release_trust transparency_log_keys release_log_required release_log_optional \
        code_check disk_allowance; do
    own_one "$SITE_ROOT/config/$LOG_FILE" 644 root:root pin
done

# --- Record who owns this tree -----------------------------------------------
# The host converger runs as root every few minutes and asserts the executable
# set's ownership before it executes anything out of the tree. In the state that
# assertion is for — the pool owning the code — the tree itself cannot answer
# "who should own this", so the answer is written down here while it is known.
#
# root:root 0644 inside a 0750 config/ directory: root and the tree owner are
# the only accounts that can write it, the runner can read it before it trusts
# anything, and it survives with no database and no PHP.
OWNER_FILE="$CONFIG_DIR/tree_owner"
if [ -d "$CONFIG_DIR" ]; then
    echo "  Recording tree owner '${TREE_OWNER}' in $OWNER_FILE..."
    # Written beside it and moved over: a link under its name is replaced, never written through.
    OWNER_NEW="$(mktemp "$CONFIG_DIR/.tree_owner.XXXXXX")"
    printf '%s\n' "$TREE_OWNER" > "$OWNER_NEW"
    chmod 644 "$OWNER_NEW"
    mv -fT "$OWNER_NEW" "$OWNER_FILE"
fi

echo -e "${GREEN}Done. Permissions fixed for $SITE_NAME.${NC}"
