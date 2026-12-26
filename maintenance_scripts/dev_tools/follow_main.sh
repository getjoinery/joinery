#!/usr/bin/env bash
# Keep a box's checkout of the site at GitHub's main: the box that publishes releases.
#
# Code is written and committed on localdev; `work NAME --commit` pushes it to
# GitHub. This brings each pushed commit to the box within a minute, so its site and
# the next publish run what was last committed. Nothing is ever edited on the box.
#
# Each run:
#   1. Fetches origin. Already at origin/main: done, silently.
#   2. Waits, silently, while a publish is building (it reads this tree). Refuses, and says
#      so, when the checkout has local edits or untracked files (someone edited the box), or
#      when main is not a fast-forward of HEAD, or when the site's database cannot be
#      asked (then nobody knows whether a publish is building; the log says why). What a publish that stopped part way left
#      (VERSION, the install SQL) is no edit: it is put back first, and said
#      (ReleaseCommit::putBackLeftovers()).
#   2a. Adds the pull's new tables and columns before the fast-forward, from a copy of the
#      new tree laid out in ~/.cache, the way a release's upgrade does
#      (DeploymentHelper::schemaAhead()). The site answers requests throughout, and the new
#      code's first ones find the columns they name. Failing costs only the head start.
#   3. Fast-forwards to origin/main.
#   3a. Holds the site's scheduled-task passes off from before the fast-forward until
#      update_database has run (the hold a test takes, tests/lib/harness.php): a pass in
#      between ran the new code against the old schema and read columns not there yet.
#   3b. Installs the libraries the lock file names (composer install --no-dev) whenever
#      public_html/composer.lock differs from the one last installed, the way a release's
#      upgrade does. Checked on every run, so a failed install is tried again next minute.
#   4. Runs update_database --upgrade when the checkout has moved, since the commit it last
#      ran at, over what it applies: a data class, a migration, a scheduled task's
#      declaration, or a declaration it seeds (settings.json, admin_menus.json,
#      permissions.json, a plugin.json). It asks that of the checkout, not of its own pull,
#      on every run: a publish that catches up with a commit pushed while it ran pulls for
#      itself, and this script then finds nothing to pull. One that failed is run again
#      after the next pull or library install, whatever that touched: it refuses while the
#      libraries do not match the lock file, and nothing else would ever run it again.
#   5. Clears what a plugin or theme left when main dropped it. A publish writes its
#      release files (RELEASE_MANIFEST, .sig, RELEASE_STATEMENT) into each plugin and
#      theme folder; git ignores them, so a pull that removes the plugin leaves the
#      folder holding just those, and the site goes on finding a plugin with no
#      plugin.json. A folder git tracks nothing in has those three removed, then any
#      folder left empty; anything else in it is named and kept. Checked every run
#      with one git call, so debris from before this step goes too.
#
# First, the agent source (joinery-agent) is brought to its own origin/main the
# same way, steps 1 to 3: a publish builds the agent it bundles from that
# checkout, so one left behind ships an old agent in every release. A refusal
# there is said and does not stop the site's own pull.
#
# A run that changes nothing prints nothing, so it can run every minute.
#
# Cron (the account that owns the checkout, no sudo needed), with SITE the site's folder:
#   * * * * * SITE/maintenance_scripts/dev_tools/follow_main.sh >> SITE/logs/follow_main.log 2>&1
#
# @version 1.14 - nothing moves while the site's database cannot be asked, and the log says why: the script ended
#               with only 'Broken pipe' for an account that could not read the site's config (a test server, 12-26)
# @version 1.13 - puts back what a stopped publish left: 0.8.811's first publish failed with VERSION written
#               (build, 12-26), and the box would have taken no commit after it, the fix included
# @version 1.12 - new tables and columns are added before the fast-forward: an agent's check-in between it and
#               update_database failed on a column not there yet (mgn_agent_left_unasked, build, 12-20)
# @version 1.11 - the checkout is the one this script sits in and the database is named after it: the path
#               and database name of dev's site were written in, so no other box could run it
# @version 1.10 - a scratch clone (FOLLOW_MAIN_REPO) no longer asks this box whether a publish is building, nor
#               holds its scheduled-task passes: any command line on the box naming the publish script
#               stopped the test's pull (a wide gate, 12-13). FOLLOW_MAIN_PUBLISH_BUILDING names its stand-in.
# @version 1.9 - clears the release files a publish left in a plugin or theme folder main dropped (step 5);
#               vendorprobe's folder outlived its removal (4ff27c7fd) and every run on dev warned of it
# @version 1.8 - postgres over the socket, not -h localhost: the developer's account signs in by the joinery_admin map (specs/postgres_superuser_peer_auth.md); ~/.pgpass answers the socket too until then
# @version 1.8 - the site's database is asked as the site's own user (_site_db.sh), never as postgres
# @version 1.7 - update_database is owed by where the checkout is, not by what this run pulled: the commit
#               it last ran at is kept, and every run compares. A publish caught up with a commit pushed
#               mid-publish (c5d95d22d, 11-23) by pulling it itself, so no run here ever saw it arrive
#               and dev ran 20 hours without its new columns. Plugin migrations and task declarations count.
# @version 1.6 - installs the lock file's libraries when it changes, and runs a failed update_database
#               again after the next pull or install. dev's vendor/ had not moved since 10-14, and once the
#               lock moved past it (guzzle 7.17.0) every update_database refused (11-22).
# @version 1.5 - scheduled-task passes are held off across the fast-forward and update_database;
#               a pass in that window warned on every new column (cvp_domain_renew_quote, 11-16)
# @version 1.4 - update_database runs with --upgrade, the way a release's upgrade runs it. Run plain,
#               it created no declared index and fixed no column type, so dev's schema drifted
#               from every node that upgrades.
# @version 1.3 - psql -w: the publish check never waits at a password prompt. Follows the agent source too (/home/user1/joinery-agent, the checkout a publish builds the
#               agent from), under the same rules. Only the main repo was pulled, so every release from
#               1.96.0 on bundled agent 1.96.0: 1.97.0 to 1.100.0 never shipped.
# @version 1.2 - A difference in a file's mode alone is not a local edit: the host converger, not a
#               person, sets every mode in the tree (.sh 755, the rest 644). Scripts git recorded at
#               644 read as edited after every converge, and every pull was refused from 10-31.
# @version 1.1 - Pulls under umask 022. user1's umask on dev is 0002, so every file a
#               fast-forward rewrote came out group-writable, and the host converger,
#               which runs installers as root, refuses one writable by anyone but its
#               owner: host_housekeeping.sh at 775 stopped every run (installer-refused).
# @version 1.0
set -u
umask 022   # see 1.1: the converger runs this tree's installers as root

# The checkout this script sits in, so it serves whichever box holds a checkout.
HERE="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)"
REPO="${FOLLOW_MAIN_REPO:-${HERE%/maintenance_scripts/dev_tools}}"   # override only to try it on a scratch clone
# This box's own site is asked as its own database user, the one its config names.
# shellcheck source=../install_tools/_site_db.sh
. "$HERE/../install_tools/_site_db.sh"
site_db() { site_psql "$REPO/config/Globalvars_site.php" "$@"; }
# The agent source. A scratch REPO never reaches the real agent checkout: with
# FOLLOW_MAIN_REPO set, the agent is followed only where FOLLOW_MAIN_AGENT_REPO
# names a scratch one too.
if [ -n "${FOLLOW_MAIN_REPO:-}" ]; then
    AGENT_REPO="${FOLLOW_MAIN_AGENT_REPO:-}"
else
    AGENT_REPO="${FOLLOW_MAIN_AGENT_REPO:-/home/user1/joinery-agent}"
fi
BRANCH="main"
LOCK="${HOME}/.cache/follow_main.lock"
COMPOSER="${FOLLOW_MAIN_COMPOSER:-composer}"   # override only in the scratch-clone test
UPDATE_DB_LOG="${HOME}/.cache/follow_main.update_database.log"
UPDATE_DB_PENDING="${HOME}/.cache/follow_main.update_database.pending"   # the last one failed
VENDOR_STAMP="${HOME}/.cache/follow_main.composer_lock"   # the lock file last installed (its hash)
DB_STAMP="${HOME}/.cache/follow_main.update_database.commit"   # the commit update_database last answered for
# What update_database applies: a commit touching none of these owes no run.
DB_PATHS='^public_html/((plugins/[^/]+/)?data/.*_class\.php|(plugins/[^/]+/)?migrations/|(plugins/[^/]+/)?tasks/[^/]+\.json$|settings\.json$|admin_menus\.json$|permissions\.json$|plugins/[^/]+/plugin\.json$)'

say() { echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) follow_main: $*"; }

mkdir -p "$(dirname "$LOCK")"
exec 9> "$LOCK"
flock -n 9 || exit 0   # the previous minute's run is still going

# A publish reads both checkouts; while one is building neither moves.
publish_building() {
    # A scratch clone (FOLLOW_MAIN_REPO) is no part of this box's publish: it is
    # building only while the file its caller names exists.
    if [ -n "${FOLLOW_MAIN_REPO:-}" ]; then
        [ -n "${FOLLOW_MAIN_PUBLISH_BUILDING:-}" ] && [ -e "$FOLLOW_MAIN_PUBLISH_BUILDING" ]
        return
    fi
    local building
    building="$(site_db -Atc "SELECT count(*) FROM mjb_management_jobs
        WHERE mjb_job_type = 'publish_upgrade' AND mjb_status IN ('queued', 'pending', 'running')
        AND mjb_create_time > now() - interval '3 hours'" 2>/dev/null)"
    [ "${building:-0}" != "0" ] || pgrep -f 'publish_upgrade\.php' >/dev/null 2>&1
}

# Why the site's database cannot be asked, in words, and success; failure when it
# answers. Unasked, nobody knows whether a publish is building, the scheduled
# tasks cannot be held and update_database cannot run, so nothing moves.
database_silent() {
    [ -z "${FOLLOW_MAIN_REPO:-}" ] || return 1   # a scratch clone has no database
    local config="$REPO/config/Globalvars_site.php" said
    if [ ! -r "$config" ]; then
        echo "$(id -un) cannot read $config, which names the site's database"
        return 0
    fi
    said="$(site_db -Atqc 'SELECT 1' 2>&1)"
    case $? in
        0) return 1 ;;
        3) echo "$config names no database and user to sign in as, or php or psql is missing"   # site_psql asked nothing
           return 0 ;;
    esac
    echo "the site's database does not answer${said:+ ($(tail -1 <<<"$said" | cut -c1-200))}"
}

# The agent source, to its origin/main: fetch, refuse local edits or a
# non-fast-forward, fast-forward. Its own subshell, so nothing it does can stop
# the site's pull below.
follow_agent() {
    [ -n "$AGENT_REPO" ] && [ -d "$AGENT_REPO/.git" ] || return 0
    (
        cd "$AGENT_REPO" || exit 0
        git fetch -q origin "$BRANCH" 2>/dev/null || { say "agent: fetch failed"; exit 1; }
        a_old="$(git rev-parse HEAD)"
        a_new="$(git rev-parse "origin/${BRANCH}")"
        [ "$a_old" = "$a_new" ] && exit 0
        if why="$(database_silent)"; then
            say "agent: NOT pulled $(git rev-parse --short "$a_new"): $why"
            exit 1
        fi
        if [ -n "$(git -c core.fileMode=false status --porcelain)" ]; then
            say "agent: NOT pulled $(git rev-parse --short "$a_new"): the checkout has local changes"
            exit 1
        fi
        if ! git merge-base --is-ancestor "$a_old" "$a_new"; then
            say "agent: NOT pulled $(git rev-parse --short "$a_new"): origin/${BRANCH} is not a fast-forward of $(git rev-parse --short "$a_old")"
            exit 1
        fi
        publish_building && exit 0
        if git -c core.fileMode=false merge -q --ff-only "$a_new" 2>&1; then
            say "agent: at $(git log -1 --format='%h %s' "$a_new") (was $(git rev-parse --short "$a_old"))"
        else
            say "agent: fast-forward to $(git rev-parse --short "$a_new") failed"
        fi
    ) || true
}
follow_agent

# The libraries the lock file names, installed when it differs from the one
# installed last. Returns 0 when it installed, 1 when there was nothing to do,
# 2 when the install failed (said; the next run tries again).
sync_vendor() {
    local lock="$REPO/public_html/composer.lock" want have
    [ -f "$lock" ] || return 1
    want="$(sha256sum "$lock" | cut -d' ' -f1)"
    have="$(cat "$VENDOR_STAMP" 2>/dev/null)"
    [ "$want" = "$have" ] && return 1
    # No install recorded yet: whatever update_database last did may have been
    # refused over the libraries, so it runs once they are in.
    [ -z "$have" ] && touch "$UPDATE_DB_PENDING"
    if (cd "$REPO/public_html" && "$COMPOSER" install --no-dev --no-interaction --no-progress -q) \
            > "${HOME}/.cache/follow_main.composer.log" 2>&1; then
        printf '%s\n' "$want" > "$VENDOR_STAMP"
        say "libraries installed from composer.lock (log: ~/.cache/follow_main.composer.log)"
        return 0
    fi
    say "composer install FAILED (log: ~/.cache/follow_main.composer.log)"
    return 2
}

# update_database --upgrade, as a release's upgrade runs it: without --upgrade
# declared indexes are never created and column type changes are only warned
# about. It reports a failed step as '#Failed: N' and may still exit 0.
run_update_database() {
    # Answered for this commit either way: a failure is retried through
    # UPDATE_DB_PENDING, not by every minute's run.
    git -C "$REPO" rev-parse HEAD > "$DB_STAMP" 2>/dev/null
    if ${FOLLOW_MAIN_UPDATE_DB:-php "$REPO/public_html/utils/update_database.php"} --upgrade > "$UPDATE_DB_LOG" 2>&1 \
       && ! grep -q -E '#Failed: [1-9]' "$UPDATE_DB_LOG"; then
        rm -f "$UPDATE_DB_PENDING"
        say "update_database ran (log: ~/.cache/follow_main.update_database.log)"
        return 0
    fi
    touch "$UPDATE_DB_PENDING"
    say "update_database FAILED (log: ~/.cache/follow_main.update_database.log)"
    return 1
}

cd "$REPO" || { say "no checkout at $REPO"; exit 1; }

# Step 5: a plugin or theme folder git tracks nothing in, still holding the
# release files a publish wrote there. Only those three files and the folders
# they leave empty are removed; a folder holding anything else is kept and named.
# Never while a publish is building: it is writing those files.
RELEASE_FILES='RELEASE_MANIFEST RELEASE_MANIFEST.sig RELEASE_STATEMENT'
clear_dropped_folders() {
    local tracked dir name f found left
    tracked="$(git ls-files -- public_html/plugins public_html/theme | cut -d/ -f1-3 | sort -u)"
    for dir in "$REPO"/public_html/plugins/*/ "$REPO"/public_html/theme/*/; do
        dir="${dir%/}"
        [ -d "$dir" ] && [ ! -L "$dir" ] || continue
        name="${dir#"$REPO"/}"
        grep -qxF -- "$name" <<<"$tracked" && continue
        found=0
        for f in $RELEASE_FILES; do [ -f "$dir/$f" ] && found=1; done
        [ "$found" = 1 ] || continue
        publish_building && return 0
        for f in $RELEASE_FILES; do rm -f -- "$dir/$f"; done
        find "$dir" -depth -type d -empty -delete 2>/dev/null
        if [ -d "$dir" ]; then
            left="$(ls -A "$dir" | head -5 | tr '\n' ' ')"
            say "$name is no longer in main: removed its release files; kept the folder, which still holds ${left% }"
        else
            say "$name is no longer in main: removed the release files it left and its empty folder"
        fi
    done
}
clear_dropped_folders

# Does the checkout owe an update_database run? It does when a file update_database
# applies differs between the commit it last answered for and HEAD, however HEAD
# got there. A move that touched none of them is recorded and owes nothing.
[ -s "$DB_STAMP" ] || git rev-parse HEAD > "$DB_STAMP"   # first run here: start counting from now
schema_owed() {
    local head stamp
    head="$(git rev-parse HEAD)"
    stamp="$(cat "$DB_STAMP" 2>/dev/null)"
    [ "$stamp" = "$head" ] && return 1
    # A commit this checkout does not hold cannot be compared: run it.
    git cat-file -e "${stamp}^{commit}" 2>/dev/null || return 0
    git diff --name-only "$stamp" "$head" | grep -q -E "$DB_PATHS" && return 0
    printf '%s\n' "$head" > "$DB_STAMP"
    return 1
}

# Hold scheduled-task passes until the schema matches the code. A psql session
# beside this script takes the hold lock a test takes, then waits (at most 90 s)
# for a pass already under way to finish; the hold ends when this script exits
# and the session's input closes. Not getting it only means running unheld.
hold_task_passes() {
    [ -z "${FOLLOW_MAIN_REPO:-}" ] || return 0   # a scratch clone holds nothing of this box's
    # No limit on a statement: the lock below waits on its own.
    local line ask answer
    coproc TASK_HOLD { SITE_PSQL_SECONDS=0 site_db -Atq 2>/dev/null; }
    ask="${TASK_HOLD[1]:-}" answer="${TASK_HOLD[0]:-}"
    # A psql that ended already closes the pipe, and writing into it would end this script.
    trap '' PIPE
    [ -n "$ask" ] && [ -n "$answer" ] && printf '%s\n' "SELECT pg_advisory_lock_shared(hashtext('scheduled_tasks'), hashtext('test_hold'));" \
        "SET lock_timeout = '90s';" \
        "SELECT pg_advisory_lock(hashtext('scheduled_tasks'), hashtext('pass'));" \
        "SELECT pg_advisory_unlock(hashtext('scheduled_tasks'), hashtext('pass'));" \
        "SELECT 'held';" 2>/dev/null >&"$ask"
    trap - PIPE
    while read -r -t 100 -u "$answer" line; do
        [ "$line" = "held" ] && return 0
    done 2>/dev/null
    say "scheduled-task passes NOT held for this run"
    return 1
}

# Add what the pull declares and this site's database does not have, while the old
# code still serves (step 2a). A scratch clone has only the stand-in its caller names.
schema_ahead() {
    git diff --name-only "$old" "$new" | grep -q -E "$DB_PATHS" || return 0
    [ -z "${FOLLOW_MAIN_REPO:-}" ] || [ -n "${FOLLOW_MAIN_SCHEMA_AHEAD:-}" ] || return 0
    local stage said
    # One a killed run left behind (91 MB each).
    find "${HOME}/.cache" -maxdepth 1 -type d -name 'follow_main.stage.??????' -mmin +60 -exec rm -rf {} + 2>/dev/null || true
    stage="$(mktemp -d "${HOME}/.cache/follow_main.stage.XXXXXX")" || return 0
    if git archive "$new" public_html | tar -x -C "$stage"; then
        if [ -n "${FOLLOW_MAIN_SCHEMA_AHEAD:-}" ]; then
            said="$("$FOLLOW_MAIN_SCHEMA_AHEAD" "$stage" 2>&1)"
        else
            said="$(cd "$REPO/public_html" && php -r '
                require $argv[1] . "/public_html/includes/PathHelper.php";
                $r = DeploymentHelper::schemaAhead($argv[2], $argv[1]);
                echo $r["ok"] ? implode("; ", $r["changes"]) : "not added: " . $r["reason"];
            ' "$REPO" "$stage" 2>&1 | tail -c 600)"
        fi
        [ -z "$said" ] || say "new tables and columns, before the pull: $said"
    else
        say "new tables and columns were not added before the pull: $(git rev-parse --short "$new") could not be laid out"
    fi
    rm -rf "${stage:?}"
}

if ! git fetch -q origin "$BRANCH" 2>/tmp/follow_main.fetch.$$; then
    say "fetch failed: $(tail -1 /tmp/follow_main.fetch.$$)"
    rm -f /tmp/follow_main.fetch.$$
    exit 1
fi
rm -f /tmp/follow_main.fetch.$$

old="$(git rev-parse HEAD)"
new="$(git rev-parse "origin/${BRANCH}")"
if [ "$old" = "$new" ]; then
    # Nothing to pull. The checkout may still have moved without this script (a
    # publish catching up with main pulls for itself), and then owes the run a
    # pull here would have made. It does not wait for a publish: update_database
    # moves no file a publish reads, and the site is already serving the new code.
    if schema_owed; then
        if why="$(database_silent)"; then
            say "update_database is owed and has not run: $why"
            exit 1
        fi
        say "the checkout is at $(git log -1 --format='%h %s') and update_database has not run for it"
        vendor=1
        if ! publish_building; then
            sync_vendor
            vendor=$?
        fi
        [ "$vendor" -eq 2 ] && exit 1   # said; the next run installs, then runs it
        hold_task_passes || true
        run_update_database || exit 1
        exit 0
    fi
    # A failed install is tried again, and an update_database it held back runs
    # once it succeeds.
    publish_building && exit 0
    sync_vendor
    if [ $? -eq 0 ] && [ -e "$UPDATE_DB_PENDING" ]; then
        run_update_database || exit 1
    fi
    exit 0
fi

if why="$(database_silent)"; then
    say "NOT pulled $(git rev-parse --short "$new"): $why"
    exit 1
fi
publish_building && exit 0   # a publish is reading this tree; the next minute tries again

# Modes are the converger's (see 1.2), so only content and untracked files count.
if [ -n "$(git -c core.fileMode=false status --porcelain)" ]; then
    put_back="$(php -r 'require $argv[1]; $p = ReleaseCommit::putBackLeftovers($argv[2]); echo implode(", ", $p ?? array());' \
        "$HERE/../../public_html/includes/PathHelper.php" "$REPO" 2>/dev/null)"
    [ -z "$put_back" ] || say "put back what a publish that stopped part way left: $put_back"
fi
if [ -n "$(git -c core.fileMode=false status --porcelain)" ]; then
    say "NOT pulled $(git rev-parse --short "$new"): the checkout has local changes (the box is never edited; see git status)"
    exit 1
fi
if ! git merge-base --is-ancestor "$old" "$new"; then
    say "NOT pulled $(git rev-parse --short "$new"): origin/${BRANCH} is not a fast-forward of $(git rev-parse --short "$old")"
    exit 1
fi
hold_task_passes || true
schema_ahead
publish_building && exit 0   # one that began while the passes were held and the columns added

if ! git -c core.fileMode=false merge -q --ff-only "$new" 2>&1; then
    say "fast-forward to $(git rev-parse --short "$new") failed"
    exit 1
fi
say "at $(git log -1 --format='%h %s' "$new") (was $(git rev-parse --short "$old"))"
clear_dropped_folders

sync_vendor
vendor=$?
[ "$vendor" -eq 2 ] && touch "$UPDATE_DB_PENDING"   # it would refuse the mismatch; run it after the install

if schema_owed || [ -e "$UPDATE_DB_PENDING" ]; then
    [ "$vendor" -eq 2 ] && exit 1   # said above; the next run installs, then runs it
    run_update_database || exit 1
fi
