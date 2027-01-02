#!/usr/bin/env bash

# restore_chain.sh - Restore a project from an incremental backup chain
# Version: 1.19.0 - a restore over a site brings back the data and keeps this server's own code: the database and
#   the web user's folders, nothing of the backup's public_html, maintenance_scripts or config/. Plugins and themes in
#   the backup that are the owner's own are kept for the owner to answer about; the database is brought up to this
#   server's code. --with-code takes the backup's code too; so do --target-dir and a dormant copy
# Version: 1.18.0 - root unpacks the chain only in a folder nobody else can write to, before anything is
#   replaced, and lays the code and config/ down from there: no link, device or pipe of a backup's comes along,
#   and this machine's own files in config/ are never written over. The web user's folders (uploads,
#   static_files, storage) are filled by the web user itself, and so are the offloaded files
# Version: 1.17.0 - the database's dump is read (restore_database.sh --check) before any file is replaced: one the
#   engine refuses stops the restore with nothing changed. The copy of this release's tools takes the perl
#   helper fix_permissions.sh needs (_own_entry.pl)
# Version: 1.16.2 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
# Version: 1.16.1 - what the run lists at the site root is compared in the shell. Piped into grep -q, which stops
#   reading at its match, the comparison now and then failed under pipefail, and a listed entry was removed
# Version: 1.16.0 - the data root grows as the restore fills it (keep_data_root_growing): the converger that
#   grows it is held off until the restore ends, and a large site filled it before that
# Version: 1.15.1 - the offloaded-files engine is started with the host runner lock closed (9>&-): the uploads
#   owner is never handed a descriptor on root's lock (specs/root_loads_no_plugin_class.md WP9)
# Version: 1.15.0 - tamper tags: with the key in hand, backup_envelope.php verify-chain checks every run's tag
#   before anything is decrypted, and a missing or wrong one stops the restore (so does a tool that is missing or
#   too old to check). A chain that carries tags has its offloaded-files index settled against the manifest
#   before anything is written: a changed, missing or unlisted index is refused
# Version: 1.14.1 - colours only on a terminal: captured output carries no escape codes
# Version: 1.14.0 - --db-user USER is forwarded to the database engine (the gates run it as the site's own
#   role; a root restore keeps postgres)
# Version: 1.13.0 - the tools copy carries install_tools/*.php as well: the engine's config reader
#   (_config_value.php) hands the restored database to the site's own role (mail_access_hardening WP4)
# Version: 1.12.0 - the site root's own deletions are replayed here, not by tar, and never take what is the
#                  machine's: a mount point (the site container engine mounts a volume at each top-level
#                  directory) or an upgrade's trees; an own server's chain restored into a container failed
#                  as busy on the deploy/ volume the source never had (B107). An extraction that fails puts
#                  this machine's own files back before it stops: the exit's clean-up deleted the only copy,
#                  and left the chain's config with another machine's database password in place (B108)
# Version: 1.11.0 - the database restore and the reconcile run with this release's tools, copied before the
#                  extraction: an older run puts older tools back, and one refused what this release asks (B23)
# Version: 1.10.0 - the database restore is told which run it restores (--restored-run), and records it as
#                  finished: the dump held it as running, for ever (B19)
# Version: 1.9.0 - an upgrade's own trees (deploy/, upgrades/, upgrade_archives/, public_html_*) are never
#                  written from a chain, on every host; this machine keeps its own copy of every file in MACHINE_CONFIG_FILES (_restore_guard.sh);
#                  on a host that refuses unsigned code the chain is unpacked into a scratch directory and
#                  checked first (top-level entries, and its code against this machine's own verifier), and
#                  its trust files are removed (specs/host_restrictions.md D5)
# Version: 1.8.1 - a dry run with --skip-database says the database is left as it is, instead of naming a dump
#                  it would not restore
# Version: 1.8.0 - reads manifest version 3, whose runs each write their own manifest-NNNN.json:
#                  --artifacts may hold manifest.json or the chain's run manifests, and the newest
#                  is read (specs/storage_targets.md F9). --manifest-sha256 refuses a manifest that is
#                  not the one recorded when it was written, and the hash used is always printed
# Version: 1.7.0 - --adopt-secret-key: this machine keeps its own Globalvars_site.php and takes
#                  only the chain's secret_box_key into it, so what the source sealed opens here
#                  (a copy onto new hardware; specs/site_copy.md WP2). --skip-ssl is passed to
#                  the reconcile.
# Version: 1.6.0 - holds the host runner lock (host_runner_lock.sh) from before the first write
#                  until exit, so the host converger never runs installers against a half-restored
#                  tree
# Version: 1.5.0 - reads manifest versions 1 and 2. The plan is per kind, as BackupChain::restore_plan
#                  makes it: each kind from its newest level 0 at or before the run. A version-2
#                  chain's data archives are applied as a version-1 chain's files are; its code
#                  archives (rooted at public_html) are applied into the site directory after them.
#                  A physical database backup (pgdata) is refused before anything is written, unless
#                  --skip-database.
# Version: 1.4.1 - the offloaded-files step checks that the uploads owner can read the tree and
#                  the index before running as that account, and says what to fix when not
# Version: 1.4.0 - --objects DIR brings the run's offloaded files home after the database is
#                  loaded (utils/restore_objects.php over the shelf's objects/ tree, downloaded
#                  with the site's own credential); --objects-mode and --epoch-key go with it
# Version: 1.3.1 - the sudo probe lists the rules and requires NOPASSWD: ALL (see backup_files.sh 1.1.2)
# Version: 1.3.0 - config/backup-ledger is held across the extraction. The incremental extract
#                  replays deletions, and the directory is absent from the listings of runs
#                  taken before it existed — so a chain restore DELETED the record every later
#                  restore checks its archives against, and the next one refused everything
# Version: 1.2.1 - the sudo capability probe asks with -v instead of running true,
#                  which sudo mails root about when the account may not. Same
#                  change in the sibling scripts.
# Version: 1.2.0 - the chain is reconciled to the machine it lands on, exactly as the archive
#                  path is: this machine's own config and site key survive the extraction, the
#                  captured virtualhost is never installed, and reconcile_site.sh settles the
#                  domain, the shape and the serving config. --domain names the result.
# Version: 1.1.0 - a target whose last segment is not the directory the archive
#                  carries is refused. It used to restore to dirname(target) plus
#                  the archive's own name and still report success, so a restore
#                  aimed at a scratch directory could land on the live site --
#                  and extraction deletes files, so that is destructive, not
#                  merely surprising. --help no longer truncates its own options.
# Version: 1.0.1 - a failed verification prints its reason (the verifier's stderr was
#                  not captured, so the error line came out empty)
# Version: 1.0.0
#
# Description:
#   Restores a chain: the full, then every incremental up to the run you asked
#   for, applied IN ORDER with tar's incremental extraction so that files
#   deleted between runs are deleted on restore too. Then the database dump
#   belonging to that run.
#
#   Order is the whole point. Applying incrementals out of order, or skipping
#   one, produces a tree that never existed on the original machine — so this
#   script takes the order from the manifest rather than from a directory
#   listing, and verifies every artifact against its recorded size and hash
#   BEFORE it touches anything.
#
# Usage:
#   ./restore_chain.sh PROJECT --artifacts DIR --key-file PATH [--manifest-sha256 HEX] [--seq N] [--dry-run] [--force]
#
# Options:
#   PROJECT           Project name; restores to /var/www/html/PROJECT
#   --target-dir DIR  Restore into THIS directory instead. Same reason as
#                     backup_files.sh --project-dir: the deletion-replay
#                     behaviour has to be testable without a live site.
#                     Its LAST SEGMENT must be the directory name the archive
#                     carries (the one backup_files.sh archived), because tar
#                     recreates that directory itself. A mismatch is refused,
#                     naming the path to use.
#   --artifacts DIR   Directory holding the chain's manifest (manifest.json, or a
#                     version-3 chain's newest manifest-NNNN.json) and the
#                     downloaded artifacts
#   --key-file PATH   The chain data key (recover it with backup_envelope.php open).
#                     A key beginning "tagged." says the chain carries tamper
#                     tags: every run's tag is checked with it before anything
#                     is decrypted, and a missing or wrong one stops the restore.
#   --manifest-sha256 HEX
#                     The manifest's sha256 as recorded when it was written (the
#                     management node shows it beside the run; the run's ledger
#                     file in the bucket holds it). A manifest that differs is
#                     refused before anything is read. Without it, a chain whose
#                     tags verify needs nothing more; for one that carries none,
#                     the hash of the manifest used is printed for the operator
#                     to compare.
#   --seq N           Restore as at run N. Default: the newest run in the chain.
#   --domain DOMAIN   The domain the restored site is to answer to. Defaults to
#                     the domain THIS machine's config already names — a restore
#                     run by hand has an operator present, so "leave this
#                     machine's identity alone" is the right default. A restore
#                     run as a job requires the value.
#   --skip-database   Files only
#   --with-code       Take the backup's code, config/ and the rest of the site
#                     root too. Without it a restore over a site brings back the
#                     database and the uploaded files (uploads, static_files,
#                     storage) and leaves the code as this server's release has
#                     it, so a break-in that changed code does not come back
#                     with the data. Implied by a --target-dir that is not the
#                     site's own folder, and on a server that is a dormant copy
#                     being made of another site.
#   --objects DIR     Bring the run's offloaded files home after the database is
#                     loaded: DIR is the shelf's objects/ tree ({epoch}/envelope.json
#                     and {epoch}/{name}.enc), downloaded with the site's own
#                     credential. Runs the restored tree's utils/restore_objects.php
#                     over the run's index (objects-NNNN.json.gz in --artifacts).
#   --objects-mode M  missing (default): only what the file store cannot serve;
#                     all: every offloaded file (a site leaving its bucket).
#   --epoch-key E=F   A recovered key file for epoch E, where this machine's own
#                     key does not open its envelope (repeatable).
#   --adopt-secret-key  Take the chain's secret_box_key into this machine's own
#                     config, keeping everything else in it (the database
#                     settings, the paths). For a copy of another machine's
#                     site: without it, every secret the source sealed is dead
#                     here. Refused when this machine has no config of its own.
#   --skip-ssl        Passed to the reconcile: do not arm the certificate retry
#                     (a copy that must not ask Let's Encrypt for anything)
#   --skip-reconcile  Do not reconcile to this machine (files-only rehearsals and
#                     restores into a scratch --target-dir)
#   --dry-run         Verify the chain and report the plan; change nothing
#   --force           Skip the confirmation prompt
#   --help
#
# Without the backup's code, its plugins and themes that are not Joinery's own (a
# local fork, one made for this site) are kept in uploads/restored_packages and
# listed on the Plugins and Themes pages, where the owner puts them back or takes
# Joinery's version. None of them runs until then.
#
# With it, files that are the MACHINE's, not the chain's, survive the extraction
# (MACHINE_CONFIG_FILES in ../install_tools/_restore_guard.sh):
# config/Globalvars_site.php (this machine's database password and secret_box_key),
# config/backup_site_key (one machine's identity as a recipient of its own
# backups), and the files that decide what this machine trusts. Inheriting the
# first is how a clean-looking restore ends in SQLSTATE[08006] on every page.
# --adopt-secret-key is the one exception, and it takes one value out of the
# first, never the file.
#
# On a host that refuses unsigned code (a multi-tenant host) the chain is checked
# in a scratch directory before anything is written, and its trust files are
# never used (specs/host_restrictions.md D5).

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; BLUE='\033[0;34m'; CYAN='\033[0;36m'; NC='\033[0m'
[ -t 1 ] && [ -t 2 ] || { RED=''; GREEN=''; YELLOW=''; BLUE=''; CYAN=''; NC=''; }  # colours only on a terminal
print_info()    { echo -e "${BLUE}[INFO]${NC} $1" >&2; }
print_success() { echo -e "${GREEN}[SUCCESS]${NC} $1" >&2; }
print_warning() { echo -e "${YELLOW}[WARNING]${NC} $1" >&2; }
print_error()   { echo -e "${RED}[ERROR]${NC} $1" >&2; }
print_dry()     { echo -e "${CYAN}[DRY-RUN]${NC} $1" >&2; }

PROJECT_NAME=""
ARTIFACT_DIR=""
KEY_FILE=""
DB_USER=""   # --db-user: the role the engine restores as (postgres when unset)
MANIFEST_SHA256=""
SEQ=""
TARGET_DIR_OVERRIDE=""
DRY_RUN=false
FORCE=false
SKIP_DATABASE=false
WITH_CODE=false
DOMAIN=""
SKIP_RECONCILE=false
SKIP_SSL=false
ADOPT_SECRET_KEY=false
OBJECTS_DIR=""
OBJECTS_MODE="missing"
EPOCH_KEYS=()

while [[ $# -gt 0 ]]; do
    case $1 in
        --artifacts)      ARTIFACT_DIR="$2"; shift 2 ;;
        --target-dir)     TARGET_DIR_OVERRIDE="$2"; shift 2 ;;
        --key-file)       KEY_FILE="$2"; shift 2 ;;
        --db-user)        DB_USER="$2"; shift 2 ;;
        --db-user=*)      DB_USER="${1#*=}"; shift ;;
        --manifest-sha256) MANIFEST_SHA256="$(echo "$2" | tr 'A-F' 'a-f')"; shift 2 ;;
        --seq)            SEQ="$2"; shift 2 ;;
        --domain)         DOMAIN="$2"; shift 2 ;;
        --domain=*)       DOMAIN="${1#*=}"; shift ;;
        --skip-reconcile) SKIP_RECONCILE=true; shift ;;
        --skip-ssl)       SKIP_SSL=true; shift ;;
        --adopt-secret-key) ADOPT_SECRET_KEY=true; shift ;;
        --skip-database)  SKIP_DATABASE=true; shift ;;
        --with-code)      WITH_CODE=true; shift ;;
        --objects)        OBJECTS_DIR="$2"; shift 2 ;;
        --objects-mode)   OBJECTS_MODE="$2"; shift 2 ;;
        --epoch-key)      EPOCH_KEYS+=("$2"); shift 2 ;;
        --dry-run|-n)    DRY_RUN=true; shift ;;
        --force|-f)      FORCE=true; shift ;;
        # Print the header block to its end rather than a fixed line range, which
        # silently dropped the last options as the header grew.
        --help|-h)       awk 'NR<3 {next} /^#/ {sub(/^# ?/,""); print; next} {exit}' "$0"; exit 0 ;;
        -*)              print_error "Unknown option: $1"; exit 1 ;;
        *)
            if [ -z "$PROJECT_NAME" ]; then PROJECT_NAME="$1"; else
                print_error "Multiple project names given."; exit 1
            fi
            shift ;;
    esac
done

[ -n "$PROJECT_NAME" ] || { print_error "Project name is required."; exit 1; }
[ -n "$ARTIFACT_DIR" ] || { print_error "--artifacts is required."; exit 1; }
[ -d "$ARTIFACT_DIR" ] || { print_error "Artifact directory not found: $ARTIFACT_DIR"; exit 1; }
if [ -n "$OBJECTS_DIR" ]; then
    [ -d "$OBJECTS_DIR" ] || { print_error "Offloaded-files directory not found: $OBJECTS_DIR"; exit 1; }
    case "$OBJECTS_MODE" in missing|all) ;; *) print_error "--objects-mode must be missing or all."; exit 1 ;; esac
fi

# The chain's manifest: manifest.json, or for a version-3 chain the newest of
# its run manifests (manifest-0000.json, manifest-0001.json, ...), each of
# which names every run before it.
MANIFEST="${ARTIFACT_DIR}/manifest.json"
if [ ! -f "$MANIFEST" ]; then
    MANIFEST=$(ls -1 "$ARTIFACT_DIR" 2>/dev/null | grep -E '^manifest-[0-9]{4,}\.json$' | sort -t- -k2 -n | tail -n 1 || true)
    [ -n "$MANIFEST" ] && MANIFEST="${ARTIFACT_DIR}/${MANIFEST}"
fi
[ -n "$MANIFEST" ] && [ -f "$MANIFEST" ] || { print_error "No manifest.json or manifest-NNNN.json in $ARTIFACT_DIR"; exit 1; }
# The manifest names every archive's hash, so the archives are only as good as
# it is: checked against the hash recorded when it was written, when given.
MANIFEST_ACTUAL="$(sha256sum "$MANIFEST" | cut -d' ' -f1)"
if [ -n "$MANIFEST_SHA256" ] && [ "$MANIFEST_SHA256" != "$MANIFEST_ACTUAL" ]; then
    print_error "$(basename "$MANIFEST")'s sha256 is ${MANIFEST_ACTUAL}, not the ${MANIFEST_SHA256} recorded when it was written."
    print_error "It is not the manifest that run wrote; nothing is restored from it."
    exit 1
fi

# Tamper tags. A chain whose key begins "tagged." carries a tag on every run,
# computed under a key derived from the chain's own data key, so only someone
# who can open the chain could have written its manifest. Checked here, with
# the key in hand, before the manifest is believed about anything and before a
# byte is decrypted. It fails closed: for a tagged key, a tool that is missing,
# or too old to check, stops the restore. A key without the prefix owes no tag,
# and needs neither the tool nor php. A run with no key file (a dry run) checks
# nothing here and says so below; a restore never gets that far without one.
CHAIN_TAGS=""
if [ -n "$KEY_FILE" ] && [ -f "$KEY_FILE" ]; then
    if [ "$(head -c 7 "$KEY_FILE" 2>/dev/null | tr -d '\0')" != "tagged." ]; then
        CHAIN_TAGS="none"
    else
        ENVELOPE_TOOL="${SCRIPT_DIR}/backup_envelope.php"
        [ -f "$ENVELOPE_TOOL" ] || { print_error "backup_envelope.php is not beside this script, so the chain's tamper tags cannot be checked; nothing is restored."; exit 1; }
        command -v php >/dev/null 2>&1 || { print_error "php is required to check the chain's tamper tags; nothing is restored."; exit 1; }
        # The answer is the tool's stdout alone; what it says on stderr is
        # shown when it refuses and never read as the answer.
        TAG_ERR=$(mktemp)
        TAG_OUT=$(php "$ENVELOPE_TOOL" verify-chain --manifest "$MANIFEST" --key-file "$KEY_FILE" 2>"$TAG_ERR") || {
            print_error "The chain's tamper tags did not verify; nothing is restored."
            print_error "$(cat "$TAG_ERR") $TAG_OUT"
            rm -f "$TAG_ERR"
            exit 1
        }
        # A tagged key owes tags: only "verified" lets the restore go on.
        if [ "$TAG_OUT" != "CHAIN_TAGS=verified" ]; then
            print_error "backup_envelope.php did not answer that the chain's tamper tags verify; nothing is restored."
            print_error "$(cat "$TAG_ERR") $TAG_OUT"
            rm -f "$TAG_ERR"
            exit 1
        fi
        rm -f "$TAG_ERR"
        CHAIN_TAGS="verified"
    fi
fi

if [ -n "$MANIFEST_SHA256" ]; then
    echo "Manifest: $(basename "$MANIFEST") sha256 ${MANIFEST_ACTUAL} (matches the recorded hash)"
elif [ "$CHAIN_TAGS" = "verified" ]; then
    echo "Manifest: $(basename "$MANIFEST") sha256 ${MANIFEST_ACTUAL}"
else
    echo "Manifest: $(basename "$MANIFEST") sha256 ${MANIFEST_ACTUAL} -- nothing vouches for it here: no --manifest-sha256 was"
    echo "  given. Compare it with the hash recorded when it was written before trusting this restore."
fi
case "$CHAIN_TAGS" in
    verified) echo "Chain tags: verified" ;;
    none)     echo "Chain tags: none (a backup from before tags)" ;;
    *)        echo "Chain tags: not checked (no --key-file)" ;;
esac
command -v python3 >/dev/null 2>&1 || { print_error "python3 is required to read the manifest."; exit 1; }

# ── Plan and verify ─────────────────────────────────────────────────────────
#
# Everything is checked before anything is written. A chain that is missing an
# artifact, or has one that does not match its hash, must fail while the live
# site is still intact — not half way through overwriting it.

PLAN=$(python3 - "$MANIFEST" "${SEQ:-}" 2>&1 <<'PY'
import hashlib, json, os, sys

manifest_path, want = sys.argv[1], sys.argv[2]
d = os.path.dirname(manifest_path)

with open(manifest_path) as fh:
    m = json.load(fh)

version = int(m.get('version', 0))
if version not in (1, 2, 3):
    sys.exit("unsupported chain manifest version %s; this script reads versions 1, 2 and 3" % m.get('version'))

runs = m.get('runs') or []
if not runs:
    sys.exit("this chain manifest lists no runs")

seq = (len(runs) - 1) if want == '' else int(want)
if seq < 0 or seq >= len(runs):
    sys.exit("this chain has no run %d" % seq)
if version == 1 and int(runs[0].get('level', 1)) != 0:
    sys.exit("this chain does not begin with a full backup")

# The same rules as BackupChain::restore_plan. Version 1 has one level per
# run, the files archive's; version 2 records a level on every artifact of a
# kind that increments, so each kind goes back to its own newest full.
TREES = {1: ['files'], 2: ['data', 'code'], 3: ['data', 'code']}
INCREMENTS = ('files', 'code', 'data', 'pgdata')

def level(run, kind):
    if kind not in INCREMENTS:
        return 0
    if version < 2:
        return int(run.get('level', 1)) if kind == 'files' else 0
    return int(((run.get('artifacts') or {}).get(kind) or {}).get('level', 1))

def chain(kind):
    start = None
    for i in range(seq, -1, -1):
        arts = runs[i].get('artifacts') or {}
        if kind not in arts:
            sys.exit("run %d has no %s artifact" % (i, kind))
        if level(runs[i], kind) == 0:
            start = i
            break
    if start is None:
        sys.exit("this chain has no full %s backup at or before run %d" % (kind, seq))
    return [runs[i]['artifacts'][kind] for i in range(start, seq + 1)]

def check(entry):
    path = os.path.join(d, entry['name'])
    if not os.path.isfile(path):
        sys.exit("missing backup artifact: %s" % entry['name'])
    size = os.path.getsize(path)
    if entry.get('bytes') and size != int(entry['bytes']):
        sys.exit("%s is %d bytes but the manifest says %d - it is incomplete, not restoring"
                 % (entry['name'], size, int(entry['bytes'])))
    if entry.get('sha256'):
        h = hashlib.sha256()
        with open(path, 'rb') as fh:
            for chunk in iter(lambda: fh.read(1 << 20), b''):
                h.update(chunk)
        if h.hexdigest() != entry['sha256']:
            sys.exit("%s does not match its recorded hash - it is damaged, not restoring"
                     % entry['name'])
    return path

# A version-2 chain's data archive is rooted at the site directory, as a
# version-1 files archive is, and is applied the same way; its code archive is
# rooted at public_html and applied into the site directory after it.
TAG = {'files': 'FILES', 'data': 'FILES', 'code': 'CODE'}
lines = []
for kind in TREES[version]:
    for entry in chain(kind):
        lines.append("%s\t%s" % (TAG[kind], check(entry)))

last = runs[seq].get('artifacts') or {}
if 'pgdata' in last:
    for entry in chain('pgdata'):
        lines.append("PGDATA\t%s" % check(entry))
elif 'db' in last:
    lines.append("DB\t%s" % check(last['db']))
if 'meta' in last:
    lines.append("META\t%s" % check(last['meta']))

lines.append("SEQ\t%d" % seq)
lines.append("CHAIN\t%s" % m.get('chain_id', ''))
# The run itself, for the database restore to record as finished (B19): its
# level (0 = full), its artifacts' bytes, and when it was recorded.
import calendar, time as _time
try:
    at = calendar.timegm(_time.strptime(str(runs[seq].get('time', '')), '%Y-%m-%dT%H:%M:%SZ'))
except ValueError:
    at = 0
lines.append("RUN\t%d:%d:%d" % (int(runs[seq].get('level', 1)),
    sum(int((a or {}).get('bytes') or 0) for a in last.values()), at))
print("\n".join(lines))
PY
) || { print_error "$PLAN"; exit 1; }

FILES_ARCHIVES=()
CODE_ARCHIVES=()
PGDATA_ARCHIVES=()
DB_ARCHIVE=""
META_ARCHIVE=""
CHAIN_ID=""
RESTORE_SEQ=""
RESTORE_RUN=""
while IFS=$'\t' read -r kind value; do
    case "$kind" in
        FILES) FILES_ARCHIVES+=("$value") ;;
        CODE)  CODE_ARCHIVES+=("$value") ;;
        PGDATA) PGDATA_ARCHIVES+=("$value") ;;
        DB)    DB_ARCHIVE="$value" ;;
        META)  META_ARCHIVE="$value" ;;
        SEQ)   RESTORE_SEQ="$value" ;;
        CHAIN) CHAIN_ID="$value" ;;
        RUN)   RESTORE_RUN="$value" ;;
    esac
done <<< "$PLAN"

print_success "Chain ${CHAIN_ID} verified: $(( ${#FILES_ARCHIVES[@]} + ${#CODE_ARCHIVES[@]} )) archive(s) to apply, restoring as at run ${RESTORE_SEQ}"

# The offloaded-files index is handed to restore_objects.php as it is, and it
# decides which files come home. In a chain whose tags verify, the manifest is
# what says which index the run wrote, so it is settled here, before anything
# is written: the file the run names, matching it, or nothing. An index that
# is missing would otherwise only be a warning further down, and deleting one
# small file would drop every offloaded file from the restore.
if [ "$CHAIN_TAGS" = "verified" ] && [ -n "$OBJECTS_DIR" ]; then
    INDEX_CHECK=$(python3 - "$MANIFEST" "$RESTORE_SEQ" 2>&1 <<'PY'
import hashlib, json, os, sys

manifest_path, seq = sys.argv[1], int(sys.argv[2])
with open(manifest_path) as fh:
    m = json.load(fh)
name = "objects-%04d.json.gz" % seq
path = os.path.join(os.path.dirname(manifest_path), name)
entry = ((m.get('runs') or [])[seq].get('artifacts') or {}).get('objects')
if entry is None:
    if os.path.exists(path):
        sys.exit("%s is here, and run %d wrote no offloaded-files index. It is not this chain's; nothing is restored." % (name, seq))
    sys.exit(0)
if entry.get('name') != name or not os.path.isfile(path):
    sys.exit("run %d wrote an offloaded-files index (%s) that is not here. Without it no offloaded file would be brought home; nothing is restored."
             % (seq, entry.get('name')))
h = hashlib.sha256()
with open(path, 'rb') as fh:
    for chunk in iter(lambda: fh.read(1 << 20), b''):
        h.update(chunk)
if os.path.getsize(path) != int(entry['bytes']) or h.hexdigest() != entry['sha256']:
    sys.exit("%s is not the offloaded-files index run %d wrote. It was changed or replaced; nothing is restored." % (name, seq))
PY
    ) || { print_error "$INDEX_CHECK"; exit 1; }
fi

# Refused before anything is written: a restore that brought the files back and
# then could not load the database would leave the site half-restored.
if [ "${#PGDATA_ARCHIVES[@]}" -gt 0 ] && [ "$SKIP_DATABASE" = false ]; then
    print_error "This run's database is a physical backup (pgdata), which this script cannot restore."
    print_error "Restore the files with --skip-database, or use a build that restores physical backups."
    exit 1
fi

# A rehearsal elsewhere takes everything. A --target-dir that is the site's own
# folder is no rehearsal: it asks for a restore over the site, and is one.
if [ -n "$TARGET_DIR_OVERRIDE" ]; then
    if [ "$(realpath -m -- "$TARGET_DIR_OVERRIDE")" = "$(realpath -m -- "/var/www/html/${PROJECT_NAME}")" ]; then
        TARGET_DIR_OVERRIDE=""
    else
        WITH_CODE=true
    fi
fi

if [ "$DRY_RUN" = true ]; then
    [ "$WITH_CODE" = true ] || print_dry "Data only: this server's own code and config/ stay (--with-code takes the backup's)"
    print_dry "Would apply, in order:"
    for a in "${FILES_ARCHIVES[@]}"; do print_dry "  $(basename "$a")"; done
    for a in ${CODE_ARCHIVES[@]+"${CODE_ARCHIVES[@]}"}; do print_dry "  $(basename "$a") (into the site directory)"; done
    if [ "$SKIP_DATABASE" = true ]; then
        print_dry "The database is left as it is (--skip-database)"
    elif [ -n "$DB_ARCHIVE" ]; then
        print_dry "Then restore database from $(basename "$DB_ARCHIVE")"
    fi
    [ -n "$OBJECTS_DIR" ] && print_dry "Then bring offloaded files home from ${OBJECTS_DIR} (${OBJECTS_MODE})"
    echo "RESTORE_PLAN_OK"
    exit 0
fi

[ -n "$KEY_FILE" ] || { print_error "--key-file is required to restore."; exit 1; }
[ -f "$KEY_FILE" ] || { print_error "--key-file '$KEY_FILE' does not exist"; exit 1; }

PROJECT_DIR="${TARGET_DIR_OVERRIDE:-/var/www/html/${PROJECT_NAME}}"
PROJECT_DIR="${PROJECT_DIR%/}"
PARENT="$(dirname "$PROJECT_DIR")"

# The archive carries its own top-level directory — backup_files.sh tars
# `basename` of what it archived, from that directory's parent — so extraction
# necessarily lands at PARENT/<that name>, and the last segment of the target is
# not free. Left unchecked, --target-dir silently restored somewhere else and
# still reported success: pointing it at /var/www/html/scratch would extract over
# /var/www/html/<project>, the live site, and extraction runs with
# `tar --incremental`, which DELETES local files the archive's listing does not
# mention. So read the name out of the archive and refuse a target that does not
# match, rather than writing to a directory nobody asked for.
ARCHIVE_ROOT=""
if [ "${#FILES_ARCHIVES[@]}" -gt 0 ]; then
    ARCHIVE_ROOT="$( { ( openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 \
                            -in "${FILES_ARCHIVES[0]}" 2>/dev/null \
                          | tar tzf - 2>/dev/null ) 3< "$KEY_FILE" || true; } \
                     | head -n 1 | cut -d/ -f1 || true )"
fi

if [ -z "$ARCHIVE_ROOT" ]; then
    print_error "Could not read the archive's contents with this key."
    print_error "Check --key-file: it must be the chain data key, recovered with"
    print_error "  backup_envelope.php open --sidecar <manifest> --private <recovery key>"
    print_error "(for a chain from before tamper tags, add --manifest-sha256 <recorded hash>)"
    exit 1
fi

if [ "$ARCHIVE_ROOT" != "$(basename "$PROJECT_DIR")" ]; then
    print_error "This chain restores a directory named '${ARCHIVE_ROOT}', so it can only be written to a path ending in that name."
    print_error "Requested: ${PROJECT_DIR}"
    print_error "Use:       --target-dir ${PARENT}/${ARCHIVE_ROOT}"
    exit 1
fi

# A code archive is rooted at public_html and extracted into the site
# directory; anything else in that position would write somewhere unasked for.
if [ "${#CODE_ARCHIVES[@]}" -gt 0 ]; then
    CODE_ROOT="$( { ( openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 \
                         -in "${CODE_ARCHIVES[0]}" 2>/dev/null \
                       | tar tzf - 2>/dev/null ) 3< "$KEY_FILE" || true; } \
                  | head -n 1 | cut -d/ -f1 || true )"
    if [ "$CODE_ROOT" != "public_html" ]; then
        print_error "The code archive $(basename "${CODE_ARCHIVES[0]}") is not rooted at public_html (it reads '${CODE_ROOT}'); not restoring."
        exit 1
    fi
fi

# The key is spliced into this machine's own config, so there has to be one:
# without it there is no database password to keep, and a restore that ends
# with the source's config (or none) is the SQLSTATE[08006] this script exists
# to prevent. Asked before anything is written.
if [ "$ADOPT_SECRET_KEY" = true ] && [ ! -e "${PROJECT_DIR}/config/Globalvars_site.php" ]; then
    print_error "--adopt-secret-key needs this machine's own ${PROJECT_DIR}/config/Globalvars_site.php to"
    print_error "take the key into, and there is none. Install the site first; nothing was restored."
    exit 1
fi

# Lists the rules and requires NOPASSWD: ALL — an account holding one narrow
# NOPASSWD rule validates with -v and is then refused the real command; see
# backup_files.sh 1.1.2. Listing sends none of the mail an attempt would.
SUDO=""
if [ "$(id -u)" -ne 0 ]; then
    if command -v sudo >/dev/null 2>&1 && grep -Eq 'NOPASSWD:([[:space:]]*[A-Z]+:)*[[:space:]]*ALL([[:space:]]|$)' < <(sudo -n -l 2>/dev/null); then SUDO="sudo"; fi
fi

LIVE_PUBLIC_HTML="$(cd "${SCRIPT_DIR}/../../public_html" 2>/dev/null && pwd || true)"
RESTORE_GUARD="${SCRIPT_DIR}/../install_tools/_restore_guard.sh"
if [ ! -f "$RESTORE_GUARD" ]; then
    print_error "${RESTORE_GUARD}, which says what a restore may write and where, is missing. Nothing was restored."
    exit 1
fi
# shellcheck source=../install_tools/_restore_guard.sh
. "$RESTORE_GUARD"
if [ "$WITH_CODE" != true ] && restore_is_copy "$PROJECT_NAME"; then
    WITH_CODE=true
    print_info "This server is a copy being made of another site: the backup's code comes along"
fi

if [ "$FORCE" != true ]; then
    echo "About to restore ${PROJECT_DIR} from chain ${CHAIN_ID} at run ${RESTORE_SEQ}." >&2
    if [ "$WITH_CODE" = true ]; then
        echo "Files deleted since the full backup will be deleted here too." >&2
    else
        echo "Its database and uploaded files are replaced with the backup's. Its code stays." >&2
    fi
    read -p "Continue? (y/N): " -n 1 -r; echo >&2
    [[ $REPLY =~ ^[Yy]$ ]] || { print_info "Cancelled."; exit 0; }
fi

# One runner at a time: the host converger runs the plugin installers and
# site_housekeeping.sh against this tree when the release changes, and must
# never do it against a half-restored one. Held until this script exits.
# shellcheck source=host_runner_lock.sh
source "${SCRIPT_DIR}/host_runner_lock.sh"
hold_host_runner_lock "$(basename "$PROJECT_DIR")" "$PROJECT_DIR" || exit 1
# The converger also grows the data root as it fills; held off, it cannot.
keep_data_root_growing "${SCRIPT_DIR}/../install_tools"

mkdir -p "$PARENT"

# ── Unpacked and checked before anything is written ─────────────────────────
#
# The code, config/ and whatever else the site root holds are first unpacked in
# a folder nobody but this restore can write to (restore_stage_dir), and laid
# down from there further below. Not the web user's own folders
# (RESTORE_WEB_TOP): those are filled by the web user itself, below as well. An
# archive that cannot be unpacked, or a disk with no room for it, stops the
# restore here with nothing changed.
#
# On a host that refuses unsigned code the unpacked site is checked as well, by
# THIS machine's verifier, the tree this script runs from, with this machine's
# keys (_restore_guard.sh, specs/host_restrictions.md D5): no top-level entry a
# site's backup has no reason to carry, and code that is exactly what was
# shipped. What is checked is what is laid down.
#
# The entry of the site root itself is left out: its deletions are replayed
# below, and its mode, owner and times are the machine's (its installer made it,
# or the engine mounts it). An upgrade's own trees are the machine's on every
# host: an older whole-tree archive may carry them. So is config/backup-ledger,
# this machine's record of what IT uploaded. Each is named with its contents:
# an exclude without recursion matches one entry, not what is under it.
RESTORE_RESTRICTED=false

# What the site root held at a run, as "D name" for a folder and "Y name" or
# "N name" for anything else (an excluded folder among them), one per line: its
# own entry comes first in each archive. Nothing when it cannot be read to its end.
archive_root_listing() {  # ARCHIVE
    { ( openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 -in "$1" 2>/dev/null \
          | tar --list --incremental --verbose --verbose -zf - 2>/dev/null ) 3< "$KEY_FILE" || true; } \
      | awk -v root="${ARCHIVE_ROOT}/" 'found && /^$/ { printf "%s", names; exit } found && /^[YND] / { names = names $0 "\n" } !found && $NF == root { found = 1 }'
}

STAGE=""
KEEP_TMP=""
META_TMP=""
cleanup_restore() {
    trap '' HUP INT TERM   # a second stop must not end the way out half done
    restore_release_waiting "$PROJECT_DIR" || true
    [ -z "$STAGE" ] || ${SUDO} rm -rf "${STAGE:?}"
    [ -z "$KEEP_TMP" ] || rm -rf "${KEEP_TMP:?}"
    [ -z "$META_TMP" ] || rm -rf "${META_TMP:?}"
}
trap cleanup_restore EXIT
# A stop waits for the step under way: a tar that was left running would go on
# replacing the uploads while the way out puts the kept packages back in them.
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
if [ -n "$TARGET_DIR_OVERRIDE" ]; then
    STAGE="$(restore_stage_dir "" "$PARENT")" || STAGE=""
else
    STAGE="$(restore_stage_dir "$PROJECT_NAME" "$PARENT")" || STAGE=""
fi
if [ -z "$STAGE" ] || [ ! -d "$STAGE" ]; then
    STAGE=""
    print_error "There is no folder here to unpack the chain in that only this restore can write to; nothing was restored."
    exit 1
fi
STAGED="${STAGE}/${ARCHIVE_ROOT}"
STAGE_EXCLUDES=(--anchored --no-recursion --exclude="${ARCHIVE_ROOT}" --exclude="${ARCHIVE_ROOT}/public_html_*")
for name in deploy upgrades upgrade_archives config/backup-ledger "${RESTORE_WEB_TOP[@]}"; do
    STAGE_EXCLUDES+=(--exclude="${ARCHIVE_ROOT}/${name}" --exclude="${ARCHIVE_ROOT}/${name}/*")
done

print_info "Unpacking the chain beside the site, before anything in it is replaced"
STAGE_OK=true
mkdir -p "$STAGED"
LISTINGS=()
for archive in "${FILES_ARCHIVES[@]}"; do
    LISTINGS+=("$(archive_root_listing "$archive")")
    if [ -z "${LISTINGS[-1]}" ]; then
        print_error "What $(basename "$archive") holds cannot be read; nothing was restored."
        exit 1
    fi
    ( set -o pipefail
      openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 -in "$archive" 2>/dev/null \
        | ${SUDO} tar --incremental --warning=no-timestamp -xzf - -C "$STAGE" "${STAGE_EXCLUDES[@]}" \
    ) 3< "$KEY_FILE" || STAGE_OK=false
done

# The newest run's listing of the site root says what is there at that run. tar
# would remove the rest by itself, but at the site root that includes what is
# the machine's and never the site's: the site container engine mounts a volume
# at each of the site's top-level directories, and one the source never had (an
# own server has no deploy/) cannot be removed, which stopped the whole restore
# as busy (B107); and an upgrade's trees, which no restore takes.
ROOT_NAMES="$(sed 's/^..//' <<< "${LISTINGS[-1]}")"
if [ -z "$ROOT_NAMES" ]; then
    print_error "The newest archive's list of the site could not be read; nothing was restored."
    exit 1
fi

# Is this name at the site root of that run? Compared here, with no other
# program: whatever stops one half-way would read as 'not listed', and delete. A
# name with a line break in it is listed by its first line (held in a variable:
# written into the pattern, an empty first line matches nothing).
listed_at_root() {  # NAME
    local listed_as="${1%%$'\n'*}"
    case $'\n'"$ROOT_NAMES"$'\n' in *$'\n'"$listed_as"$'\n'*) return 0 ;; esac
    return 1
}
while IFS= read -r -d '' entry; do
    listed_at_root "${entry##*/}" || ${SUDO} rm -rf -- "${entry:?}"
done < <(find "$STAGED" -mindepth 1 -maxdepth 1 -print0)
for archive in ${CODE_ARCHIVES[@]+"${CODE_ARCHIVES[@]}"}; do
    ( set -o pipefail
      openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 -in "$archive" 2>/dev/null \
        | ${SUDO} tar --incremental --warning=no-timestamp -xzf - -C "$STAGED" \
    ) 3< "$KEY_FILE" || STAGE_OK=false
done
if [ "$STAGE_OK" != true ]; then
    print_error "The chain could not be unpacked; nothing was restored. Is there room on the disk of ${STAGE%/*}?"
    exit 1
fi
if ! restore_guard_strip "$STAGED"; then
    print_error "The unpacked chain could not be checked; nothing was restored."
    exit 1
fi
if [ "$WITH_CODE" != true ]; then
    # Nothing of the unpacked site is laid down: it is read for the plugins and
    # themes that are the owner's own, by this server's code.
    if ! restore_data_only_ready "$STAGED" "$PROJECT_DIR"; then
        print_error "Nothing was restored."
        exit 1
    fi
    if ! restore_judge_packages "$STAGED" "$PROJECT_DIR"; then
        print_error "The backup's plugins and themes could not be read; nothing was restored."
        exit 1
    fi
elif restore_guard_restricted "$LIVE_PUBLIC_HTML"; then
    RESTORE_RESTRICTED=true
    if ! restore_guard_check "$STAGED" "$LIVE_PUBLIC_HTML"; then
        print_error "Refused: this host runs only signed code (see above)."
        exit 1
    fi
    print_info "This host runs only signed code: the chain's code is what was shipped"
fi

# ── The database's dump is read before anything is replaced ─────────────────
#
# The files go back first and the database after them, so a dump the engine
# refuses (one cut short, or one that holds more than a backup's tables and
# rows) would be found with the new files already in place over the old
# database. It is read once here, with nothing touched.
if [ "$SKIP_DATABASE" = false ] && [ -n "$DB_ARCHIVE" ] && [ -f "${SCRIPT_DIR}/restore_database.sh" ]; then
    print_info "Reading the database dump before anything is replaced"
    if ! DUMP_SAID="$(bash "${SCRIPT_DIR}/restore_database.sh" --check "$DB_ARCHIVE" --non-interactive --key-file "$KEY_FILE")"; then
        printf '%s\n' "$DUMP_SAID"
        print_error "The database in this chain cannot be restored (above). Nothing was restored."
        print_error "To bring back the files alone, run this again with --skip-database."
        exit 1
    fi
fi

KEEP_TMP=$(mktemp -d)

# A failure once something has been replaced.
stop_part_restored() {
    print_error "$1"
    print_error "This machine's own files in ${PROJECT_DIR}/config were not touched: the site keeps its database password and keys."
    print_error "The tree is part-restored; re-run from the start once the cause is fixed."
    exit 1
}

# The steps after the files (the database, the reconcile) are this release's, so
# they run with this release's tools, never the ones the chain puts back beside
# this script: an older run brings back older tools, which do not know what this
# release asks of them. One refused --restored-run after the files were already
# restored (B23).
TOOLS_TMP="${KEEP_TMP}/tools"
mkdir -p "${TOOLS_TMP}/sysadmin_tools" "${TOOLS_TMP}/install_tools"
if ! cp -a "${SCRIPT_DIR}/." "${TOOLS_TMP}/sysadmin_tools/" \
   || ! cp -a "${SCRIPT_DIR}/../install_tools/"*.sh "${SCRIPT_DIR}/../install_tools/"*.conf "${TOOLS_TMP}/install_tools/"; then
    print_error "Could not take a copy of this release's restore tools before extraction. Nothing was restored."
    exit 1
fi
# The PHP and perl helpers too, where this release has them: _config_value.php is how the
# engine reads the site's config to hand the restored database to the site's own
# role (mail_access_hardening WP4). A tree without them (an older release's
# tools) is not a failure here; the engine then reads the config with sed.
for _php_tool in "${SCRIPT_DIR}/../install_tools/"*.php "${SCRIPT_DIR}/../install_tools/"*.pl; do
    [ -f "$_php_tool" ] && cp -a "$_php_tool" "${TOOLS_TMP}/install_tools/"
done

# ── Keep what belongs to this machine ───────────────────────────────────────
#
# Every file in MACHINE_CONFIG_FILES (_restore_guard.sh) that this machine has
# stays as it is, and the chain's is dropped: its config holds the database
# password for the PostgreSQL on THIS box and the secret_box_key that every
# secret at rest was encrypted with, and others decide what it trusts. One this
# machine has none of comes from the chain (a machine rebuilt from its own
# backup gets its keys back), except a trust file on a host that refuses
# unsigned code, where the machine supplies it.
#
# config/backup-ledger stays too: this machine's record of what IT uploaded is
# the only correct one, and every later restore checks its archives against it.
CONFIG_KEEP=(backup-ledger)
KEPT_FILES=()
# The chain's copy of the site config, before it is dropped: --adopt-secret-key
# reads one value out of it below. In KEEP_TMP (this user's, 0700), because it
# holds the source machine's database password too and nothing else of it is kept.
CHAIN_CONFIG=""
if [ "$ADOPT_SECRET_KEY" = true ] && ${SUDO} test -f "${STAGED}/config/Globalvars_site.php"; then
    CHAIN_CONFIG="${KEEP_TMP}/chain_Globalvars_site.php"
    ( umask 077; ${SUDO} cat "${STAGED}/config/Globalvars_site.php" > "$CHAIN_CONFIG" ) || CHAIN_CONFIG=""
fi
# Without the backup's code none of config/ is laid down at all.
for rel in "${MACHINE_CONFIG_FILES[@]}"; do
    [ "$WITH_CODE" = true ] || break
    if ${SUDO} test -f "${PROJECT_DIR}/${rel}"; then
        KEPT_FILES+=("$rel")
        CONFIG_KEEP+=("${rel#config/}")
    elif [ "$RESTORE_RESTRICTED" = true ] && restore_guard_trust_file "$rel"; then
        ${SUDO} test ! -e "${STAGED}/${rel}" || print_info "Leaving out the chain's ${rel}: on this host the machine supplies it"
    else
        continue
    fi
    if ! ${SUDO} rm -rf -- "${STAGED:?}/${rel}"; then
        print_error "The chain's ${rel} could not be dropped from what is restored. Nothing was restored."
        exit 1
    fi
done
if [ "${#KEPT_FILES[@]}" -gt 0 ]; then
    print_info "Keeping this machine's own ${KEPT_FILES[*]}"
fi

# ── Apply ───────────────────────────────────────────────────────────────────
#
# First the web user's folders, from each archive in order, unpacked by the web
# user itself (restore_as_web). --incremental on extraction is what replays
# deletions: each archive carries its directories' full listings, and tar
# removes anything present locally that the listing does not mention. Without it
# a restore only ever adds, so a file deleted a month ago comes back from the
# dead. Only the folders this archive holds are asked for: one made in the
# middle of the chain is not in the archives before it, and asking for it there
# would be an error. An archive may hold a link at one run and files below the
# same name at the next: tar 1.35 (Ubuntu 26.04) follows no such link while it
# unpacks, and on a tar that did, the web user is all this step could write as.
${SUDO} mkdir -p "$PROJECT_DIR"
if ! restore_web_user "$PROJECT_DIR"; then
    print_error "The web user (www-data), who fills the site's uploads, cannot be asked to run anything here. Nothing was restored."
    exit 1
fi
WEB_TOP=("${RESTORE_WEB_TOP[@]}")
if [ "$WITH_CODE" != true ]; then
    WEB_TOP=("${RESTORE_DATA_TOP[@]}")
    if ! restore_hold_waiting "$PROJECT_DIR" "$(dirname "$STAGE")"; then
        print_error "The plugins and themes an earlier restore kept here could not be set aside. Nothing was restored."
        exit 1
    fi
fi
i=0
for archive in "${FILES_ARCHIVES[@]}"; do
    i=$((i+1))
    print_info "Applying $(basename "$archive") ($i/${#FILES_ARCHIVES[@]})"
    WEB_HERE=()
    for name in "${WEB_TOP[@]}"; do
        case $'\n'"${LISTINGS[i-1]}"$'\n' in *$'\n'"D ${name}"$'\n'*) WEB_HERE+=("$name") ;; esac
    done
    [ "${#WEB_HERE[@]}" -gt 0 ] || continue
    restore_web_folders "$PROJECT_DIR" "${WEB_HERE[@]}" \
        || stop_part_restored "Could not make ready ${PROJECT_DIR}/${WEB_HERE[0]}."
    STATUS=0
    ( set -o pipefail
      openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 -in "$archive" 2>/dev/null \
        | { cd "$PARENT" && restore_as_web tar --incremental --warning=no-timestamp -xzf - "${WEB_HERE[@]/#/${ARCHIVE_ROOT}/}"; } \
    ) 3< "$KEY_FILE" || STATUS=$?
    if [ "$STATUS" -ne 0 ]; then
        stop_part_restored "Failed applying $(basename "$archive") (exit ${STATUS})."
    fi
done

if [ "$WITH_CODE" = true ]; then
    # Then the site root's deletions, from the newest run's listing of it: what it
    # does not name goes, but for what is the machine's (a mount, an upgrade's
    # trees, config/, whose own deletions come with it below).
    while IFS= read -r -d '' entry; do
        name="${entry##*/}"
        listed_at_root "$name" && continue
        case "$name" in deploy|upgrades|upgrade_archives|public_html_*|config) continue ;; esac
        if command -v mountpoint >/dev/null 2>&1; then
            mountpoint -q "$entry" 2>/dev/null && continue
        elif awk -v p="$entry" '$5 == p { found = 1 } END { exit !found }' /proc/self/mountinfo 2>/dev/null; then
            continue
        fi
        ${SUDO} rm -rf -- "${entry:?}"
    done < <(${SUDO} find "$PROJECT_DIR" -mindepth 1 -maxdepth 1 -print0)

    # Last the unpacked rest, each entry in the place of this machine's.
    while IFS= read -r -d '' entry; do
        name="${entry##*/}"
        KEEP_HERE=()
        [ "$name" != "config" ] || KEEP_HERE=("${CONFIG_KEEP[@]}")
        restore_lay_down "$entry" "${PROJECT_DIR}/${name}" ${KEEP_HERE[@]+"${KEEP_HERE[@]}"} \
            || stop_part_restored "Could not put ${name} in its place."
    done < <(find "$STAGED" -mindepth 1 -maxdepth 1 -print0)
else
    restore_return_waiting "$PROJECT_DIR" \
        || stop_part_restored "Could not put back the plugins and themes an earlier restore kept here."
    restore_keep_packages "$STAGED" "$PROJECT_DIR" \
        || stop_part_restored "Could not keep the backup's own plugins and themes."
    NOT_TAKEN="$(find "$STAGED" -mindepth 1 -maxdepth 1 ! -name public_html ! -name maintenance_scripts ! -name config ! -name 'RELEASE_MANIFEST*' -printf '%f ' | tr -c 'A-Za-z0-9._ -' '?')"
    print_info "This server's own code and config/ stay as they are"
    [ -z "$NOT_TAKEN" ] || print_info "Not restored, for a site's data is in no such place: ${NOT_TAKEN% }"
fi
${SUDO} rm -rf -- "${STAGE:?}"
STAGE=""
print_success "Files restored to ${PROJECT_DIR}"

# ── --adopt-secret-key ──────────────────────────────────────────────────────
#
# A copy onto new hardware: this machine keeps its own config and takes the
# source's secret_box_key into it, so every secret the source sealed opens here.
# One value, never the file: the database settings, the paths and
# deployment_environment are this machine's.
#
# The value is read out of the chain's copy by pattern, never by running it
# (it is PHP from another machine), checked to be the 32-byte key SecretBox
# requires, and written with var_export. The new file is linted before it
# replaces the old one, and keeps its owner and mode. The key is never printed.
if [ "$ADOPT_SECRET_KEY" = true ]; then
    CONFIG="${PROJECT_DIR}/config/Globalvars_site.php"
    SPLICED="${CONFIG}.adopt.$$"
    ADOPT_STATUS=""
    if [ -n "$CHAIN_CONFIG" ]; then
        ADOPT_STATUS=$(${SUDO} php -- "$CHAIN_CONFIG" "$CONFIG" "$SPLICED" 2>/dev/null <<'PHP'
<?php
[, $src, $dst, $out] = $argv;
$assign = '/^([ \t]*\$this->settings\[([\'"])secret_box_key\2\][ \t]*=[ \t]*)([\'"])([^\'"\n]*)\3[ \t]*;/m';
$chain = @file_get_contents($src);
$mine = @file_get_contents($dst);
if ($chain === false || $mine === false) { echo "UNREADABLE"; exit(0); }
// The last assignment is the one PHP would leave standing.
if (!preg_match_all($assign, $chain, $m) || $m[4] === array()) { echo "NOKEY"; exit(0); }
$key = end($m[4]);
$raw = base64_decode($key, true);
if ($raw === false || strlen($raw) !== 32) { echo "BADKEY"; exit(0); }
if (preg_match_all($assign, $mine, $t) && $t[4] !== array() && end($t[4]) === $key) { echo "SAME"; exit(0); }
$line = '$this->settings[\'secret_box_key\'] = ' . var_export($key, true) . ';';
$count = 0;
$new = preg_replace_callback($assign, function ($x) use ($line) { return $line; }, $mine, -1, $count);
if ($count === 0) {
	// Before a closing tag, where one exists: anything after it is page output.
	$block = "\n// Key for SecretBox (secrets at rest), taken from the site this is a copy of.\n" . $line . "\n";
	$at = strrpos($new, '?>');
	$new = $at === false ? rtrim($new, "\n") . "\n" . $block : substr($new, 0, $at) . $block . "\n" . substr($new, $at);
}
$old = umask(077);
$ok = file_put_contents($out, $new) === strlen($new);
umask($old);
if (!$ok) { @unlink($out); echo "UNWRITABLE"; exit(0); }
@chmod($out, fileperms($dst) & 0777);
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
	@chown($out, fileowner($dst));
	@chgrp($out, filegroup($dst));
}
echo "SPLICED";
PHP
        ) || ADOPT_STATUS="FAILED"
    else
        ADOPT_STATUS="NOCONFIG"
    fi

    case "$ADOPT_STATUS" in
        SAME)
            print_info "This machine's secret_box_key is already the chain's; nothing to adopt." ;;
        SPLICED)
            if ${SUDO} php -l "$SPLICED" >/dev/null 2>&1 && ${SUDO} mv -f "$SPLICED" "$CONFIG"; then
                print_success "Adopted the chain's secret_box_key into this machine's own config"
            else
                ${SUDO} rm -f "$SPLICED"
                print_error "The config with the chain's secret_box_key did not pass php -l; this machine's"
                print_error "own config is unchanged, so what the source sealed will not open here."
                exit 1
            fi ;;
        *)
            ${SUDO} rm -f "$SPLICED" 2>/dev/null
            case "$ADOPT_STATUS" in
                NOCONFIG) why="the chain carries no config/Globalvars_site.php" ;;
                NOKEY)    why="the chain's config names no secret_box_key" ;;
                BADKEY)   why="the chain's secret_box_key is not 32 base64-encoded bytes" ;;
                *)        why="the configs could not be read or written (${ADOPT_STATUS:-no answer})" ;;
            esac
            print_error "Could not adopt the chain's secret_box_key: ${why}."
            print_error "The files are restored with this machine's own config and key, under which the"
            print_error "source's sealed secrets do not open; the database is not restored."
            exit 1 ;;
    esac
fi

# The meta artifact holds shape.json and the captured virtualhost. Neither is
# installed: it is unpacked so the reconcile step can say what shape this backup
# came off, and keep a differing virtualhost beside the live one for review.
META_TMP=""
DATABASE_LOADED=false
if [ -n "$META_ARCHIVE" ]; then
    META_TMP=$(mktemp -d)
    ( set -o pipefail
      openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 -in "$META_ARCHIVE" 2>/dev/null \
        | tar -xzf - -C "$META_TMP" ) 3< "$KEY_FILE" || true
fi

if [ "$SKIP_DATABASE" = false ] && [ -n "$DB_ARCHIVE" ]; then
    ENGINE="${TOOLS_TMP}/sysadmin_tools/restore_database.sh"
    if [ -f "$ENGINE" ]; then
        print_info "Restoring database from $(basename "$DB_ARCHIVE")"
        RUN_ARGS=()
        # The run this restores, so the database restore records it as finished (B19).
        IFS=: read -r run_level run_bytes run_at <<< "${RESTORE_RUN:-}"
        if [ -n "${run_at:-}" ] && [ "${run_at}" != "0" ]; then
            RUN_ARGS=(--restored-run "${CHAIN_ID}:${RESTORE_SEQ}:${run_level}:${run_bytes}:${run_at}")
        fi
        [ -n "$DB_USER" ] && RUN_ARGS+=(--db-user "$DB_USER")
        if bash "$ENGINE" "$PROJECT_NAME" "$DB_ARCHIVE" --non-interactive --key-file "$KEY_FILE" ${RUN_ARGS[@]+"${RUN_ARGS[@]}"}; then
            print_success "Database restored"
            DATABASE_LOADED=true
        else
            print_error "Database restore failed. The files are restored; the database is not."
            exit 1
        fi
    else
        print_warning "restore_database.sh is not among this release's tools; database not restored."
    fi
fi

# The restored data meets this server's own code: what has to make way for a fork
# does, and the database is brought up to the code (restore_bring_up).
# One that fails stops neither step below: each can be run again on its own.
NOT_BROUGHT_UP=false
if [ "$WITH_CODE" != true ] && [ "$DATABASE_LOADED" = true ]; then
    print_info "Bringing the database up to this server's code"
    restore_bring_up "$PROJECT_NAME" "$PROJECT_DIR" || NOT_BROUGHT_UP=true
fi

# ── Offloaded files ─────────────────────────────────────────────────────────
#
# The archives carry no offloaded file: those are on the shelf under objects/,
# named by the run's index. Now that the database is back, the site's
# own restore_objects.php puts them where the site expects them — only the
# ones the file store cannot serve, unless --objects-mode all. It runs as the web
# user, whose folders it fills: it is the site's own code, and what
# lands there is the web user's and not root's. A failure here does not stop the
# reconcile below: a site that disagrees with its machine is broken in ways
# nobody would trace to a missing photo, and this step can be run again on its
# own.
OBJECTS_FAILED=false
if [ -n "$OBJECTS_DIR" ]; then
    INDEX_NAME="objects-$(printf '%04d' "$RESTORE_SEQ").json.gz"
    INDEX_FILE="${ARTIFACT_DIR}/${INDEX_NAME}"
    OBJECTS_ENGINE="${PROJECT_DIR}/public_html/utils/restore_objects.php"
    RUN_AS=()
    if id -u www-data >/dev/null 2>&1; then
        if [ "$(id -u)" -eq 0 ]; then RUN_AS=(runuser -u www-data --)
        elif [ -n "$SUDO" ]; then RUN_AS=(sudo -n -u www-data --)
        fi
    fi
    RUN_IT="${RUN_AS[*]-}${RUN_AS[*]:+ }php"
    # What this process was started with is not the web user's to read either.
    if [ ${#RUN_AS[@]} -gt 0 ]; then RUN_AS=(env -i "PATH=$PATH" "${RUN_AS[@]}"); fi
    if [ ! -f "$INDEX_FILE" ]; then
        print_warning "Run ${RESTORE_SEQ} carries no offloaded-files index (${INDEX_NAME} is not in ${ARTIFACT_DIR}),"
        print_warning "so there is nothing to bring home from ${OBJECTS_DIR}."
    elif [ ! -f "$OBJECTS_ENGINE" ]; then
        print_error "The site has no utils/restore_objects.php, so its offloaded files cannot be brought home here."
        print_error "Once the site is upgraded, run: ${RUN_IT} public_html/utils/restore_objects.php --index ${INDEX_FILE} --objects ${OBJECTS_DIR} --mode ${OBJECTS_MODE}"
        OBJECTS_FAILED=true
    else
        OBJECTS_ARGS=(--index "$INDEX_FILE" --objects "$OBJECTS_DIR" --mode "$OBJECTS_MODE")
        READABLE=(-r "$INDEX_FILE" -a -r "$OBJECTS_DIR" -a -x "$OBJECTS_DIR")
        for ek in ${EPOCH_KEYS[@]+"${EPOCH_KEYS[@]}"}; do
            OBJECTS_ARGS+=(--epoch-key "$ek")
            READABLE+=(-a -r "${ek#*=}")
        done
        # The tree and the index were downloaded by whoever is running this,
        # often root with a private umask; the engine runs as the web user and
        # has to be able to read them, or it refuses the request by a message
        # that looks like a missing file.
        if [ ${#RUN_AS[@]} -gt 0 ] && ! "${RUN_AS[@]}" test "${READABLE[@]}" 9>&- 8>&-; then
            print_error "The offloaded files at ${OBJECTS_DIR} (or the index ${INDEX_FILE}, or a key given with --epoch-key)"
            print_error "are not readable by the web user (www-data), who runs this step. Make them readable, then run:"
            print_error "  ${RUN_IT} ${OBJECTS_ENGINE} --index ${INDEX_FILE} --objects ${OBJECTS_DIR} --mode ${OBJECTS_MODE}"
            OBJECTS_FAILED=true
        else
        print_info "Bringing offloaded files home from ${OBJECTS_DIR} (${OBJECTS_MODE})"
        # The engine is never handed the host runner lock this restore holds on
        # 9, nor the pipe on 8.
        if ${RUN_AS[@]+"${RUN_AS[@]}"} php "$OBJECTS_ENGINE" "${OBJECTS_ARGS[@]}" 9>&- 8>&-; then
            print_success "Offloaded files brought home"
        else
            print_error "Not every offloaded file came home; see the RESTORE_OBJECTS_ lines above."
            print_error "Run it again once the cause is fixed:"
            print_error "  ${RUN_IT} ${OBJECTS_ENGINE} --index ${INDEX_FILE} --objects ${OBJECTS_DIR} --mode ${OBJECTS_MODE}"
            OBJECTS_FAILED=true
        fi
        fi
    fi
fi

# ── Reconcile to this machine ───────────────────────────────────────────────
#
# Same step the archive path runs, for the same reason: the chain came off a
# machine that is not necessarily this one, and a site that disagrees with the
# machine under it fails in ways that look like anything but a bad restore.
#
# Skipped for a --target-dir rehearsal, which is deliberately not a live site.
if [ "$SKIP_RECONCILE" = true ] || [ -n "$TARGET_DIR_OVERRIDE" ]; then
    print_info "Not reconciling (restored to ${PROJECT_DIR} as files only)."
else
    RECONCILE="${TOOLS_TMP}/sysadmin_tools/reconcile_site.sh"
    if [ ! -f "$RECONCILE" ]; then
        print_error "reconcile_site.sh is not among this release's tools — the restored site would be left"
        print_error "pointing at the source machine's domain, shape and serving config."
        exit 1
    fi

    USE_DOMAIN="$DOMAIN"
    if [ -z "$USE_DOMAIN" ]; then
        USE_DOMAIN=$(${SUDO} sed -n "s/^[[:space:]]*\$this->settings\['webDir'\][[:space:]]*=[[:space:]]*'\([^']*\)'.*/\1/p" \
            "${PROJECT_DIR}/config/Globalvars_site.php" 2>/dev/null | head -1)
        if [ -z "$USE_DOMAIN" ]; then
            print_error "No --domain was given and this machine's config names none."
            exit 1
        fi
        print_info "No --domain given; keeping this machine's own domain: ${USE_DOMAIN}"
    fi

    RECONCILE_ARGS=("$PROJECT_NAME" --domain "$USE_DOMAIN")
    [ -n "$META_TMP" ] && RECONCILE_ARGS+=(--backup-meta "$META_TMP")
    [ "$SKIP_SSL" = true ] && RECONCILE_ARGS+=(--skip-ssl)

    print_info "Reconciling the restored site to this machine..."
    if ! ${SUDO} bash "$RECONCILE" "${RECONCILE_ARGS[@]}"; then
        print_error "Reconciliation failed. The files and database are restored, but the site does"
        print_error "not yet agree with this machine — see the RECONCILE_ lines above."
        exit 1
    fi
fi

echo "=========================================" >&2
if [ "$NOT_BROUGHT_UP" = true ]; then
    print_error "Files and database restored from chain ${CHAIN_ID} at run ${RESTORE_SEQ}, but the site is not brought up on them: run the finish_restore.sh command above."
    exit 1
fi
if [ "$OBJECTS_FAILED" = true ]; then
    print_error "Files and database restored from chain ${CHAIN_ID} at run ${RESTORE_SEQ}, but its offloaded files are not all home (see above)."
    exit 1
fi
print_success "RESTORE COMPLETE — chain ${CHAIN_ID} at run ${RESTORE_SEQ}"
echo "RESTORE_OK"
exit 0
