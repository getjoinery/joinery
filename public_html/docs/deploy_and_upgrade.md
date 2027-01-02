# Deploy and Upgrade Systems

## Overview

Five complementary tools provide deployment and upgrade capabilities:

1. **upgrade.php** - Web-based upgrade system for client installations (recommended)
2. **publish_upgrade.php** - Package creation tool for distributing updates (core + themes + plugins) — lives in the Server Manager plugin
3. **publish_theme.php** - Individual theme/plugin publishing — lives in the Server Manager plugin
4. **install.sh** - Universal installer for Docker and bare-metal deployments
5. **build_dev_from_source.sh** - Git-based deployment for development environments (not recommended for production)

Tools 1, 4, and 5 use **DeploymentHelper** (`/includes/DeploymentHelper.php`) for shared validation, rollback, and theme/plugin preservation. Tools 2 and 3 require the **Server Manager** plugin to be active.

For Docker and bare-metal deployments, see **[Installation Guide](installation.md)**.

### Docker Shared Base Image

Docker site images build `FROM joinery-base:VERSION` rather than from a stock Ubuntu image. The base image contains Ubuntu + Apache + PHP + PostgreSQL + Composer + cron and is shared across all site containers on a host. Per-site images only layer the site code, config, and VirtualHost on top. `joinery-base:2.3` is Ubuntu 26.04 with PHP 8.5 and PostgreSQL 18. It carries no mail server: a site container receives mail through a relay.

**Two-step build on a Docker host:**

```bash
# 1. One-time per host — build the shared base image (~5-10 minutes, ~1.6 GB).
./install.sh build-base

# 2. Create sites normally — each site image builds in seconds and is ~500 MB.
./install.sh site <sitename> <yourdomain.com> <port>
```

`install.sh site` builds `joinery-base:VERSION` itself when the host does not have it, so the first site on a new Docker host takes the extra minutes.

Site image builds also install every PHP extension the site's source declares (root `composer.json` `ext-*` plus each plugin's `requires.extensions`): a `Dockerfile.template` build step runs `utils/list_dependencies.php --apt` against the copied source and apt-installs the result. The base image carries the heavy shared stack; declared extensions ride the site layer, so they can never drift from the code.

**`BASE_IMAGE_VERSION`** is a constant at the top of `install.sh`. Bump it and run `build-base` again whenever the system stack changes:

- Ubuntu base version changes
- PHP major/minor version changes
- New apt packages or PHP extensions added to `do_server_setup`
- Any other change to `Dockerfile.base`

Existing containers keep running on their old base image until they are rebuilt — no disruption. A base carries one PostgreSQL major, and a site's database volume holds the major it was created on. A rebuild whose base carries another major is refused before the old container is touched, by `install.sh` and again by the container's start command, because the server could not open the data. Such a site moves with `maintenance_scripts/sysadmin_tools/rebase_site_container.sh <site> prepare|swap|rollback|finish`, run as root on the Docker host from the release that carries the new base. `prepare` checks and records without changing anything, and refuses a site whose files do not match its signed release manifest. `swap` stops the site's writes, dumps the database, rebuilds the container on the new base with `install.sh` under the name the host's vhost serves the site on (never the container's `DOMAIN_NAME`, which can be stale), carries the old container's signed manifest into the new one, restores the roles and the database, and compares every table's row count. `rollback` puts the old image, the old database, the site's host vhost files and its signed manifest back, then reinstalls the PHP extensions the site declares and runs the core installers, which the old image's own start command may predate. `finish`, after a week, removes the kept copies. Site rebuilds fire a **drift warning** if the current `install.sh do_server_setup` hash differs from the hash baked into the base image (stored as the `joinery.install_sh_hash` label). That's the signal to bump `BASE_IMAGE_VERSION` and rebuild the base.

#### Two-tier Apache: real client IP

A container site's request crosses two Apache instances: **host Apache** terminates TLS and reverse-proxies to `127.0.0.1:{container_port}`; **container Apache** runs PHP. Without help, `$_SERVER['REMOTE_ADDR']` inside the container is always the gateway of the site's network, which silently breaks IP-based features (rate limiting, API key IP restriction, analytics, audit logs, fail2ban).

The contract:

1. **Host proxy** (`default_proxy_vhost.conf`, written by `install.sh`) resolves the visitor with its own `mod_remoteip` (`joinery-remoteip.conf`, which trusts Cloudflare's published edge ranges) and **sets** `X-Forwarded-For` to that one address (`RequestHeader set`). Nothing the request carried in that header is passed on. Where `joinery-remoteip.conf` is not enabled the host knows only its peer: it then appends the peer, and the container follows the chain. A program on the host itself, such as the mail apps gateway, arrives as `127.0.0.1`.
2. **Container Apache** loads `mod_remoteip` and walks `X-Forwarded-For` right to left, trusting only proxies it knows. The image's baseline (`Dockerfile.template`) trusts the host-internal site networks (`10.250.0.0/16`, `fd00:250::/32`), Docker's default bridge and `127.0.0.1` as internal proxies, for a start on the image's own scripts alone. At every container start `host_housekeeping.sh` writes `conf-available/joinery-remoteip.conf` with the container's exact gateways and Cloudflare's published edge ranges (`includes/cloudflare_ip_ranges.txt`, the same list `SessionControl` trusts a `CF-Connecting-IP` from), and empties the baseline once that file is in force and the IPv4 gateway is known. A forwarding header on a direct connection stops at the untrusted peer.
3. **Access logs** use `%a` instead of `%h`, so they show the resolved client, not the gateway.

Behind Cloudflare the host resolves the original client: Cloudflare's edge is a trusted hop in the chain it is sent.

The status pages (`/fpm-status`, `/server-status`) answer only a request whose connection and whose visitor are both loopback. They give counts, never requests: `/fpm-status` answers `?json` alone, and `ExtendedStatus` is off.

The two hops speak different protocols. A browser reaches host Apache over HTTP/2 (`conf-available/joinery-http2.conf`, written by `host_housekeeping.sh`; see [Installation](installation.md) § *HTTP/2 for visitors*); host Apache reaches the container over HTTP/1.1, and the container does not load `mod_http2`.

#### Upgrade-flow split (important)

This is the behavioural change most likely to trip up an operator who remembers the pre-shared-base model:

- **Code / theme / plugin changes** (PHP files under `public_html/`, migrations, settings) — deliver via the existing publish/upgrade pipeline (`publish_upgrade.php` + `upgrade.php`). **No base image work required.** Nothing changes here.
- **Declared PHP extensions and system packages** (root `composer.json` `ext-*` and `extra.joinery-system-packages`, plugin `requires.extensions` and `requires.packages`) — travel with the code: `upgrade.php` installs them post-swap and reloads web PHP. In a container they are apt packages in the writable layer, so `_install_declared_dependencies.sh` re-asserts the declared set at every container start, ahead of `update_database` — a rebuilt container gets them back before anything needs them. Nothing missing means apt is not called at all. No base image work required. The same moments take off what the code refuses: `_remove_refused_packages.sh` removes a PHP extension on `RefusedDependencies`' list (ImageMagick) from a machine that has it, that package alone after simulating the removal, and the host converger's tick runs it too, so a node loses it within a minute of taking the code. Its libraries leave with the machine's own unused-package cleanup.
- **Other system stack changes** (new apt package outside the declared-extension mechanism, Ubuntu bump, PHP bump, anything in `do_server_setup`) — require **base rebuild + container rebuild**, not just `upgrade.php`. Operators must:
  1. Bump `BASE_IMAGE_VERSION` in `install.sh`
  2. Run `./install.sh build-base` on the host
  3. Rebuild each site container (see migration steps in `specs/implemented/docker_shared_base_image.md`)

##### Where a site's code lives, and what a rebuild does to it

Three named volumes hold everything `upgrade.php` writes: `{site}_code` at
`public_html`, `{site}_vendor` at `vendor`, and `{site}_scripts` at
`maintenance_scripts`. They sit alongside the data volumes (postgres, config,
uploads, storage, static_files, backups, cache, logs, sessions, apache_logs,
pg_logs), so no volume is mounted inside another.

The image also carries a copy of the release, and that copy is a **seed**:
Docker fills a named volume from the image the first time it is used and ignores
the image entirely once the volume has content. So the image builds a brand new
site and is inert for every rebuild after that — an in-place upgrade survives
`docker rm`, and an image older than the site cannot overwrite it.

A container with an empty code volume refuses to start and says so, rather than
serving an empty site.

The image carries no live configuration. Only `default_Globalvars_site.php`
travels into it from the archive's `config/`; the site's own
`Globalvars_site.php` — database password and `secret_box_key` — is generated at
first start, along with its admin password. Running `install.sh site` from a
directory that holds live configuration rather than an extracted release prints
what it declined to copy.

Rebuilding a site removes and recreates its container; every volume survives.
Deleting the volumes — the database, uploads, storage, backups, and the config
that holds `secret_box_key` — happens only under `--wipe-data`, on both the
`-y` path and the interactive prompt. The prompt states which of the two is
about to happen, and declining it leaves everything in place.

**A site whose code volume is not populated keeps its code in the container's
writable layer instead**, where `docker rm` discards it. For those sites the
installer compares the VERSION inside the container against
`$ARCHIVE_ROOT/public_html/VERSION` before it stops anything, and refuses unless
the archive is the same version or newer — an older archive, or either version
unreadable, is a hard refusal that leaves the container running untouched.
`--wipe-data` skips the check, since a wipe deletes the database that made the
running code load-bearing; `--allow-downgrade` is the only override, and it
prints what it is about to overwrite.

**Bare-metal installs get the same check**, against
`/var/www/html/SITENAME/public_html/VERSION`, and it runs before the overwrite
prompt so a refusal has changed nothing. `--wipe-data` is not a bypass there: it
deletes volumes, and bare metal has none. To move a bare-metal site forward in
place, run its own `utils/upgrade.php` rather than reinstalling over it —
`install.sh site` copies the archive on without deleting anything, so an older
one leaves shared files rolled back, newer-release files behind, and VERSION
naming the older release.

To see where a site stands:

```bash
# is this site's code on a volume?
docker volume inspect SITENAME_code
# what the site is running now
docker exec SITENAME cat /var/www/html/SITENAME/public_html/VERSION
# what a first-time seed would install
cat ARCHIVE_ROOT/public_html/VERSION
```

### A release is a commit

`publish_upgrade.php` builds only from committed, pushed commits, so a release
is a pair of public commits anyone can regenerate the archives from. It never
builds from a working tree: it writes the platform commit's shipping paths into
a temporary build directory (`ReleaseCommit::exportTree()`), copies in the files
it builds itself, and cuts every archive, manifest and tree hash from there; and
it compiles the agent from a copy of the agent source's commit
(`ReleaseCommit::exportCommit()`). Several sessions can share one working tree,
and work one of them has not committed is simply not in the release. One run
goes from a commit to a release:

1. Before writing anything, it checks both repositories — the platform at the
   site root and the agent source (`AgentDistPublisher::sourcePath()`) — with
   `ReleaseCommit`. HEAD must be an ancestor of `origin/main` after a fetch.
   In the agent source, every uncommitted change is left out of the release
   and listed: nothing there is read from the working tree. In the
   platform, an uncommitted change (a tracked file modified or deleted, or an
   untracked file on a path that ships: `public_html/` and
   `maintenance_scripts/` minus `specs/`, `uploads/`, `cache/`, `logs/`,
   `backups/`, `.claude/`) is one of three kinds:
   - **Held** (`ReleaseCommit::heldPath()`) — refuses the release, naming every
     file, with nothing written. Each file carries a note
     (`ReleaseCommit::blockerNotes()`): the size of the change, when the file
     was last written, what it adds, the commit that last touched it, and the
     session whose prepared commit (`.git/work-commits/NAME`) already holds it,
     with `work NAME --commit` as the way to land it. The refusal ends with
     `work --owners <the files>`, which names every session that changed each
     one and how sure that is; a file no session claims was changed outside
     Claude. `work --held` lists the held files by session before a publish is
     tried (see *Preparing a commit, and publishing without an agent session*
     below). The Publish form shows the same notes before it is offered. These are the paths a release reads from this
     box rather than from the commit: data classes and migrations, core and
     plugin (the install SQL is dumped from this box's database, which
     `update_database` may already have changed); `settings.json`,
     `admin_menus.json`, `install_bundles.json`, `create_install_sql.php`, and the
     texts it copies (`email_templates/`, `default_agents_template.md`) and the
     reader it runs (`_dump_check.php`);
     the parser jail, relay sealer and mail gateway sources (compiled here); the site
     container engine's `install_tools/site_engine/` (built here); `release_keys/`
     (copied into the agent bundle); every `plugin.json` and `theme.json`
     (publish writes its version bump into the file and commits the whole file);
     and publish's own code, `publish_upgrade.php`, `ReleaseCommit.php` and every
     `*Publisher` class (it runs from this box and decides what the release holds).
   - **Publish's own** (`ReleaseCommit::publishWrite()`: `VERSION`, the install
     SQL, the parser jail binaries, the site container engine's
     `site_engine/ENGINE` record, a plugin or theme manifest whose only change
     is its version), left by an earlier run that stopped — written again, and a
     `VERSION` that names a version with no release row is published as-is
     rather than bumped.
   - **Everything else** — left out of the release and listed under *Left out
     of this release* in the publish output.
2. Writes the commit into a build directory. The default-bundle check, the
   support bundle's scripts and the version decisions below all read it.
3. Writes the files a release generates — `public_html/VERSION`, the install
   SQL at `maintenance_scripts/install_tools/joinery-install.sql.gz`, any
   rebuilt launcher binaries, the site container engine's `ENGINE` record when
   its pins changed (see *The site container engine* below), and the patch bumps of every theme or plugin
   whose content changed since the last release (`plugin.json` / `theme.json`).
4. Commits exactly those files as `Release <version>` and pushes
   (`ReleaseCommit::commitRelease()`). The paths are named on the commit, so
   nothing else staged in the shared index goes with them. Git runs as the
   repository's owner with the owner's home, so the commit carries the
   owner's identity and the push uses the owner's key, whoever started the
   publish. A held change found at this point (made while the publish ran)
   refuses the release, and so does a commit that landed in either repository
   while it ran — locally, or on the remote, which the push would then refuse:
   the version bumps were decided from, and the agent built from, the commits
   before it. A refusal puts back every file publish wrote
   (`ReleaseCommit::restoreWrites()`), so the checkout is left as it was found
   and the publishing box's `follow_main.sh` keeps fast-forwarding. When the only cause was a
   commit landing, a command-line publish fast-forwards that repository
   (`ReleaseCommit::fastForward()`) and runs again from the top, tests and all,
   at most twice (`JOINERY_PUBLISH_CATCH_UP`); from the admin page it says to
   publish again. A push refused after the commit was made undoes that commit,
   so no release commit is ever left behind unpushed.
5. Writes the release commit into a fresh build directory and builds every
   archive from it.
6. Records both commits on the release row (`upg_core_commit`,
   `upg_agent_commit`).

The publishing site's own live tree gets the manifests of what was released:
its root manifest is built from the build directory, and each plugin's and
theme's manifest is copied into its live directory. A file edited on this box
and not committed therefore does not verify, and the site's own agent will not
run it as root until it is committed and released.

Every byte in an archive is then derivable from those commits. What ships is
a file the commit holds or one publish builds itself (`ReleaseCommit::joineryFileShips()`):
the agent bundle under `public_html/agent_dist/`, the relay sealer binaries
under the mailbox plugin's `provisioning/bin/`, the mail gateway binaries under
the mail_apps plugin's `provisioning/bin/`, the DNS servers' two programs under
the dns_filtering plugin's `provisioning/dns-server-bin/` and `caddy-bin/`, the
license files copied into
`public_html/`, and each release statement. A file git ignores never ships,
wherever it sits: the manifests list only shipping files, the component tree
hashes that decide version bumps read only them, and every archive is cut
from its own manifest's listing (`TreeManifestPublisher::archiveMembers()`)
rather than from a directory. The rest is generated deterministically:

- **Install SQL** — `create_install_sql.php` writes no timestamp, passes a
  fixed `--restrict-key` to `pg_dump`, seeds the admin row with the locked
  marker `!` (no plaintext ever existed; `_site_init.sh` sets the real
  password), and compresses with `gzip -n`. Two runs against one schema are
  one byte string, and the file is committed. Every new site starts from it,
  so its layout may hold what a backup may and nothing else: a function, a
  trigger, a view or an extension in this box's database stops the publish by
  name (`_dump_check.php`). The finished file is read once more the way a new
  site reads it, and only then takes the place of the last one.
- **Go binaries** (agent, relay sealer, mail gateway, the DNS servers' two programs, parser-jail launcher) — each `go.mod`
  pins `toolchain goX.Y.Z`, and the build uses the official toolchain of that
  version and nothing else (`GoBinaryPublisher::officialGo`). The box's own Go
  only fetches it: asked with `GOTOOLCHAIN=goX.Y.Z`, Go downloads the
  `golang.org/toolchain` module, checks it against Go's public checksum
  database and unpacks it in the build's module cache; a Go that is itself the
  pinned version, such as a distribution's patched build, is refused, because
  it compiles different bytes. The build then runs that toolchain with
  `GOTOOLCHAIN=local`. With `-trimpath`, `CGO_ENABLED=0` and `-buildvcs=false`
  a build is bit-identical on any machine. `agent_dist/manifest.json` records
  the toolchain.
- **Support bundle** — `tar --sort=name --mtime=@0 --owner=0 --group=0
  --numeric-owner`, normalised modes, `gzip -n`: one staging tree, one
  tarball.

**Release keys live in the repository.** `maintenance_scripts/install_tools/release_keys/release/*.pub`
holds every Ed25519 release public key, `release_keys/statement/*.pub` every
P-256 release statement key, and `release_keys/log/<origin>.pub` the
checkpoint keys of each transparency log, one per line (two while Sigstore
rotates a log's key in place). The publisher refuses to sign with a key not
listed, and `agent_dist/manifest.json` carries the three lists
(`release_keys`, `statement_keys`, `log_keys`) beside `signing_public_key`, so
a rotation is a commit diff.

##### The StackScript names the release keys too

`maintenance_scripts/install_tools/linode_stackscript_wrapper.sh`, the text
pasted at Linode for one-click installs, checks a new server's first release
against its own `RELEASE_KEYS`. A publish that builds or refreshes the agent
bundle refuses while they differ from `release_keys/release/`
(`AgentDistPublisher::stackscriptKeys()`). To change the signing key:

1. Publish the release that adds the new key, with both keys in `RELEASE_KEYS`,
   and paste the file at Linode.
2. Publish the release the new key signs, which leaves the old key out of
   `release_keys/release/` and `RELEASE_KEYS`, and paste the file again.

Without the first paste new installs at Linode stop with an error once the
release of step 2 is out. Without the second the script still accepts a
release signed by the old key.

`OLDEST_RELEASE` in the same file is the oldest release a new Linode installs.
When something in the installer is fixed that must not come back, raise it to
the release that carries the fix, once that release is out, and paste the file
again. Set above the newest release out, it stops every install.

Tests: `tests/unit/release_commit_test.php` (the clean-tree rule, what
ships and the archive cut from its manifest, the toolchain pin, the key lists) and `tests/core/install_sql_deterministic_test.php`
(two runs of the generator, byte-identical).

#### The release statement and the public log

Every release the publishing site authors is written to Sigstore's public
Rekor log before it ships, as one signed **release statement**: the version,
both commits, the Go toolchain and compressor versions, the hash of every
artifact's manifest, every agent binary's raw sha256, the support bundle, the
relay sealer and mail gateway hashes, and every key the release installs.

- **Before anything is written**, publish asks Sigstore which log is live
  (`ReleaseLogClient::discover()`: four fetches from Sigstore's TUF CDN). It
  refuses when the live log's key is not pinned under `release_keys/log/`,
  when the last logged release did not install it, or when Sigstore lists a
  future log, or a future key for the live log, that is not pinned yet. Each
  refusal names the file and the key to add.
  A future log whose key Sigstore has not published yet is printed, not
  refused; the watch below tracks it. It also refuses when a release row newer
  than the last logged one carries no statement: a publish that stopped
  between logging and recording, to be deleted on the Publish page first.
- **The statement key** is `config/release_statement_key` (P-256, 0600,
  root's). The first logged publish mints it and writes its public half to
  `release_keys/statement/joinery-<id>.pub`, which the commit check then asks
  for. After that it is never minted again: a key the last logged release did
  not install is refused, and a lost key is restored from the site backup.
- **After every manifest is signed**, the statement is signed (a DSSE
  envelope) and logged as a `hashedrekord` entry. The log's answer — leaf,
  inclusion proof, checkpoint — is checked against the log's pinned key before
  it is kept (`ReleaseStatementPublisher::log()`), and recorded at once in
  `rle_release_log_entries` (`ReleaseLogEntry`), which is never cleared. A
  version found there is spent: version auto-detect skips it and an explicit
  one is refused, so one number never has two statements.
- **Into every artifact**: `RELEASE_STATEMENT` (JSON: the envelope, the log
  entry, and `key_chain`, every earlier statement that changed the keys
  releases install or the authority over them) is
  written to `public_html/` and `public_html/agent_dist/` in the core, and to
  each plugin's and theme's own directory. Each manifest is then signed again
  listing it (`TreeManifestPublisher::restamp()`), and only then are archives
  tarred. The statement records each manifest *without* its
  `RELEASE_STATEMENT` line (`PackageSignature::statementSubject()`), which is
  also what anyone regenerating the manifest from the commit gets. Every line
  left out must hash to the statement itself (`PackageSignature::statementLines()`):
  publish refuses a `RELEASE_STATEMENT` anywhere else before logging, and
  checks each line's hash after. The publisher's own live manifest is restamped
  last, listing every statement written into the tree. Publish then runs a
  node's check on the result, walking the key chain from genesis, before
  tarring.
- **The authority**: a release whose keys or `release_keys/authority` differ
  from the last logged release's is refused before logging unless this box's
  release key and statement key are in the last release's authority
  (`ReleaseStatementPublisher::assertMayChangeSet()`): every node would refuse
  it. The agent's binaries carry every listed release key, so a change to the
  list, or to the signing key, at the same agent version is refused until the
  version in `main.go` moves.
- **Kept** on the release row (`upg_release_statement`). The newest row
  holding one says which keys nodes hold, for the next publish.
- A republishing site writes no statement: the one it received is a listed
  file, carried like any other. `RELEASE_STATEMENT` is gitignored and left
  out of the component tree hash, so it never makes a commit dirty or bumps a
  version.

A log that cannot be reached means no publish; there is no flag to skip it.
A publish that fails after logging prints the log index of the statement it
did not ship, so the entry has a record.

**Watching for Sigstore's log changeover.** Sigstore moves to a new log about
once a year and lists it months ahead. Every node must receive the new log's
key from a release logged before the changeover. The **Watch Release Log**
task (hourly; it asks Sigstore once a day, and every hour while anything is
wrong) runs the same discovery and stores its conclusion in the
`server_manager_release_log_watch` setting. Reconcile Incidents raises, on
this node only:

- `plane:release_log` — a future log whose key nodes do not hold yet: not
  published by Sigstore, not pinned here, or pinned but not yet shipped by a
  logged release (warning; critical inside 30 days of the changeover), or any
  other reason a publish would be refused (critical);
- `plane:release_log_blind` — the watch cannot conclude: Sigstore unreachable
  or answering in a format the client cannot read, no conclusion for three
  days, or the task missing or turned off (warning; critical after two weeks).
  A run that cannot conclude never clears `plane:release_log`.

**Reading the log for entries under our key.** A node installs any release
whose statement is logged under a statement key it holds, so a release signed
in secret still has to be logged to reach a node. Rekor v2 has no search, so
the **Tail Release Log** task (hourly, at most four minutes a run, carrying on
where it stopped) reads every new entry of each log nodes trust
(`release_keys/log/` and the logs the last logged release installed). It
starts on each log at our first logged entry there, or where the log stood
when it was first read. It reads only up to a checkpoint seen at least ten
minutes earlier, so a publish has always recorded its entry first. Entry
bundles are fetched sixteen at a time (`LogTileReader::readAhead()`), which
reads the log several times faster than it grows. Each entry
bundle is searched for the base64 of every statement key (`release_keys/statement/`,
the retired ones in `release_keys/retired/statement/`, which no node trusts and a
thief holding one would log with, and the keys nodes hold); an entry whose verifier is one of them is checked
against the release ledger (`rle_release_log_entries`). The same index with
the same leaf bytes is ours, and the ledger row gets `rle_seen_in_log_time`;
anything else is unaccounted for. The state (how far each log has been read,
when it last caught up, and every unaccounted entry) is the
`server_manager_release_log_tail` setting. Reconcile Incidents raises, on this
node only:

- `plane:release_log_entry` — an entry under our key that the ledger does not
  hold, or holds with other bytes; it names each entry's log, index and entry
  bundle (critical). An entry someone here did write and can account for is
  explained at `/admin/server_manager/release_log`: a master admin whose
  account holds a second factor, confirmed in the last five minutes, writes
  how it came to be written (`release_log_explain_logic`,
  `ReleaseLogExplanation`). The explanation names the entry by log, index and
  the hash of its bytes, is never edited or removed, and stops the incident
  for that entry alone;
- `plane:release_log_tail_blind` — a log nodes trust not read up to a settled
  checkpoint for a day, no completed check against Sigstore's trusted root for
  three days, or the task missing or turned off (warning; critical after a
  week).

Once a day the same task fetches Sigstore's trusted root and checks every log
key any logged release installed on nodes (each statement's `keys_installed`)
against the key Sigstore lists for that log. A key it does not list is raised
by `plane:release_log_entry` too. No completed check for three days is
`plane:release_log_tail_blind`.

The reader checks each checkpoint's signature but does not hash the entries it
reads back to the checkpoint's root: a log showing it different entries than
it proves to nodes is a split view, which only witnesses catch.

**The public releases page.** The site that logs releases serves
`/server_manager/releases`, with no login: every logged statement, newest
first (version, date, both commits linked to GitHub, its log entry, when the
reader saw it, whether it shipped, and the keys it installs on nodes, each log
key marked with whether Sigstore's trusted root lists it), how far each log nodes trust has been
read and when it last caught up, any unaccounted entry or unlisted key at the top, every explained entry with its explanation, and the
`verify_release` command for the newest release with this site as its source.
Any other site answers that it does not publish releases. Its logic
(`releases_logic`) is also an API action that needs no session. Test:
`plugins/server_manager/tests/releases_page_test.php`.

Tests: `tests/unit/release_log_client_test.php` (discovery, the shard rules,
the recorded log answer), `tests/unit/release_statement_test.php` (the
listed statement, the payload, the key chain and its walk, the statement key,
logging end to end against a log built in the test, the watch and its
incidents, the publisher's order) and
`plugins/server_manager/tests/release_log_entries_test.php` (the record of
logged statements, spent versions, the unfinished-row guard) and
`plugins/server_manager/tests/release_log_tail_test.php` (reading a log built
in the test: where it starts, the settled checkpoint, our entry matched, a
stranger and a changed entry unaccounted for, the budget, blind).

### Preparing a commit, and publishing without an agent session

Sessions share one working tree and one git index, so a commit is prepared in
a private index per session (`.git/work-commits/NAME/`) and landed by the owner
with `work NAME --commit`. `work` is the owner's session launcher on the dev
box; its source is a local-only repository at `~/work-tool` and ships nowhere.
It never types into a session, so preparing a commit does not depend on which
assistant, if any, is at the other end.

**Preparing.** Any assistant, or a person at a terminal, prepares a commit in
four steps:

1. Find the files for the task: `git status --porcelain` and `work --owners`.
   Leave out files another running session owns.
2. A finished spec moves with its work: set its `**Status:**` line to
   `IMPLEMENTED <date>`, `mv` it from `public_html/specs/` to
   `public_html/specs/implemented/`, and list both paths. A file already in
   `implemented/` is not edited.
3. Write the message to a file. The subject is imperative, has no trailing
   period and is 72 characters or fewer; then a blank line; then plain `- `
   bullets. No double quote or backtick anywhere (both break the shell
   here-documents a release commits with), and no trailer such as
   `Co-Authored-By`. New files and version bumps are named.
4. Stage it: `work --prepare-commit --name NAME --message-file FILE -- PATH...`
   stages the paths into NAME's private index, checks that they differ from
   `HEAD`, and writes nothing to the shared index. It refuses a message that
   breaks the rules above and drops an agent's attribution lines from the end.

**Cards.** A commit that finishes a card on the work board is prepared with
`--card N` (repeatable, before the `--`). `work NAME --commit` shows the cards
with the commit and, once it is pushed, marks each done (`card done N`). A
release ships the cards that were done when it was published: they move to
the board's Released list and whatever they follow hears the version (see
[Tracking](tracking.md)). A release holds every commit that was public when
it was published, so a card marked done only after its commit is pushed
never hears of a release that does not hold its work. The message never
names a card.

**File modes.** The host converger sets the mode of every file under the roots
its ownership walk names (`EXEC_ROOTS` in `_plugin_installers_start.sh`:
`public_html/`, `maintenance_scripts/`, `vendor/`): a `*.sh` at 755, anything
else at 644, on every box, every run. Git records the same modes.
`work --prepare-commit` reads those roots from the converger and records each
prepared file at its mode, whatever it had on disk, naming any it set; the
`script_modes` test fails a commit that disagrees. A mode is never a change
anyone made, so `follow_main.sh` on the publishing box and every git call a publish makes
(`ReleaseCommit`) ignore modes (`core.fileMode=false`).

When no agent can run those steps, `work NAME --prepare [--all | PATH...]
[--message-file FILE] [--card N]...` does all four from a terminal. Its files are the PATHs named, or those NAME edited directly;
`--all` adds every file no other running session appears in. A shell command
that merely mentioned a file is logged too, but it is a guess and never puts a
file in the commit. It asks for the subject and bullets unless `--message-file`
is given, offers to move a spec the commit holds or the message names, and
stages. It never commits.

**Landing.** `work NAME --status` shows what is prepared, laid out like
`git status`; `work NAME --diff [PATH...]` shows the changes; `work NAME
--commit` shows the commit, asks, commits, and offers to push. With nothing
prepared, `--commit` exits at once and says how to prepare. `work NAME --drop`
discards a prepared commit that is not wanted (its work landed another way, or
was abandoned): it shows the commit, asks, and removes the prepared copy,
leaving the files in the tree as they are.

**What blocks a release.** `work --held` lists the uncommitted files a publish
would refuse (the held paths above), grouped by the session behind each, with
the prepared commit that already holds one; `work NAME --held` lists one
session's. It asks `ReleaseCommit::ownerBlockers()` through
`maintenance_scripts/dev_tools/held_blockers.php`, which prints JSON, so the
rule is the publisher's own. It exits 1 while anything is held, so a script can
gate on it. The Upgrades page asks about the platform repository alone
(`ReleaseCommit::coreBlockers()`): nothing in the agent source is ever held, and
web PHP inside its fence sees no home folder, where the agent source is. The
publish job runs as root outside the fence and reads both.

**What git could not read also blocks.** git runs as the account that owns the
checkout, and answers for nothing inside a folder that account cannot open: a
changed tracked file there is not reported, and git still exits 0. A publish
refuses a tracked file git could not compare, and a closed folder that is a
held path, sits under one or holds one (`ReleaseCommit::unreadableBlockers()`);
any other closed folder is printed in git's own words and passed. A folder an
ignore rule covers draws no warning at all.

**Emergency deploy.** A fix that must ship while no agent session can prepare
it follows the same path with a person at the terminal:

1. `work --held`. A held file that is part of the fix goes in the fix's
   commit. One that is another session's finished work is prepared and
   committed under that session's name (`work SESSION --prepare`, then
   `work SESSION --commit`). One that is an unfinished draft from an idle
   session is moved out of the tree or reverted before the publish; it is not
   committed.
2. Prepare and land the fix: `work NAME --prepare ...`, then
   `work NAME --commit`, and confirm the push.
3. `php tests/run.php db --changed`, and `work --held` exits 0.
4. Publish: `php plugins/server_manager/includes/publish_upgrade.php
   "release notes"`, or Publish Upgrade at `/admin/server_manager`.
5. Roll out from the node's Updates tab at `/admin/server_manager`. A node that
   does not come back healthy is diagnosed from its detail page and the
   management agent first, and over SSH only after those.

### The site container engine

Container hosts run our own build of Podman with netavark and aardvark-dns (`specs/site_container_engine.md`), not Ubuntu's package. `maintenance_scripts/install_tools/site_engine/versions.env` pins each part by upstream tag and commit, and the official Go toolchain Podman is compiled with. When `versions.env` or `build.sh` changed since the engine last published, publish builds it (`SiteEnginePublisher`: about twelve minutes on a machine with two processors, longer with one; the agent gives a publish two hours) in an Ubuntu 26.04 build root at `/var/lib/joinery-site-engine-build/resolute`. The owner makes that root once, as root, on the publishing box:

    sudo bash maintenance_scripts/install_tools/site_engine/build_root.sh create

Inside the build root, root installs Ubuntu's packages and nothing else: the toolchain fetch, the three checkouts, every compile and the checks run as the account `joinery-enginebuild`, and root copies out the one archive that account leaves (a plain file of its own, named as an engine archive) and writes its `.sha256`. A build root shares the publishing box's account numbers, so `build_root.sh` names the account's number (`BUILD_UID`), one no account, group or process of the box has, and refuses the build when one does. `build.sh` refuses its own output unless the binary carries the pinned commit, the pinned Go and the `seccomp` and `apparmor` build tags. The archive is published under `static_files/site_engine/` as `joinery-site-engine-<version>-<arch>-<start of its SHA-256>.tar.xz`, so each engine has a name of its own and the one an earlier release names stays beside it; publish writes its name and SHA-256 into `site_engine/ENGINE` and commits that file with the release, so the signed manifest covers it. A build owed and not done (no build root, a failed build) refuses the release. A finished build stays in the build cache with a record of the source it was built from, so a publish that stops after it (a commit landed meanwhile) leaves it for the next one.

A site that republishes what it received does not build: it fetches the archive its received `ENGINE` names from its `upgrade_source`, keeps it only when the hash matches, and serves it from its own `static_files/site_engine/`; one it cannot serve refuses the republish. A host installs the engine with `install_site_engine.sh converge`, which reads `ENGINE` from its own signed tree and fetches and installs the archive only when its current engine is not that one.

Tests: `tests/integration/site_engine_gate.sh` (the host installer and `converge`, run against a fixture root) and `tests/unit/site_engine_publisher_test.php` (build when owed, reuse of a finished build, publish, the republishing site's fetch).

### The Joinery Local AI installer

The Mac app that runs a site's AI (plugins/joinery_ai/docs/overview.md) ships as
a `.pkg` built on a Mac, never by the publish. `plugins/joinery_ai/local_ai_app.json`
names it (file, size, SHA-256), and the publishing site serves the file from
`static_files/local_ai/`. When it is not there yet, the publish fetches it from
the https address the JSON gives as `from` and keeps it only when the SHA-256
matches; without a `from`, the person who built it copies it there
(sync/packaging/README.md § Joinery Local AI). The publish refuses while the
named file is missing or differs (`LocalAiAppPublisher`), since every site's
download button would lead nowhere. A republishing site fetches it from its
upstream and keeps it only when the SHA-256 matches. Sites link to it through
`/utils/local_ai_app`, which serves a local copy or sends the browser upstream.

The app downloads the programs that run a model, Ollama and Splash, from their
publishers. The JSON lists those files under `engines`, and the publish serves a
copy of each from the same folder under the same rules (330 MB in all, fetched
once for each version). The app asks getjoinery.com for that copy when the
publisher does not give the pinned file, and checks either against the SHA-256
built into it.

Every installer published stays in `static_files/local_ai/`: a site on an
older release asks for the installer its own code names, so do not tidy old ones away.

### Package fixes ahead of Ubuntu

When upstream fixes a serious hole in a package the nodes run (PHP, PostgreSQL, Apache, Postfix, OpenSSL, any Ubuntu source package) and Ubuntu has not shipped the fix on 26.04, we build Ubuntu's own source with upstream's patch added, and every machine takes our build until Ubuntu's own build carries the same fixes (`specs/package_fixes_ahead_of_ubuntu.md`, `specs/package_fixes_automatic.md`). The whole path runs on its own: the fix is found, built, tested, given to the test machines, and then to every machine, and a person is told only when it stops. The kernel is not done this way: its fix needs a reboot.

**Hearing about it.** The Watch Upstream Security Fixes task on the management node asks Ubuntu's CVE tracker each hour which CVEs are unfixed on 26.04 for each package the nodes run (PHP, PostgreSQL, Apache, Postfix, OpenSSL, OpenSSH, and any with a recipe). It rates each by the highest of the project's own rating (PHP's GitHub security advisories; OpenSSL's CVE records for the advisories of its last 120 days, from its `openssl/release-metadata` repository; glibc's advisory files of this year and last, from the `advisories/` folder of its git, rated by their CVSS score), NVD's, and Ubuntu's priority once the CVE is past triage; Ubuntu's priority during triage is its default, not a rating. A critical or high one published in the last 30 days that upstream has fixed (or, with no advisory of the project's to say, may have) and no recipe carries (a glibc advisory that names no fix commit yet is one upstream has not fixed: it is not raised until it names one) is one to build: the automatic runner on the box that issues the package fix channel builds it within ten minutes and tells of it by email. `plane:fix_ahead_of_ubuntu` opens there only when that fails: the build stopped for a person, the build was pulled back from the test servers with none since, or the runner has not tried the fix and has finished no run in twelve hours. A fix being built, on its way out, waiting for upstream's release or not rated yet opens nothing. Once found a CVE stays one to build past the 30 days until Ubuntu's tracker shows it released. One a build of ours carries is not asked for while that build is on offer, and is asked for again when a later build lacks it. A project's advisories that cannot be read keep their last good answer. A fix the package fix channel carries counts as carried. The incident is quiet (`IncidentSourceQuiet`): it waits in the inbox and on the Fleet Security page, and the automatic runner does the telling, once per fix (`package_fix.news`, one email per run, sent after the build was tried: each package with something new, whether it was built and goes to the test servers or needs a person, why in plain words (`PackageFixAuto::plainReason()`; the raw detail stays on the Fleet Security page) and what to do, then where every package stands: on every server, on the test servers, waiting for a person; a separate "a person is needed" email once if a build on the test servers is pulled back or stuck there; `package_fix.rolled_out`, a bell notice, when a fix reaches every machine). When Ubuntu ships a build of a source a recipe covers, `plane:package_fix_ubuntu_newer` says to retire the recipe (Ubuntu's build carries every CVE it does) or rebuild it on Ubuntu's build (some are missing). Machines that read Ubuntu's build and handed the fix back outrank the tracker, whose page trails a release: with one handed back and none holding, the recipe is one to retire. The Fleet Security page says the same on the fix's row. A build the automatic runner made is retired by the runner, with no notice, once every machine reporting it has handed it back and the watch holds each of its CVEs as read in Ubuntu's build (`verified` in the watch's state, kept until the tracker shows them fixed, so they are not built again); a person's recipe is a person's to retire.

**Automatic builds.** `package_fix_auto.php` (`PackageFixAuto`) runs as root every ten minutes from `joinery-package-fix-auto.timer`, which `security_check.sh install` writes only where the box holds `config/agent_signing_key` or mirrors the channel (its site's `upgrade_server_active`), under the security check's owner rule extended to the code the run loads; one run at a time, always exiting 0. Its service carries `OOMPolicy=continue`: when the kernel ends one process of a build for want of memory, that step fails and the build records it, and the run goes on. `OOMScoreAdjust=500` has the kernel end a process of the build before the site's own services. A build the machine ends with its run (the service's six-hour limit, a restart) leaves `auto-building.json` behind, the note of the build in hand; the next run counts it as cut short, builds once more, and after two in a row (`CUT_SHORT_LIMIT`) stops for a person, saying so; that build starts again when its inputs other than the day change, or on a person's Try again. Its record is a root-owned file, `/var/lib/joinery-package-fixes-build/auto-state.json` (the channel's, `channel-state.json`, beside it), readable by the Fleet Security page; a run that stops keeps what it did. One box issues the channel: the one its own `root_node` setting names, holding the keys (`PackageFixAuto::role()`); every other box with the timer mirrors or does nothing. On the issuer, for each package with a critical or high CVE to build that it has not tried: `UpstreamFixFinder` searches the project's own git, using a commit only when the release tag it is reached from verifies (`git verify-tag`) against the project's key a person committed at `fixes/upstream_keys/<source>.asc` (a branch head, an unsigned tag or no key sends the CVE on; a source UPSTREAMS marks `trust=unsigned`, the owner's choice for a project that signs nothing — PostgreSQL, glibc — has its commits used from its official git without a signature, a branch head included), (`fixes/UPSTREAMS`: its URL, how its release tags are spelled, the ids its commits name besides the CVE, such as PHP's GHSA, and its signed release tarball) between the tag Ubuntu's build is based on and the first fixed release on that line. The fix is the commits in that range that the project's own advisory names (`UpstreamAdvisoryDriver::commits()`: OpenSSL's CVE records list one fix commit per release branch, and glibc's advisory files one `Fix-Commit` line per branch, since their commit messages seldom name the CVE; the watch keeps them with the advisory and the recipe writer hands them to the finder), else the commits whose message names the CVE or one of those ids. For a `trust=unsigned` project, a fix commit the advisory names that the range has no copy of is taken from the branch of its official git that holds it, as first committed (a copy cherry-picked from another named commit is left out): glibc commits a fix to its main branch and copies it to a release branch later or never. OpenSSL can publish an advisory before the release that carries the fix is tagged: until that signed tag exists the CVE waits, with the reason that the fixed release has no tag; `PackageFixRecipeWriter` writes the recipe at `/var/lib/joinery-package-fixes-build/auto/<source>/` (outside the repository: nothing is committed for it) on Ubuntu's newest -security build (`build_root.sh newest`, `build_root.sh source`), with each commit as a patch, NEWS and documentation hunks left out, each applied with no fuzz to Ubuntu's source, a person's recipe for the same build kept as its start, and `made_by=automatic`. When no commit applies and the project signs its releases, the recipe says `upstream_release=<version> <tarball> <signature>` instead: `build.sh` checks the tarball's signature against `fixes/upstream_keys/<source>.asc` (committed by a person, once per project), builds upstream's fixed release with Ubuntu's packaging, and drops each Ubuntu patch upstream already carries. The recipe is then built as any other (`PackageFixPublisher::buildRecipe()`), its own tests included. Upstream's patch is test-applied as nobody. A CVE whose fixed release upstream has not tagged yet waits for it: it is recorded as waiting for that release, listed apart on the Fleet Security page as nothing to do, told once by email, looked for again daily, and built once the tag exists. A CVE whose fix the upstream release Ubuntu's build is on already carries (a commit in that release's own history is one the advisory names, or names the CVE or one of its ids), found when nothing newer carries one and the advisory names no newer fixed release, and with no fix commit the advisory names still outside every release, is recorded as already in Ubuntu's build: nothing is built, since Ubuntu's tracker can trail a new upstream release by weeks (PostgreSQL 18.7, whose CVEs stayed `needs-triage` there after Ubuntu shipped it). Fleet Security lists each such judgement with the commit it rests on. It is settled, with no email and no incident line, unless a machine that reported in the last day has read Ubuntu's newer build and kept an older build of ours for that package, which lacks it (Ubuntu's lacked a fix of ours, or could not be read); while one has, the incident lists it as critical and one email says which servers are still on ours. A machine that has not read Ubuntu's build yet does within the hour, and is not news. What cannot be found, applied or built is a "person needed" email, naming the step; an automatic recipe whose build failed is removed, so its patches never block the next fix, and a CVE a person's recipe already carries is not built.

**A new build keeps every fix the one on offer has.** Every machine takes the higher number, so a build without an earlier fix would open that hole everywhere. When Ubuntu has put out another build since the recipe (the automatic one, or a person's) was written, the writer takes each hole the build on offer closes in turn: the patches we hold go on again where they apply, with no fuzz (all of them together, else each hole's own; a recipe with a patch that names no CVE is taken whole or not at all); where a patch no longer applies because Ubuntu's own build has the fix, the hole leaves the recipe; any other is looked for again with the release, ids and commits the watch has stored. That Ubuntu has the fix is told as the machines tell it: its changelog since the recipe's base names the CVE, and its source holds every fingerprint our build recorded of that patch (its `FIXINFO`, read from the runner's own copy in the build cache), a patch that names no CVE counting for each of them, and every patch for a CVE none is named for. A commit in the release Ubuntu stands on that names the CVE is enough for a hole no build of ours closes, and for one of ours only with that code there too. A hole that leaves this way is kept in the runner's record (`settled`) with the Ubuntu build that has it and the code seen there, so Ubuntu's tracker, which can trail by weeks, does not have it looked for again; a newer Ubuntu build is asked for that code again, in case it took the fix out, and the record goes once the tracker no longer lists the CVE as open. A recipe on upstream's fixed release stands on the highest release over every hole it names, and names only holes a release is known to close (its advisory names one, or the fix commit was found on the way to one), since the release takes the place of every patch; a later recipe carries on only the holes that had a patch of their own there, and the others are in Ubuntu's build once it stands on that release. When a hole would still be left out, nothing is built (the writer's `would_lose`): every server keeps the build it has, one email names the hole that would open and the one that would close, and the package's row on the Fleet Security page has **Build it without the fix for CVE-...** (level 8, the same setting as Try again). The runner takes that press only for the question standing in its own record, with the same holes on both sides; it holds until the build is made or the new fix is no longer asked for, opens the earlier hole only in a build that closes the new ones it was given for, and that build goes to the test machines first like any other. Left alone, it is looked at again each day by itself. Where Ubuntu's newer build closes the new hole itself and ours could not be made again on top of it, the servers stay on our older one: that is told as a failed build, with what Ubuntu has. A fix counts as built only while the build on offer names it: one that a later build lacks is tried again at once and then daily, and one whose own build was withdrawn waits for Try again.

**The fix channel.** The set machines take is published on its own, apart from code releases: `static_files/fixes/channel/` holds `ACTIVE` (the fix lines), `WITHDRAWN` (builds pulled back, one `<source> <version>` per line), `CHANNEL` (`serial`, which only goes up, `issued`, `wide=yes|no`, `release`), a manifest signed with the release key, and its own `RELEASE_STATEMENT`: the newest release's statement payload, its commits and keys unchanged, version `<release>+fixes.<serial>`, recording the release's core manifest and this one, logged in Sigstore's log and recorded in `rle_release_log_entries` the moment the log answers, so the log tail counts it ours (`PackageFixChannel::issue()`). It is issued only while that release is one this site signed and its keys are the ones root recorded in `config/release_trust`. A machine that takes the set keeps the keys it trusts as they are: only a release changes them. The runner issues it when the set (the tree's `fixes/ACTIVE` merged with the automatic builds, the higher version winning per source, less what is withdrawn) changed. Every line is checked before it is signed: each field in the shape machines take, and its archive served with that hash. One version built two different ways is refused. The serial goes above both the record and the served `CHANNEL`, and every build the served `WITHDRAWN` names stays withdrawn, so a lost record never repeats a serial or offers a withdrawn build again. The public releases page names each such log entry as a security fix set.

**Stages.** A set that adds or changes a fix is issued `wide=no`: only the machines that fetch from the publishing box itself (its own test fleet) take it, and the sites it names (*Named test sites*, below). The last set issued `wide=yes` is also served at `static_files/fixes/channel-wide/`, which a mirror reads, so a later set for the test machines never hides it; the set every machine has starts from that one (or the tree's `fixes/ACTIVE`), never empty. The set is issued again when the tree's release is newer than the served one's, so machines installed from the new release take it. A machine whose reported channel serial is below the soaking set's is waited for, unless it has sent no host report in a day and holds none of the soaking builds: such a machine (a test box gone with its node record left) is out of the soak, and the run's message names it. Another managed machine that takes only its own served copy of the channel (it holds a signing key or passes releases on; its host report's `package_fixes.channel_role` is `issuer` or `mirror`, from its fix state's `channel_role=` line) never takes a set being tested, so it is out of the soak too, and named the same way; this management node's own machine is not one. It is issued `wide=yes` when every machine of that plane that runs the source reports the new build installed (its host report's `package_fixes`), each within the last two hours, none has opened `plane:failed_units`, `plane:site_down` or `plane:agent_silent` since the issue (a `plane:site_down` whose machine never answered the probe, `mgn_uptime_down_answered` false, while the machine's own host report read after the incident opened says Apache and PHP-FPM answer, is the plane's path to it, a ban or a route, and that machine is waited for instead), and `server_manager_package_fix_soak_hours` (6) have passed since the newest of those installs. A container host taking the fix only for its containers' base, a machine that handed it back, and one on a newer Ubuntu build never hold it; a machine whose download failed is waited for; apt refusing the source on two runs in a row is a failure. Twice the soak with the fix not held everywhere is a "person needed" email naming who is waited for. A site other sites upgrade from (getjoinery) mirrors its upstream's channel through the same runner (`PackageFixChannel::mirror()`): it fetches it, verifies it as a machine does, fetches and checks the archives it names, and serves it only when it is `wide=yes` and its serial is higher. A soak failure withdraws the build and tells a person.

**Named test sites.** A publisher whose own machine should not be the one a fix is tried on names other sites in `/var/lib/joinery-package-fixes-build/test-sites` (root's to write: one host per line, `#` for a comment; a line that is not a host, or the publisher's own host, stops the run with the reason). Every issue carries the names in `CHANNEL` as `testsites=<host>[,<host>]`, under the signature, and the set is issued again when the names change. Every mirror fetches its upstream's `channel/CHANNEL` each run to see whether it is named, and nothing more unless it is. A mirror that reads its own host there (`webDir`) also serves its upstream's `wide=no` set, at `channel/` only (`PackageFixChannel::mirrorTested()`): its own machine and the machines that fetch from it take the fix while it is tested, and its `channel-wide/` stays the last set every machine has, so a site mirroring it gets nothing early. The publisher's own machine takes `channel-wide/` (`install_package_fixes.sh`), and none while no set has been served there. The script tells the publisher as `PackageFixAuto::role()` does: the site's `root_node` setting names its own `webDir` and `config/agent_signing_key` is there. A site that passes releases on signs with a key of its own and is a mirror. The soak is then judged on the named sites: a named site's machine holds the soak though its `channel_role` is `mirror`, the publisher's own machine is left out, any other machine that passes releases on is left out as before, and a named site that no server on the dashboard reports as (`mgn_site_url`), or whose server has not reported in a day, is waited for and named in the run's message, so nothing goes to every machine untried. Writing the file while a fix is being tested puts the publisher's own machine back on Ubuntu's build of that package until the fix goes to every machine. The machines that fetch from a named site report to that site, not to the publisher, so a failure on one of them opens an incident there and does not withdraw the build. The Fleet Security page says who the test servers are.

**Withdrawing.** The Fleet Security page lists the channel's fixes with a **Withdraw** button each (level 8); the runner takes the request on its next run (only a build the set offers) and issues it to every machine at once: while another fix soaks, the set every machine has, less the withdrawn build, goes `wide=yes` first, then the whole set `wide=no`. A withdrawn build goes back to the one every server had before it, when there is one, else to Ubuntu's. A withdrawn version is never offered again; the next build goes above every revision used. A withdrawn build's fixes are not tried again on their own: **Try again** beside it (level 8, `server_manager_package_fix_retry`) has the runner forget that package's attempts and build it afresh at the next revision, to the test machines first, for when what pulled it back had nothing to do with it. A package whose build stopped for a person has its own **Try again** on its row (the same setting, with `stopped` in place of a version): the runner forgets that package's stopped attempts and builds them on its next run, without waiting for the day to change. Once a build above the withdrawn one is out (testing, or on every server), the page stops listing the withdrawal; the channel's `WITHDRAWN` keeps it, so machines still refuse that build.

**A recipe** is `maintenance_scripts/install_tools/fixes/<source>/`: `RECIPE` (`state=active|none`, `ubuntu_source=<source> <version>`, `dsc_sha256`, `revision`, `cves`, `changelog_from`, `date`, `test`, and optionally `test_skip`, test folders, or single test files below one, left out of the package's own suite; the format is in `fixes/build.sh`) and `patches/NNNN-<name>.patch`, each naming its upstream commit on an `Origin:` line, and optionally its fingerprint on `Joinery-Fingerprint:` lines. When a recipe changed since it last published, publish builds it (`PackageFixPublisher`) in a 26.04 build root at `/var/lib/joinery-package-fixes-build/resolute`, which the owner makes once, as root, on the publishing box:

    sudo bash maintenance_scripts/install_tools/fixes/build_root.sh create

**Disk.** A build writes from 1 GiB to over 10 (glibc) under `/var/lib/joinery-package-fixes-build` and gives it all back when it ends. It keeps 5 GiB of the disk free, the fixed floor of the node's own disk alarm. Before it writes anything, a build is refused unless the machine has, above that floor, the most that source's last build held at once (`needs/<source>`, measured as the largest drop in free space while it ran; 2 GiB for a source never built there), and the refusal says what it needs and what the machine has. A build that brings free space under the floor is stopped, its files are removed, and the most it held plus 2 GiB becomes that source's need. Either way the runner shows the package as needing a person, with that reason: disk space is the operator's. A build that was stopped or killed (a `systemctl stop`, a reboot) can leave its folder (`run.<pid>`) behind; the next build clears it first, and `sudo bash maintenance_scripts/install_tools/fixes/build_root.sh clean` clears it at once.

`build.sh` fetches Ubuntu's source at the recipe's version (the `.dsc` must have the recipe's hash), applies each patch with no fuzz, adds a changelog entry `<version>+joinery<N>` naming the CVEs, builds every binary of the source with its own test suite (less any `test_skip` folders and files: php8.5's recipe leaves out the MySQL tests, which no node uses and whose fake-server tests each wait out a 60-second timeout, and two tests that each build a 2 GiB string, more than the publishing box holds) as an unprivileged user under fakeroot (`joinery-pkgbuild`, under a number `build_root.sh` names, one no account, group or process of the publishing box has, since a build root shares the box's account numbers), in a throwaway overlay of the build root, and refuses its output unless every binary carries the new version and `changelog_from`'s `.deb` carries the new entry, or links, link after link through the binaries of the same build, to the sibling's that does (every php8.5 binary links to `php8.5-common`'s). Before the build starts it refuses a `changelog_from` that the source's `debian/control` does not name, or does not build on this architecture. It records each patch's fingerprint in the archive's `FIXINFO`: up to three of its added code lines (white space made one space; tests, docs and comments last or left out) found nowhere in Ubuntu's base source, or, where no line alone is distinctive, three lines in a row of the patched code. A patch with neither, and no `Joinery-Fingerprint:` line, is refused. The archive, `joinery-fix-<source>-<version>-<arch>.tar.xz`, is a flat repository (Origin and Label `Joinery-Fixes`, Suite `resolute-joinery`) published under `static_files/fixes/`; publish writes one line per active recipe into `fixes/ACTIVE` and commits it with the release, so the signed manifest covers it. A recipe whose CVEs Ubuntu's tracker already shows released stays in, with a line saying so: each machine decides from Ubuntu's own build, and a person retires the recipe (`state=none`). A recipe whose files changed since its version was published is refused until its revision is bumped. A build the cache at `/var/lib/joinery-package-fixes-build/out` already holds for the same version and recipe files, left by a publish that stopped after it, is reused. A build owed and not done refuses the release. A build never holds the build lock past its end: whatever its tests leave running in the build root is stopped. A site other sites upgrade from fetches and serves the archives its received `ACTIVE` names while it applies the release, before the swap (`PackageFixPublisher::serveReceived()` from `upgrade.php`): the support bundle in its new tree sends container hosts for them at once, so they are served before it goes live, and one that cannot be served stops the upgrade with nothing deployed. Its republish then finds them served. A person's recipe reaches machines through the channel: the runner issues the set again once a publish has written it into `fixes/ACTIVE`, to the test machines first.

**Machines.** Housekeeping, on every machine (a developer's box included), and the hourly security check run `install_package_fixes.sh converge`. A box that issues or mirrors the channel, by role (it holds the release signing key, or its site has `upgrade_server_active`), takes its own served copy in `static_files` only, and none before its runner has served one. Any other box never reads a local folder and looks at every fix server below, each checked as a release is (`utils/verify_package.php` where the copy has a site, `joinery-agent verify-package` on a container host, agent 1.129.0+), and keeps the highest serial that verifies at `/var/lib/joinery/package-fixes/channel/` when it is not lower than the one in force: an old channel replayed never undoes a withdrawal. A server's `CHANNEL` file is read first, and a server at or behind the serial in force is settled by it, its other files not fetched. A server behind is said in a warning only when no server offers the serial in force or a newer one; a mirror that has not caught up while another holds the serial in force is not news. A machine that has never taken one refuses a channel issued before its tree's release. The channel's `ACTIVE` is then the set, or, before the machine has taken one, the release's `fixes/ACTIVE`. A build `WITHDRAWN` names that is installed here is recorded (`rollback_due`), and `install_package_fixes.sh rollback`, which the hourly check runs after converge under a 30-minute bound (as does `install_security_updates.sh`), installs it back down, non-interactive and with no stdin (`apt-get install --allow-downgrades`): to the fix the set still offers for that source, else Ubuntu's newest -security build, else Ubuntu's newest in any pocket. An archive that cannot be downloaded is `source_refused` 2 (`fetch_failed` in the host report), told apart from apt refusing its source (1). For each `ACTIVE` line whose source the machine has installed, or that a container host's site containers' base installs (php8.5, postgresql-18, apache2, openssl), it fetches the archive (this tree's own `static_files`, then the site's upgrade server, its `upgrade_source` setting, where the release and its `ACTIVE` came from, then the management node its agent joined, then `UPGRADE_SERVER` or getjoinery.com), keeps it only when the hash is `ACTIVE`'s, unpacks it under `/var/lib/joinery/package-fixes/<source>/<version>/`, lists it in `/etc/apt/sources.list.d/joinery-fix-<source>-<version>.list`, runs `apt-get update` against that list alone when the list or the fix's index changed since the last update that read them, or apt no longer offers the build (a record of that update, `.apt_read`, sits in the fix's own directory; a list apt refuses is removed and reported; apt busy leaves it in place for the next run), and pins every binary in it at priority 1001 (`/etc/apt/preferences.d/joinery-fix-<source>.pref`). While any fix is listed, `/etc/apt/apt.conf.d/52joinery-package-fixes` allows the `Joinery-Fixes` origin for automatic updates, which otherwise set the pin aside. A machine already on a newer Ubuntu build of that source is left unpinned (`ahead_of_build`), and that build's changelog says whether it carries our fixes. The hourly check counts a package from the `Joinery-Fixes` origin as a critical security fix, whatever its name, and installs it at once.

**Handing back.** Each run, for each fix in place, when Ubuntu's `-security` pocket offers the `changelog_from` binary at a version newer than the recipe's base, that `.deb` is downloaded and its changelog read, the entries newer than the base. A changelog, or a whole doc directory, that links to a sibling binary's is read from that sibling, link after link, each downloaded at the same version and built from the same source: Ubuntu's `postgresql-18` and `libpq-dev` link to `postgresql-client-18`'s, which links to `libpq5`'s. When every CVE of the recipe is named there (by id, or in a combined form such as `CVE-2026-109618_109619`), Ubuntu's source for that version is fetched too: `apt-get source --download-only` from the same `-security` pocket, against private package lists with a `deb-src` line signed by Ubuntu's archive key, leaving the machine's own lists alone. Its packaging, and upstream's tarball when the upstream version moved, must carry every fingerprint line of every patch. The tarball is plain source, so a line of it starting `-` (an SQL comment in a test) is code, not a line a patch removes; `build.sh` reads Ubuntu's base source the same way when it picks fingerprints. Then the pin is removed and Ubuntu's build installs. A CVE unnamed in the changelog, or whose patch's code is not in the source, keeps the pin (`ubuntu_lacks`), and a changelog or source that cannot be read keeps it too (`unreadable`). A machine never lifts its pin on the tracker's word. The verdict is kept per source and Ubuntu version, so each build is read once, and read again when how a build is read changed since (the script's `READER_VERSION`).

**Site containers.** A container host builds the base with the fixes it pins now (`install_package_fixes.sh pinned --base`): each one's directory, list and pin, and the origin drop-in, are copied into the image at their final paths and stay there, and the image is labelled `joinery.package_fixes`. A pin below a version the fresh Ubuntu image already has is dropped in the image rather than downgrading it. `site_refresh.sh check` marks the base due for a fix when the label differs from what the host would build now, so the host replaces its sites at once; a Postfix fix never counts, since the base holds no Postfix.

**Seeing it.** The host report's `package_fixes` carries the channel serial the machine took and lists each fix with its version and whether it is installed, handed back, held because Ubuntu's build lacks a CVE, ahead of our build, or refused by apt. The fleet security page shows each in words, and a refused one is red.

Tests: `tests/integration/package_fix_build_gate.sh` (a fixture source package built, real apt reading the result, and what `build.sh` refuses), `tests/unit/package_fix_publisher_test.php`, `tests/integration/install_package_fixes_gate.sh` (converge and hand-back against a fixture root), the package-fix cases in `security_check_gate.sh`, `host_housekeeping_gate.sh`, `host_report_gate.sh` and `site_refresh_gate.sh`, `plugins/server_manager/tests/upstream_fix_watch_test.php`, `package_fix_channel_test.php` (issue, verify, tamper, mirror, replay), `package_fix_auto_test.php` (the runner, every collaborator standing in), `upstream_fix_finder_test.php` and `package_fix_recipe_writer_test.php` (fixture repositories and sources).

### Distribution Architecture

Updates are distributed as separate archives:
- **Core archive** (`joinery-core-X.XX.upg.zip`) - Main application without themes/plugins
- **Theme archives** (`theme-THEMENAME-X.XX.upg.zip`) - Individual themes
- **Plugin archives** (`plugin-PLUGINNAME-X.XX.upg.zip`) - Individual plugins

This allows:
- Independent versioning of themes and plugins
- Selective updates (update core without touching themes)
- Smaller download sizes for incremental updates
- Third-party theme/plugin distribution

---

## Quick Reference

### install.sh

**Location:** `/var/www/html/joinerytest/maintenance_scripts/install_tools/install.sh`

Universal installer for Docker and bare-metal deployments. Supports `--themes` flag to download published themes/plugins from the upgrade server after site creation (packages whose manifests have `included_in_publish: true`).

**Full documentation:** [Installation Guide](installation.md)

---

### build_dev_from_source.sh

**Location:** `/var/www/html/joinerytest/maintenance_scripts/install_tools/build_dev_from_source.sh`

> **Note:** This script is functional but not recommended for production. Use `upgrade.php` for production deployments. `build_dev_from_source.sh` is suitable for development environments where git-based deployment is convenient.

```bash
# Basic deployment
./build_dev_from_source.sh joinerytest

# Verbose mode (recommended)
./build_dev_from_source.sh joinerytest --verbose

# Disable auto-rollback for debugging
./build_dev_from_source.sh joinerytest --norollback

# Manual rollback
./build_dev_from_source.sh joinerytest --rollback
```

**Features:**
- Git-based deployment from repository
- Pre-deployment validation (PHP syntax, bootstrap tests)
- Automatic rollback on failure, by the script's own exit trap in shell: the failed code is kept as `public_html_failed_<time>`, and `public_html_last` is put back together with the `maintenance_scripts` kept in `public_html_last/.release_last`. The database is not rolled back: a rollback after `update_database` started says so
- Preserves packages marked `receives_upgrades: false`
- Composer integration and database migrations

---

### upgrade.php

**Location:** `/utils/upgrade.php`

**Web Usage:** an upgrade source answers `?serve-upgrade=1` (what it offers, as JSON) and `?serve-verify-key=1` (its release verification keys). Any other browser request is sent to the Updates page (`/admin/admin_updates`, below), where an update is asked for and watched.

**CLI Usage:**
```bash
# Basic upgrade
php /var/www/html/joinerytest/public_html/utils/upgrade.php

# Verbose mode
php /var/www/html/joinerytest/public_html/utils/upgrade.php --verbose
```

**Features:**
- Downloads packages from upgrade server (configured via `upgrade_source` setting)
- Downloads core, themes, and plugins as separate archives
- Pre-deployment validation via DeploymentHelper
- Preserves packages marked `receives_upgrades: false`
- Enhanced rollback (preserves failed deployments with timestamps)
- Database migrations and composer integration
- **Install history** — every command-line run that takes the upgrade lock writes a `ReleaseInstall` row (`rin_release_installs`) as it exits: the version it started from, the version it was installing, and the outcome — `installed` (with the core and agent commits and the log entry the release's statement names), `refused` (a verification refusal: every `upgrade_abort` title that starts `Upgrade refused`), `rolled_back` (with the step), or `stopped` (anything else, with the reason). The Updates page lists them. Recording never changes a run's outcome; a failure to record is one line in the transcript.
- **Declared-dependency install** — after the file swap, installs any PHP extension the new code declares (root `composer.json` `ext-*` + plugin `requires.extensions`, resolved by `utils/list_dependencies.php --apt`) and reloads web PHP. Then runs the core host installers and every active plugin's declared `host_installer` via `_plugin_installers_start.sh` so new host requirements land with the deploy. Both need root, which every run has: the agent's `apply_update`, a `docker exec`, an operator's shell, and the Updates page's request, which the **host converger** (below) carries out as root.
- **The host converger** (`specs/implemented/host_converger.md`) — a root timer every site install leaves behind (`install_host_converger.sh`, a core host installer: a systemd timer where PID 1 is systemd, a `cron.d` entry otherwise) that runs `_plugin_installers_start.sh --when-changed` every minute. Nothing runs until the deployed `VERSION`, the runner, its installers or the set of active plugins changes, or a PHP-FPM version arrives or leaves, then everything converges; once a day regardless. A change waits while a package run (apt, dpkg, unattended-upgrade) is under way, for up to a day; a queued root request does not. A tick while an upgrade of the site is running (it holds the upgrade lock, § *The upgrade lock*) does nothing: the upgrade runs the installers itself once its tree is finished, and a tick in between would converge a half-installed tree. A full run of a site's installers that comes out clean (the upgrade's, `run_plugin_installers`, a container start) is a converge: it records the stamp and last run a converging tick would, from the hash taken before it started, so the tick after an upgrade runs nothing. A run with a failed or refused installer, an unreachable database or a failed request records neither, and the next tick converges. Each installer's lines end with one of their own saying how long it took (`core installers: host_housekeeping.sh took 14.2s`, `plugin installers: mailbox took 15.0s`), never added to the `: ok` or `WARNING` line, which the plane and the agent match whole. Every other tick first holds the agent running: under systemd, an agent that is stopped, or whose unit is not enabled, is started and enabled within the minute, on a site and on a machine with no site alike (`agent_running_hold`). Every tick also removes the temporary files PHP left in `/tmp` (`php_temp_sweep`): a request PHP ends before the page starts leaves its uploaded files there, and nothing else removes them in a site container. A file goes only when a PHP-FPM pool's user owns it, its name is PHP's own (`php` and six or more letters and digits), it is an hour untouched and no process has it open; the tick says how many it removed and how much they held. The sweep bounds how long `/tmp` stays full after such requests stop; it does not keep `/tmp` from being filled inside the hour. A pool that sets its own `upload_tmp_dir` or a private `/tmp` is not swept. Every run records `cache/host_converger.last`; a converger silent for a day is named in the admin header (`HostConvergerNotice`) and in VaultHealth with the reinstall command. A permissions sweep that fails leaves `permissions_failed` (when it began) in the site's root-owned state directory until one succeeds; ten minutes on, the admin header and VaultHealth say so, because the web server's account may then be able to change the site's code. On a managed node the same job any `apply_update` or `run_plugin_installers` runs reinstalls it; an unmanaged box that will not open a shell can pair to a management node for that one job.
- **One runner at a time** — whatever invoked it (the timer, a cron tick, `install.sh`, `upgrade.php`, an agent job, an operator's `sudo`), the runner holds a kernel `flock` from before its first change to the host until it exits: as root on `/run/joinery/host-installers.<site>.lock`, a file only root can create, so nothing the web user can do blocks a run. After taking it the holder writes its pid and start time (UTC unix) into the file. A run that finds the lock held waits for it, ten minutes at most (`flock -w`; long enough for a full converge or an upgrade's installer run, far under the service timeout below), then takes it and does its own work, its record replacing the holder's; the timer's tick holds the lock for about a second, so a run that lands on a tick waits a moment and runs. A run started from inside the holder itself (the upgrade a root request runs under the host converger, which calls this runner again with the lock's descriptor inherited) can never take the lock, so it does not wait: it says `the run that started this one holds the runner lock, so this run does nothing` and exits 0, and the converger, whose stamp was taken before the request ran, converges the changed release on its next tick. Only when the wait runs out does it print one line — `another run holds the lock (pid N since T) - waited 600s`, or `holder unknown` when the record is unreadable — record nothing, and exit 0. The lock cannot go stale: a kernel flock dies with its holders, and a run that reaches its end unlocks it, whatever program an installer left running with the descriptor it inherited. A run killed half way leaves the lock with the installer it had started, so the next run waits for that one to finish. A hung installer holds it for as long as it lives; the timer's oneshot service carries `TimeoutStartSec=1h`, and systemd's default `KillMode=control-group` kills the installer and its children together, releasing the lock.
- **One installer** — `_plugin_installers_start.sh --only=<name>` runs that one core installer (a name from `CORE_INSTALLERS`; anything else is refused with exit 2 before the lock is taken) under the same lock, and nothing else: no converge stamp, no `host_converger.last`, no PHP extensions, no plugin installers, no root requests. It prints the same transcript lines as the full run, and an installer that fails still exits 0, so a caller reads the transcript and checks the host, never the exit code. (On a [site whose code the web server could write](#a-site-whose-code-the-web-server-could-write) it runs nothing and exits 1.) This is the path an agent's `host_converge` word takes on a site.
- **One plugin's installer** — `_plugin_installers_start.sh --only-plugin=<plugin>` runs one active plugin's declared `host_installer`, and nothing else, through the same checks a full run applies (path inside the plugin, root put it there, [the release's own copy](#root-runs-a-plugins-file-only-out-of-the-releases-own-copy)). A name that is not a plugin identifier, or `--only-plugin` beside `--machine`, `--when-changed` or `--only`, is refused with exit 2; a plugin that is not active, or declares no installer, is refused in the transcript. This is the path an agent's `run_installer plugin:NAME` takes. From the browser, the Plugins page's **Run setup again** queues a `run_plugin_installer` root request, which the converger carries out in its own request loop (see the [Plugin Developer Guide](plugin_developer_guide.md#host-setup-the-last-install-run-and-run-setup-again)).
- **The site's own files** — `site_housekeeping.sh`, a core installer, writes the site's `/etc/logrotate.d/joinery-{site}` and, on bare metal, its `/etc/cron.d/joinery-{site}` entry, each only when absent; `_site_init.sh` calls it at install. The logrotate file rotates the site's `error.log`, `access.log`, task log and converger log; `access.log` is renamed and Apache reloaded gracefully rather than copied, since a log left for months is gigabytes and a copy needs that much free disk. A logrotate file that is one of the platform's earlier renderings (each is listed in the script) is rewritten from the template, so an existing site picks up a change to it; any other file is the owner's and is left alone. `host_housekeeping.sh` likewise writes `mpm_event.conf`, the journal cap and the PHP-FPM `php.ini` (rebuilt from `php.ini-production`) when absent, from `_host_files.sh`, the definition `install.sh` uses too. Absent-only, so an owner's tuning survives every converge; the agent's `reclaim_managed_file` moves one aside (keeping a dated copy) and runs its owner to put it back.
- **The quiet state** — a site is quiet while root's `/etc/joinery/sites/<site>/state` exists, holding `quiet copy` (a dormant copy; only `install.sh site --dormant --copy-of=ID` writes it) or `quiet switchover` (a source frozen for a switch-over; only `sysadmin_tools/site_quiet.sh on`, the agent's `site_quiet` word, writes it). The runner reads it first, right after taking the lock, whatever mode it was given: while it exists, the runner asserts the quiet measures, records `quiet-copy` or `quiet-switchover` in `host_converger.last`, keeps no converge stamp, and runs no installer, core or plugin, and no root request. The minute's tick is the converger's own entry, which a converging run writes: a site born quiet (a dormant copy in a container, whose first start is its first run) has none, so a quiet run that finds no entry installs it (`install_host_converger.sh`, from a root-owned file) and nothing else. The measures are the machine's, in `install_tools/_site_state.sh`, and no line of the site's own code asks about them: (1) the nftables table `inet joinery_site_state` rejects every outgoing connection from the web user and from Postfix's own client except over loopback, loaded from `/etc/joinery/sites/<site>/quiet.nft` by `joinery-site-state.service` at boot (before Apache, cron and Postfix) and again on every run, so a table deleted by hand is back within the minute, and a rule that cannot be rendered whole is never written — root is not blocked, so the agent and a restore still reach the network. The table has no exception for backup data. The words that move it on a quiet site run as the web user (a copy's download, `copy_stage`; a frozen source's final backup, `backup_run`; the site census, `site_census`, which asks the file bucket about a sample of offloaded files), and the agent carries their connections itself: for as long as one runs it is an HTTPS proxy on loopback, handed to the word in `https_proxy`, that connects only to port 443, only with that run's credential, only to the hosts the word names where it names any (`copy_stage` names the hosts of its signed links), and never to the machine itself or a private address. It closes with every connection it carries when the word returns, so nothing the word started keeps a way out; (2) `conf-enabled/joinery-quiet-<site>.conf` answers every request on every host with a 503 — under `copy`, a secret cookie (set by `/.joinery-look/<secret>`, the secret in `look_secret`, root-only) lets the owner look, and under `switchover` everyone gets the maintenance page; (3) the site's `/etc/cron.d` file, and certbot's if there is one, move into `held/` and nothing writes them back; (4) certbot's timer is off; (5) every Postfix `smtpd` service answers 4xx (`smtpd_client_restrictions=defer` on its master.cf entry), so senders keep their mail and retry. `held/` records what quiet took away — the cron files as they were, whether certbot's timer was on, each smtpd service's own setting — and clearing puts back exactly that. A source frozen for a switch-over whose address moves by DNS **forwards** while resolvers let go of it (`site_quiet.sh forward ADDRESS`, the agent's `site_quiet` word with `forward`): `/etc/joinery/sites/<site>/forward` names the copy's address, the drop-in proxies every request there over https with the copy's certificate checked against the site's own name (the ACME challenge path over http, so the copy can be issued one), and the table lets the web user reach that one address on 80 and 443; in a container the host's table lets it (`site_quiet_host.sh forward SITE ADDRESS`). `site_quiet.sh on` stops forwarding, and clearing removes it. `site_quiet.sh off` clears `quiet switchover`, and clears `quiet copy` only with `--copy-promoted`, which the agent passes only once the machine holds the node id recorded in `copy_of`. Once the state file is gone, a run that finds the measures still in place clears them, and with no stamp the first run after the state clears converges in full: the cron file is written if none came back, and every installer runs. On bare metal one site is on a machine, so a quiet site is a quiet machine. In a site container (either engine's marker; specs/site_container_engine.md D9) the machine's measures are its host's: the host keeps its own record, `/etc/joinery/sites/<site>/quiet` on the host (`copy`, written only by the dormant install; `switchover`, by the `site_quiet_host` word), and `sysadmin_tools/site_quiet_host.sh` loads the same table into the site's own network namespace, refusing every account but the container's root (`meta skuid != { 0, BASE }`), where the site, holding no `CAP_NET_ADMIN`, cannot change it. The site container engine's OCI hook (`/etc/containers/oci/hooks.d/joinery-site-quiet.json`, at `createRuntime`) loads it before a recorded site's first process and stops the start when it cannot; host housekeeping installs the hook and asserts every recorded site's table on each run. The container keeps measures 2, 3 and 5 itself, with no boot unit, nftables or certbot timer of its own; its start command asserts them before cron and Apache start, and a cron file it could not hold stops the start. The host lifts a copy's table (`site_quiet_host.sh off`) only once the copy's own state file is gone; a switch-over's is lifted first on the way back, while the site still shows its 503. A copy's host record is written once, by its install, through the host's installed copy of the script, and a site its host records quiet is never rebuilt.
- **A machine with no site** — `_plugin_installers_start.sh --machine` is the runner on a host that has no site tree: a Docker host, a relay. Its root is the agent's verified support bundle (`/opt/joinery-agent/tree`, whose layout is a site root's; `--site-root=` overrides it for a fixture), its name is `host` (so root's lock is `/run/joinery/host-installers.host.lock`), and its set is `HOST_INSTALLERS` — `host_housekeeping.sh`, `host_swap.sh`, `render_vhost.sh` (the proxy vhost of each container site, see [Apache Vhost](#apache-vhost)) and `install_host_converger.sh`, each called as `<installer> --machine ROOT`. Nothing a site has and a bundle does not runs: no question whose the code is, no permissions pass, no secrets, no release keys, no PHP extensions, no plugin installers, no certificate summary, no root requests. `--when-changed` hashes the bundle's stamp beside the tree instead of `VERSION`, and root keeps the stamp and last-run record under `/var/lib/joinery/host`, which a bundle refresh does not replace. `--only=` under `--machine` names a host installer only; a site name is refused with exit 2. The mode is an argument, never derived from where the copy lives. The machine's timer (`install_host_converger.sh --machine ROOT`) runs the entry point with `--when-changed --machine --site-root=ROOT`, logs to the journal on a host with a data root (`/var/log/joinery/host_converger.log` on one without), has no path unit (no web user queues a root request there), and leaves a unit a site already owns alone. This is the path an agent's `host_converge` word takes on a siteless machine, and what the agent runs once on its own when a new support bundle lands, whether its management node sent it or `install.sh docker` installed the release's own (`joinery-agent bundle install`).
- **Graceful handling of missing archives** — if a theme or plugin archive returns 404, the upgrade warns and skips it instead of aborting. The core upgrade and all other themes/plugins proceed normally. A summary of skipped items is shown at the end.
- **Post-deploy smoke test** — after the new code is in place and migrations have run, the **`deploy` test tier** runs against it. A failure restores the previous release as one unit — `public_html` from `public_html_last`, and the `maintenance_scripts` and `RELEASE_MANIFEST(.sig)` the deploy replaced from `public_html_last/.release_last`, where the deploy keeps them before it touches either — and preserves the broken tree for diagnosis. The site root never holds one release's manifest over another's code, so the agent, which verifies every script it runs against that manifest, can still run `upgrade.php` and take the node forward. This is the first thing on the node that reads a line of the code being installed. The tier takes a couple of seconds, is entirely reads, and asks only whether the code runs on this machine — every deployable PHP file compiles, the core classes load, every active plugin's bootstrap loads, the database answers, the declarative manifests parse, and the site returns a page over HTTP. See [The deploy tier](#the-deploy-tier) below for why it is not `safe`. The rollback returns the code but **not** the schema, because migrations ran first; schema changes are additive so the previous code normally runs against them, but the output says plainly that this is a recovery rather than a clean undo, and the node should be upgraded forward rather than left there.
- **Site-root `maintenance_scripts/`** — the core archive carries `install_tools/` and `sysadmin_tools/` alongside `public_html/`, and the upgrade syncs them into the site root after the deploy swap and before `fix_permissions.sh` runs, so a release applies as one piece rather than with its own tooling a version behind. The previous copy, with the previous manifest pair, is kept under `public_html_last/.release_last` first (`DeploymentHelper::keepPreviousRelease`), so a rollback restores them with the code; it shares the backup's lifecycle — cleared before a deploy, removed after a completed one, never archived. The sync compares by content (`rsync --checksum`), because the staged files carry the publishing box's timestamps while the node keeps its own and a same-size edit can otherwise look unchanged. It does not delete wholesale: a node can legitimately hold scripts the archive does not ship. What it removes is exactly the files a release stopped shipping — each `maintenance_scripts/` path the previous release's signed `RELEASE_MANIFEST` (still at the site root when the sync runs) lists and the new one does not. Two scripts retired before signed manifests existed, `install_tools/deploy.sh` and `install_tools/_reconcile_stock_assets.sh`, are removed by name for now. A file no release listed is local and stays. The removal runs after the release has passed its deploy tier, so an upgrade that rolls back removes nothing. `*.sh` are made executable afterwards. A failed sync is a warning, not an abort — `public_html` is already live — and it says explicitly that the node's backup, restore and permission scripts are still the previous version.

**Plugin refresh scope:** the upgrade download loop iterates **plugins present on disk** (every `plugins/*/plugin.json`) that the source publishes, plus every plugin whose manifest says `is_system: true`, and attempts an archive fetch for each. Plugins published by the source succeed; plugins not in the source's catalog 404 at the upgrade endpoint (they were never packaged because they have `included_in_publish: false` — see [Package Distribution Flags](#package-distribution-flags) below) and are skipped via the warning path above. Uninstalling a plugin marks its row `uninstalled` and root removes its directory, so an uninstalled plugin is not re-downloaded on subsequent upgrades — the operator's removal sticks, and a sync that finds no directory registers nothing. Conversely, a new upstream plugin won't auto-appear on existing sites; the operator gets it via the admin Plugins page (install a plugin already on disk) or a plugin upload.

**A site other sites upgrade from takes everything its source publishes.** A release-serving site such as getjoinery passes on the packages its release holds, and it can only pass on a package that is on its own disk, installed there or not. So when `DeploymentHelper::servesReleases()` is true (an upgrade server that has published at least one release, the same condition under which its `?serve-upgrade` answers), its upgrade downloads every plugin and theme the source publishes, installed there or not, and the transcript names the ones it did not have. They land on disk only: the sync registers them, nothing is activated, and no tables are created. A package of the release that is missing from such a site's disk refuses its publish, since each downstream site running that package would keep its old copy (marked `stale`) against the new core; upgrading the site again fetches it. A site publishing for the first time has only the packages its source offered it, and passes on those: the publish names the ones it does not have.

**A plugin or theme whose files are missing comes back with the release.** The upgrade also downloads each published one that the site has a row for, not uninstalled and with `receives_upgrades` on, and has no folder of (`extensions_to_download()`); the transcript names it. A plugin's records waited for it, and the sync after the deploy switches it on again if a missing folder is why it was off ([Plugin Developer Guide](plugin_developer_guide.md), the uninstall section). An upgrade stops before it changes anything when the active theme is neither on the site nor in the download, and says whether the source has it.

The two distribution flags on the plugin's manifest govern the distribution pipeline: `included_in_publish` controls what `publish_upgrade.php` packages (publisher-side), while `receives_upgrades` controls what `DeploymentHelper` preserves across a deploy swap and what `_reconcile_upgradable_assets.sh` re-downloads on container boot (customer-side). The upgrade-time refresh loop itself no longer *filters* by either flag — it just tries everything installed and lets the endpoint's response be the source of truth for whether a given plugin is in the publisher's catalog.

**Download Flow:**
1. Fetches available upgrade info from upgrade server
2. Downloads the core archive (`joinery-core-X.X.X.tar.gz`), unpacks it into a staging folder made new for the run, and verifies its signature (below)
3. Refuses it when it is older than the release the site runs (below)
4. Downloads the archive of each theme and plugin it is taking (*Plugin refresh scope* above), one at a time: each is unpacked in a folder of its own, verified there, and only then moved into staging
5. If a theme or plugin archive is unavailable (404), or does not hold exactly the one folder asked for, logs a warning and continues; the site keeps its own copy
6. Validates the staged tree, and brings in what the site keeps of its own
7. Checks the whole staged tree once more, as the last thing before the site changes
8. Performs deployment with rollback protection

**Staging is the run's own.** Every run, the re-run after a self-update included, removes what is at `upgrades/` and makes the folder new: root writes it and everyone may read it. It removes the folder whole however it ends, a refusal and a fatal error included (`upgrade_claim_staging()`); a run turned away because another holds the lock has made none and touches nothing. What a killed run leaves, the next one removes first. `DeploymentHelper::unpackArchive()` unpacks every archive, here and for a marketplace install: what comes out belongs to root and nobody else can write it, whatever owners and modes the archive names, and an archive that holds anything but files and folders is refused.

#### What root verifies before a deploy

Every archive the publisher ships carries a signed listing of its files: `RELEASE_MANIFEST` (the sha256 of every shipped file, paths relative to the site root) and `RELEASE_MANIFEST.sig`, an Ed25519 signature over it. A node holds the public key(s) in `config/release_verify_keys` — root's, 0644, one base64 key per line. Until the node has recorded its trusted set (below), the host converger writes it on every tick from the agent bundle's `manifest.json` in the tree (`signing_public_key` and `release_keys`), and `install.sh` from `<upgrade source>/utils/upgrade?serve-verify-key=1` on a box whose tree ships no bundle; the upgrade writes it from the same bundle when it finds none. `serve-verify-key` answers, on the publishing box, with the release keys its repository lists (`release_keys/release/`), and on any other site with the set it holds.

`PackageSignature::verify()` (`includes/PackageSignature.php`) reads the pair back and answers with one verdict. `signed` means the signature verifies against a key in the file, every file present is listed with a matching hash, and every listed file is present. Everything else is its own verdict with a sentence: `unsigned` (no manifest or signature), `unknown_key` (signed by a key this node does not hold), `no_keys` (no usable key on this node), `tampered` (a file's bytes differ from its signed hash), `extra_file` (a file, a symlink, or a folder with no file in it, beside the signed set), `missing_file`, `unreadable` (not the format the publisher writes, a manifest describing a different directory, or a signature file holding anything but one signature), `unauthorized_keys` (a logged release that changes the keys this node trusts without being signed by the keys allowed to change them). Paths a manifest never lists — `.git`, `cache`, `logs`, `uploads`, `backups`, `specs`, `.claude`, `node_modules` anywhere; `config` and `vendor` at the site root only; `.gitignore` and the manifest pair themselves — are neither required nor counted against a package in a live tree. An empty folder is not asked about when a whole site's core is checked. Nor, when a whole site is checked (`verifyTree()`), is an agent file at the top of `public_html` that no manifest lists (`CLAUDE.md`, `GEMINI.md`, any plain name ending in `.md` the Agent Files page may write, `PackageSignature::AGENT_FILE_PATTERN`): the site wrote it, and nothing runs it. A plugin's own `vendor/` and `config/` are listed and checked.

**A fresh archive** (staging during an upgrade, an upload, a marketplace download) is checked with `fresh`: a file on one of those paths is `extra_file`, since an archive has no reason to carry one. The one allowance is the core archive's `config/default_Globalvars_site.php`, which must be the listed `maintenance_scripts/install_tools/default_Globalvars_site.php` byte for byte. The publisher tars every archive without those paths, and with no folder but those its files are in; the core archive alone also carries `public_html/theme` and `public_html/plugins`, empty (`PackageSignature::EMPTY_IN_CORE`).

**The release log.** A node that holds `config/release_log_required` installs only releases written to Sigstore's public log: `signed` also needs the package's `RELEASE_STATEMENT` to verify offline against keys the node already holds — `config/release_statement_keys` (P-256, one base64 key per line) and `config/transparency_log_keys` (`<origin> <base64 key>` per line). The statement's envelope, its log entry, the log's checkpoint and the inclusion proof are all checked, the statement must record this manifest (`PackageSignature::statementSubject()`), and every `RELEASE_STATEMENT` the manifest lists must be that statement. Anything less is `unlogged`. The statement's `key_chain` is walked in memory, from the keys held, before the manifest's signature is checked, so a node that missed the release carrying a new release, statement or log key still verifies. A repository that lists no statement key and no log key (`release_keys/statement/`, `release_keys/log/`) publishes signed releases that are not logged: its agent is built holding neither key, so its nodes never require the log. A site that has logged a release is refused that state, since its nodes do.

**The trusted set and its authority.** The release and statement keys a node trusts are one set, the one the last release that changed it installed; each statement names, beside the keys it installs (`keys_installed`), its `authority`: the release and statement keys allowed to sign the next change (`release_keys/authority` in the repository; without that file, every listed key). A statement from before the field has the whole set as its authority. Walking the chain, a link that does not verify under the statement keys held adds nothing; one that installs the set already held adds the log keys it installs; one that installs a different set replaces the set only when its statement is signed by a statement key of the authority held, and otherwise adds nothing. The manifest's signature is then checked against the release keys the walk ends with. A release whose own set differs from that one must be signed, statement and manifest, by keys of that authority, or it is refused whole as `unauthorized_keys`. So a key is retired by a release, signed by the authority, that leaves it out, and once the authority has moved to new keys the old ones cannot change the set back. A manifest signed by a key the node has retired is `unknown_key`, and says the key is retired. The set a verdict leaves comes back on it (`trust`, and `keys_proven['trust']` for the node's own key files) with any log keys the walk proved; the root callers — the upgrade, `install_extension.php`, `verify_package.php`, the extension manager — write them (`PackageSignature::persistProvenKeys()`): log keys appended, the set replacing `config/release_verify_keys` and `config/release_statement_keys`, and recorded in `config/release_trust` (the set, its authority, the release that set it, and the keys it dropped, kept only to name them). An installer writes the log keys at the verdict, before it installs, and the set only once the code is in place — the upgrade after its deploy tier passes, `install_extension.php` and the extension manager once the package is placed — so an upgrade that rolls back keeps the set its code is signed under; a set an installer did not write, root's next verify of the live tree writes: `verify_package.php --tree`, the code check each housekeeping tick on a host that refuses unsigned code, writes the live core's set, and the plugin installers' run, at least daily, writes each plugin's. The verifier itself never writes. Log keys are Sigstore's, not ours, and only ever grow. The release-log checks live in `includes/TransparencyProof.php`, which is not in the self-update set (the re-run after a self-update is one-shot); a node whose live tree lacks it loads the staged copy, as root, only after its sha256 matches the core archive's signed listing. An upgrade that keeps a plugin with a host installer and no release statement (a local fork from before the log) says in its transcript that the installer will not run on a node that requires the log. The agent's self-update makes the same checks on its own next binary, against keys compiled into it and kept under `/etc/joinery-agent/` (Server Manager overview, agent self-update).

The host converger writes `config/transparency_log_keys` from the bundle's `log_keys`, and `config/release_statement_keys` from its `statement_keys` until the node holds `config/release_trust`: from then the release and statement keys are that record's, changed only by a verdict, never by a bundle manifest any installed release could have put in the tree. It creates `config/release_log_required` once it holds a key of each kind — never before, since a node required to check the log with nothing to check it by would refuse every release. It never removes the file. A fork owner publishing their own releases opts out by creating `config/release_log_optional` by hand; nothing writes it, and the verifier ignores one that anyone but root or the tree owner could have written. These files and `config/release_trust` are pinned root:root 0644 by `fix_permissions.sh`, and a trust record anyone else could have written is not read.

The upgrade verifies at every point where bytes would otherwise move from the archive into the live tree, and before anything reads them:

- the **core archive**, as a whole, right after extraction into staging and before the self-update copies any of its files into live;
- the same on **the re-run** after a self-update, which unpacks the archive again into a staging of its own;
- **each theme and plugin archive**, in the folder it was unpacked in and before it goes into staging, with the listing required to describe exactly `public_html/theme/<name>` or `public_html/plugins/<name>`;
- the **whole staged tree**, right before the swap (`upgrade_verify_whole_stage()`): the core against its listing, each downloaded package against its own, and in `theme/` and `plugins/` nothing but those and what this run copied from the live site (`copyPreservedToStaging()`'s `kept`), which need not be ours.

Any verdict but `signed` — `unlogged` included — aborts with `Upgrade refused: … verdict: <name>: <why>` and nothing is deployed. `upgrade_source` therefore chooses where a verified archive is fetched from and nothing more: pointing it elsewhere gets a refused upgrade, not somebody else's code running as root. The origin (`root_node`) upgrades from nothing and aborts before any of this. The same verifier gates `install_extension.php` — a marketplace download is verified in a root-owned working directory before it replaces `plugins/<name>`, and a staged upload after the copy out of staging. A plugin that is not in the upgrade source's catalog installs by name from the files already on disk only when they verify; the publishing box, which holds `config/agent_signing_key`, trusts its own tree.

**A release older than the one the site runs is refused**, whatever version the upgrade source or the site's database names: the `VERSION` inside the verified archive is compared with the live tree's own (`upgrade_refuse_older_core()`), on every run, before a file of it goes live. The same version is a reinstall and goes on. To go back on purpose a person runs `php utils/upgrade.php --force-upgrade --confirm-downgrade`. A release that names no version is refused too; a site whose own `VERSION` cannot be read is upgraded with a warning.

**A theme or plugin from a newer release than the downloaded core ends the upgrade before the deploy.** The core downloads first and the themes and plugins after it, so a source that publishes in between hands over parts of two releases. Each theme and plugin, once verified, is compared with the core waiting in staging, whose `VERSION` is aside in `VERSION.until-deploy` (`upgrade_refuse_newer_than_core()`): "The upgrade source published release 0.8.811 while this upgrade was downloading … Start the upgrade again." A package of an earlier release goes on. An install by name or from an upload is held to the site's own release ([Plugin Developer Guide](plugin_developer_guide.md#a-package-from-a-newer-release)).

#### Deployment self-update (read before editing `upgrade.php`)

A release can change the deployment tooling itself, so before deploying anything the upgrade compares five files between the staged archive and the live site:

```
utils/upgrade.php
utils/update_database.php
includes/DatabaseUpdater.php
includes/DeploymentHelper.php
includes/PackageSignature.php
```

Any that differ are copied to live immediately and the pipeline re-executes from the start, so a release is applied by its own tooling rather than by the previous version's. The comparison runs from the fully staged tree, after the whole archive has verified; nothing is copied out of an archive before that.

**All five move as one set, never individually.** They call each other, so refreshing a subset produces a new file running against an old API — which is the same breakage the self-update exists to prevent, arrived at from the other direction.

**The rule this imposes:** during that window the new `upgrade.php` is running against the **old** core — every file outside the set of five is still the previous release. Anything those five call must therefore already exist on the oldest site expected to upgrade, or travel inside that same set. The verifier is the one member that can be absent on the re-run (a node whose previous release predates it): `upgrade.php` then loads `includes/PackageSignature.php` from the staged release for that run and says so, which is the same trust the previous `upgrade.php` placed in the archive when it copied the deployment files out of it.

Calling a newly added core method from `upgrade.php` is the specific way this breaks, and it breaks hard: the re-run hits an undefined method and aborts *before* it can deliver the file that defines it. Every retry aborts identically, and the node needs files copied in by hand.

Two things guard against it. `isUpgradeServer()` lives on `DeploymentHelper` rather than a general core helper, so `upgrade.php`'s dependency travels with it. And `upgrade.php` calls it behind `method_exists()`, so a site that somehow reaches the re-run with an older helper degrades to "not an upgrade server" for one pass instead of fataling. Write new call sites the same way: **guard any deployment-set call whose target was added in the same release.**

**The re-run is one-shot, which constrains the set itself.** The first pass runs the old release's list and the re-run runs the new one; if the re-run finds a file still differing, it refuses to run again. So a file can join the set only in a release that does not also change it (the re-run must find it identical). `includes/TransparencyProof.php`, the release-log checks the verifier calls, is outside the set for that reason: on the re-run the verifier uses the live copy, or loads the staged one only after its hash matches the signed listing. Until it joins the set, a release must not change `TransparencyProof`'s methods in a way the new `PackageSignature` relies on — the re-run would call the old file and fail on every node.

**Only the re-run skips the download.** The re-exec carries `JOINERY_UPGRADE_RERUN=1`, and that run alone takes the core archive already in `upgrade_archives/`, which its parent has just downloaded; where it is gone, or the source names another by then, it downloads. It takes nothing else over: the parent removes its staging before the re-run starts, and the re-run unpacks and verifies for itself. From the self-update check until the deploy, the staged `VERSION` waits beside staging (`upgrades/VERSION.until-deploy`), because the theme and plugin archives, and then the live packages the deploy keeps, are merged into staging in that window. A staging that carries `VERSION` is therefore the verified core archive and nothing else, including for an older `upgrade.php` the agent has put back after a run was killed.

**The re-run tells its parent when it completed.** When it reaches "Upgrade Complete", the re-run writes `JOINERY_UPGRADE_DEPLOYED_MARK` (a file beside the upgrade lock, in root's own folder), and the parent then keeps the deployed files. With no mark, and the live `VERSION` still the one it started from, the parent puts the five files back and removes the staging folder. `VERSION` alone cannot settle this: a release reinstalled at its own version (`--force-upgrade`, to repair a node's files) leaves it unchanged.

**Dashboard surfaces (Server Manager):**

On any node detail page (`/admin/server_manager/node_detail?mgn_managed_node_id=N`), the **Updates** tab exposes:

- **Apply Update** — single-site action, queues one `apply_update` job for that node.
- **Upgrade All Sites on This Host** — fans out to every enabled, non-deleted node sharing the same `mgn_host`. Queues one independent `apply_update` job per sibling (so a per-site failure doesn't affect the others), then redirects to the Jobs page. To skip a specific site in the bulk run, disable it (`mgn_enabled = false`) via its node detail page first.

---

### publish_upgrade.php

**Location:** `plugins/server_manager/includes/publish_upgrade.php`
**Access:** Requires the Server Manager plugin to be active. Command line only, run as root by the site's own agent or by root's request queue; a web request to the file is answered 404 and no route names it. The Upgrades page that files a publish is superadmin only (permission level 10).

**Preferred usage:** Use the **Publish Upgrade** form on the Server Manager dashboard (`/admin/server_manager`). Enter release notes and submit — the plugin dispatches a `publish_upgrade` job to the management node's own agent, which builds all archives as root. On the site that writes new releases the same click first queues a job in which that agent builds itself from the agent's source, so the publish runs under the newest agent; **Update agent** on the Upgrades page queues that job alone, with no release (see *The agent of the site that writes new releases* in the [Server Manager overview](../plugins/server_manager/docs/overview.md)). The management node is a node of itself for this: on its own Management Node page (`/admin/admin_management_node`) it connects to its own URL, and the request is approved at the top of its own Server Manager dashboard — no shell involved (`sudo /usr/local/bin/joinery-agent join --management-node=<own URL>` files the same ask from a terminal). The form says so when that has not happened yet.

**Auto-notes.** With the Joinery AI plugin active, an **Auto-notes** button under the release notes box (on the Upgrades page, and in the node page's **Publish Release on This Node** form when that node is this site) asks the model Joinery AI selects for this site (its selection policy, under its monthly token ceiling) for a few short lines for a general audience, and puts them in the box to edit before publishing. A site that mints its own version summarizes the commits since the release it last published — core commits after that release's recorded core commit, agent commits after its agent commit, without the `Release x.y.z` commits. A site that republishes what it received summarizes the release notes of the upstream releases it carries: it asks its upgrade source (`utils/upgrade?serve-release-notes=1&after=<the newest version it published before>&through=<the version it runs>`) for the notes of each release in that range; ahead of Apply and publish, `through` is the newer version the apply brings in. Nothing is saved until the form is submitted (`ReleaseNotesDrafter`, action `server_manager/release_notes_draft`).

A publish ends by queuing a `run_plugin_installers` job on the management node's own paired agent, so the host installers a release ships (the parser jail launcher, the agent artifact, a plugin's services) converge on this machine the way an upgrade converges them on every other node; the management node's tree is the source and is never upgraded, so nothing else would run them here. A site that republishes the release it received queues nothing: its upgrade ran them. A site that writes its own releases and has no agent of its own is told the one command to run.

The agent runs only scripts that match the signed release manifest, and a publish is what signs that manifest, so the one file the button cannot carry is the publisher itself. After an edit to `publish_upgrade.php`, the first publish runs from a shell under sudo (below); it signs the changed publisher into the new release and the button works again. The form detects this state and shows the command.

**CLI usage** (root, because the signing key at `config/agent_signing_key` is `600 root:root`):
```bash
sudo /usr/bin/php plugins/server_manager/includes/publish_upgrade.php "release notes here"
# Auto-detects the next version number
```

A publish that runs as root gives every file it creates the owner and group of the file's parent directory before it exits, so the tree is left as it was found apart from the new release.

**A root publish does not run the Go compiler.** The Go binaries (above) are compiled by the repository's owner, the account `ReleaseCommit::repoOwner()` names and git already runs as (`GoBinaryPublisher::buildAccount()`): the toolchain fetch and each `go build` run as that account through `runuser`, from an empty environment and in a session of their own, with the downloaded toolchain and the build caches in that account's own `~/.cache/joinery/<name>/`, which root never writes and checks, with the folders above it, is the account's and closed to everyone else. The compiler writes its output there too; root copies the file's bytes into the tree (`takeBack()`: a plain file of that account's with one name, opened and checked to be the file it looked at) and the account removes its own. Each toolchain line of the publish output ends `compiled as <account>`. Without `runuser` and `setsid`, with no home directory for the account, with a repository whose owner cannot be told, or with one the web user owns, the build fails and the release is refused; it is never compiled as root instead. A publish that is not root builds as the account that runs it, in that account's own cache. Where root owns the repository, root compiles, in `/var/lib/joinery/build/<name>/`, and the line says `compiled as root`.

> **Note:** The legacy location `utils/publish_upgrade.php` still exists for backward compatibility during the Phase 1 transition. It will be removed in a future release once all remote nodes have been upgraded.

**Features:**
- Creates separate archives for core, themes, and plugins
- Core archive excludes theme/ and plugins/ directories
- Each theme/plugin with `included_in_publish: true` gets its own versioned archive
- Prevents overwriting existing versions
- Refuses a release whose tree fails its tests (see Publish refusals below)
- Automatic cleanup on failure
- Registers upgrade in stg_upgrades table

**Output Archives:**
```
static_files/
├── joinery-core-3.26.upg.zip        # Core application
├── theme-falcon-3.26.upg.zip        # Falcon theme
├── theme-default-3.26.upg.zip       # Default theme
├── plugin-bookings-3.26.upg.zip     # Bookings plugin
├── plugin-controld-3.26.upg.zip     # ControlD plugin
└── ...
```

**Component version integrity:**

Each publish records a per-release snapshot of every published component's `(version, tree_hash)` in `upg_upgrades.upg_component_state` (JSON, keyed by `themes`/`plugins`). The snapshot of the most recent release row that carries one is the **baseline** for change detection; rows without a parseable snapshot are skipped, so an aborted publish never poisons the baseline. When no prior snapshot exists, the run re-baselines — records everything, bumps nothing.

The `tree_hash` is a deterministic, git-independent SHA-256 of the component's working tree (`.git/` and `.gitignore` excluded). The manifest (`theme.json` / `plugin.json`) is hashed with its `version` member removed, so the hash measures content-minus-version.

Per component, before archiving, the publisher applies a four-way decision against the baseline entry:

1. **No baseline entry** — first publish of this component: record as-is, no bump.
2. **Manifest version higher** — raised in the manifest already: respect and record.
3. **Manifest version lower** — record and archive as-is, with a warning line in the publish summary naming the component and both versions. Not aborted: a backward component version has no destructive effect at publish time, and any resulting `depends` violation is caught fail-closed at activation.
4. **Manifest version equal** — compare hashes. Equal → unchanged, carry the entry forward. Differ → **auto patch-bump** the manifest's `version` (targeted string edit, no reformatting) and archive under the new version.

Auto-bumped manifests are ordinary working-copy edits — the publish summary lists them so the maintainer can commit the change, the same workflow as the core `VERSION` file. The first two numbers of a version move only on the owner's instruction (see [Component Versioning](plugin_developer_guide.md#component-versioning)); auto patch-bump is the floor that keeps archive filenames honest when a content change ships without a raised third number.

**Publish log:**

Every publish writes the full text of its run to a file `publish-{version}-{YmdHis}.log`, outside `public_html` so it is not web-served: in `/var/lib/joinery/sites/{site}/publish_logs/` when root runs it, which is how the management node's agent and a root request do, and in `{site root}/logs/publish/` when a developer does. The log is written by a shutdown handler rather than at the end of a successful run, so a publish that exits early — a refusal, a `die` on a missing prerequisite, a fatal error — is captured too. Those are the runs worth reading: a stage that reports a problem through the publish summary and continues leaves no other trace once the page or terminal is gone. The header records the version, whether the run was CLI or web, and which account it ran as; a fatal error is appended to the end. The newest 20 logs are kept and older ones removed on each publish. A successful run names its log path as the last line of the summary.

**Publish refusals:**

These conditions stop a publish before anything is written — no VERSION change, no archives, no release row:

1. The requested version is lower than the one already in the `VERSION` file.
2. `LICENSE.md` is missing or empty (every archive carries the license text).
3. A default install bundle names a plugin this release cannot carry.
4. **The release fails its own tests.** The publisher runs the `deploy` tier (every deployable file compiles, the core classes load, the database answers, the manifests parse, the site answers over HTTP — seconds, all reads) — see [The deploy tier](#the-deploy-tier). Where the publishing site has a **release staging site**, the tier runs there, on the commit being released: publish copies the commit's `public_html/`, `maintenance_scripts/install_tools/`, `maintenance_scripts/sysadmin_tools/` and root license files into it and runs that copy's own test runner, so the pages are served by Apache from the code that ships, and a file another session has left half-edited in the working tree neither refuses the release nor hides a file the commit lacks. Without one, the tier runs on the working tree. The staging site is `<site root>_test`, served by the rendered vhost's test-site block as `test.<domain>`. `maintenance_scripts/dev_tools/setup_release_staging.sh`, run once as root, makes it: its config requires the site's own config (the same database) and overrides only the paths, `webDir` (`http://test.<domain>`) and `protocol_mode` (`http`), and it answers 127.0.0.1 and ::1 only, since the vhost is plain HTTP on every address. Publish uses the directory only when its `config/release_staging` marker is present, so a real companion test site there is never written to. The development tiers are not a publish precondition: they are the developer's working loop and pre-checkin gate ([Testing](testing.md#what-each-tier-costs)), and the publisher runs as root inside the plane's own `publish_upgrade` primitive, where they cannot run. Per-suite PASS lines are left out of the publish output; failures, skips and the summary are kept. There is no flag to skip the gate: the fix is the failing test or the code it caught.
5. This box holds agent source newer than the bundled agent artifact and the rebuild fails, or the agent source's version is one this box's own agent rolled back because it did not keep running here (see [Server Manager](../plugins/server_manager/docs/overview.md)).
6. A Go program a plugin ships prebuilt cannot be built: the mailbox plugin's relay sealer, the mail_apps plugin's mail gateway, or the dns_filtering plugin's DNS program or Caddy (`GoBinaryPublisher::PLUGIN_PUBLISHERS`). A program is built only when its source has changed since the binaries here were made; the Caddy build takes about 900 MB of memory.

---

### publish_theme.php

**Location:** `plugins/server_manager/includes/publish_theme.php`, served at `/admin/server_manager/publish_theme` (and the legacy `utils/publish_theme.php`). No session is asked for: the catalog and the downloads are public.

```
# Catalog, read by the marketplace and upgrade.php (&site=DOMAIN scopes audience-limited entries)
https://yoursite.com/admin/server_manager/publish_theme?list=themes
https://yoursite.com/admin/server_manager/publish_theme?list=plugins

# The published archive of a theme or plugin, at the version its live manifest names
https://yoursite.com/admin/server_manager/publish_theme?download=falcon
https://yoursite.com/admin/server_manager/publish_theme?download=bookings&type=plugin

# Redirect to the newest core archive
https://yoursite.com/admin/server_manager/publish_theme?core
```

A download serves the archive `publish_upgrade.php` wrote to `static_files/themes/` or `static_files/plugins/`, byte for byte. Only publish builds an archive; a version with no published archive is a 404, and the endpoint never cuts one from the live directory.

---

## How It Works

### Deployment Flow

```
1. Download each archive, extract it into a folder of its own, and put it into the staging directory
2. PackageSignature verifies every archive against config/release_verify_keys, before its files are used, and the whole staged tree once more right before step 7
3. DeploymentHelper validates:
   - PHP syntax on all files
   - Plugin class loading
   - Bootstrap/core components
4. DeploymentHelper preserves packages marked `receives_upgrades: false`
5. Add the new release's missing tables and columns while the old code serves (`DeploymentHelper::schemaAhead`)
6. Read each kept plugin against the replaced plugins it is built on, and each replaced one against the kept (`DeploymentHelper::readCompatibility`)
7. Backup current installation to public_html_last/
8. Give the staged tree the executable set's modes (directories and `*.sh` 755, other files 644), switch off the plugins step 6 found (`utils/plugin_compatibility.php --off`), then deploy the staged tree to public_html/ behind a holding serve.php that answers 503 while the code moves
9. Keep the previous maintenance_scripts/ and RELEASE_MANIFEST(.sig) under public_html_last/.release_last, then sync the staged maintenance_scripts/ into the site root (files the release stopped shipping are removed once it passes its deploy tier)
10. Fix permissions (`fix_permissions.sh --production`: the code to root at 755/644, the data to www-data)
11. Run composer_install_if_needed.php, which runs `composer install` when a library in `vendor/` is not as composer.lock has it (composer under umask 022), then fix permissions again, so what composer installed is owned and moded like the tree
12. Run database migrations (update_database.php)
13. Run the deploy test tier against the new code
14. Remove installed composer packages the release no longer needs (`utils/composer_prune.php`, as root): copy vendor/, install the lock into the copy, swap it in with `mv --exchange`, then reload web PHP

If ANY of steps 1-13 fails → Automatic rollback of the whole previous release (public_html, maintenance_scripts, the manifest pair). Steps 6 and 8's switch-off never fail an upgrade
```

**The upgrade runs plugin code as the web user.** An upgrade is root's, and four of its steps load plugin code (data classes, migrations, sync hooks): the schema added ahead of the swap (step 5), the database update (step 12), the theme and plugin sync that follows it, and the switch-off before the swap (step 8), which runs plugins' `deactivate.php`. Each builds its command through `DeploymentHelper::asWebUser()`, which runs it as `www-data` when the upgrade is root and leaves it alone when it is not. A machine with neither `runuser` nor `su`, or with no `www-data` account, fails the step and says why: it never falls back to root. Root's staging directory is one the web user can read and not write. A migration or hook therefore has the web user's reach: the database, and the site's `cache/`, `uploads/` and `logs/`, never the code tree. The switched command starts with a clean environment (`DeploymentHelper::WEB_USER_ENV`), so nothing in root's reaches it. The install keeps the same rule: a container's start command (`_site_start.sh`), a bare-metal install's first database update (`_site_init.sh`) and `build_dev_from_source.sh` run `update_database.php` as `www-data`; the plugin bundle tool fetches as root and hands each plugin's install and activation to a child running as `www-data`; the email setup tool runs as `www-data`. A package a container start finds missing is fetched by `utils/install_extension.php --files-only`, which puts only a signed package in the tree and runs no database step.

**Bringing the libraries a release was built with.** Step 11 compares every library of the shipped `composer.lock` with `vendor/` (`ComposerValidator::behindTheList()`): its version, the reference of its archive, and whether its folder holds anything. Any difference starts `composer install`, which exchanges only what differs. Listed folders with nothing in them are taken away first, since composer counts a folder that is there as installed.
- **A library `composer.json` names** must be right, or the upgrade rolls back: the code calls it directly.
- **Any other library** never costs a site its upgrade. When the install fails and changed nothing (no network, no composer, a full disk), the upgrade goes on with the libraries it has and prints which ones it could not bring. The next upgrade tries again. Until then the site's `composer` health check is unmet and names them, on the site and on its management node.
- **An install that broke off half way** (a library's folder gone or empty, or composer's own files changed) is run once more, since a rollback does not put `vendor/` back. When that fails too the upgrade rolls back.

**Removing composer packages a release no longer needs.** Step 14 runs only after the last rollback point. A rollback restores the old code but not `vendor/`, so removing a package any earlier would leave old code loading a package that is gone. `ComposerValidator::pruneUnneededPackages()` compares the installed packages with the shipped `composer.lock` (the site's `vendor/` is core's alone; a plugin ships its libraries in its own `vendor/`).
- **Copy, install, swap.** It copies `vendor/` to `vendor.prune-new`, runs `composer install` into the copy, checks the copy loads, gives it `vendor/`'s owner and modes, and swaps it in with `mv --exchange -T`, so `vendor/` never stops loading.
- **Checking the swap.** A per-run marker in the copy proves the swap; where `mv` cannot exchange, it does two renames.
- **A `vendor/` that is a mount point** (every site container mounts it from its own volume) cannot be renamed. There the copy's composer autoloader files replace the live ones one by one, each by a rename inside `vendor/`. After the opcache revalidation interval the removed packages are deleted, so `vendor/` never names a file that is gone. The update is refused when the copy's autoloader class differs from the live one's, and when the copy holds a library `vendor/` does not, since only the autoloader files and lists are carried over.
- **Failure.** A prune that stops leaves `vendor/` as it was and is a warning, never a rollback. If a crash between the two renames leaves only `vendor.prune-old`, the host converger's next tick renames it back.
- **When it runs.** It needs root and is level-triggered: every later upgrade finds nothing to remove and returns at once. `ComposerValidator::validate()` warns "Packages not needed by this code" until an upgrade run as root removes them.

### Directory Structure

```
/var/www/html/{site}/
├── public_html/              # Current live installation
├── public_html_last/         # The previous code, during an upgrade (for rollback)
├── public_html_failed_*/     # The most recent failed deployment (timestamped)
├── upgrades/                 # Staging: the downloaded release, extracted; there only while an upgrade runs
├── upgrade_archives/         # The downloaded archives: made new and empty by each upgrade that downloads, emptied by a successful one
└── static_files/             # Published upgrade packages; on a management node, also the core archive of each
                              # release it upgrades to, kept for copies of its sites onto a host and pruned by
                              # the same retention (server_manager's utils/keep_applied_archive.php, run by the upgrade as
                              # the web user with the archive on its standard input; UpgradeRetention)
    ├── joinery-core-X.X.X.tar.gz
    ├── themes/THEMENAME-X.X.X.tar.gz
    └── plugins/PLUGINNAME-X.X.X.tar.gz
```

The code is swapped by moving, not copying: the live tree's contents move into `public_html_last/` and the staged tree's contents move into `public_html/`. On one filesystem each move is a rename. A successful upgrade removes `public_html_last/` and every `public_html_failed_*`; a rollback keeps only the newest failed tree, removing older ones. User data (uploads, static_files, backups, cache, logs, config, vendor) lives beside `public_html/`, never in it, so an upgrade never copies it. Staging and the archives stay beside the code and out of `uploads/`: user data may be on another filesystem (the data root, `/srv/joinery`), and a staged tree there would be copied into place file by file instead of renamed.

`public_html/` is never without its `serve.php`, which every request is rewritten to (`DeploymentHelper::swapLiveTree()`). A holding script takes its place first, by `rename()`, and answers `503` with `Retry-After` and a page that reloads itself. The rest of the tree then moves out and in around it, and the release's own `serve.php` replaces it last, again by `rename()`. php-fpm's opcache looks at a replaced file again only after `opcache.revalidate_freq` seconds, so the swap waits that long, plus a second, after each `rename()`: no worker runs the old code while it moves out, and none answers with the holding script once the deploy tier asks for the new code. opcache tells a replaced file by its modification time, to the second, so the holding script is dated a second before both real scripts. Visitors see the holding page for about six seconds per upgrade. A run killed while holding leaves the holding script live and the real one beside it as `.serve.php.held`; the next run keeps that one as the previous release's. A run killed after the old code had left, and run again, has no previous release left to keep, because a run clears `public_html_last/` first. A rollback refuses a `public_html_last/` with no real `serve.php` and keeps the code that is live.

The new code serves from the moment it is moved in, so two things are done to it first. Its tables and columns are added while the old code still serves: `DeploymentHelper::schemaAhead()` runs the staged tree's own `utils/update_database.php --schema-ahead`, which creates missing tables and adds missing columns, core and active plugins, and nothing else. Type changes, keys, constraints, indexes and migrations wait for the full run in step 12. The staged tree finds its site's settings and Composer packages beside it, so the site's `config/` and `vendor/` are lent into the staging directory as links for that one run. The release's own `config/`, which carries `default_Globalvars_site.php` for `install.sh`, is set aside for the run and put back after it. The staged tree's own `cache/` and `logs/` are not lent, so nothing it builds reaches the live site. A lock it cannot get within five seconds is given up rather than queued in front of live requests, and a pass that does not complete costs only its head start, since step 12 adds the same. The old code never asks for a column it does not know about. The staged tree is also given the modes `fix_permissions.sh` gives the executable set, so the PHP pool can read it the moment it serves. Only the owner is left to step 10.

Before downloading, an upgrade checks for free space in the deploy root measured from the size of the live code tree: three times that (the archives, the staged copy, and a failed copy if it rolls back), and never less than 500 MB.

A container site has a `deploy` volume, mounted at `/var/www/html/{site}/deploy/`. Where it exists, an upgrade keeps its staging (`deploy/upgrades/`), its archives (`deploy/upgrade_archives/`), the previous code (`deploy/public_html_last/`) and a failed deployment's code (`deploy/public_html_failed_*`) there instead, and checks for free space there. The volume is outside the site's disk allowance on a shared host, so a site at its allowance can still be upgraded, and none of it lands on the container's capped writable layer (`DeploymentHelper::deployRoot()`; `utils/upgrade.php` applies the same rule itself, since it updates ahead of that class).

**Archive Naming Convention:**
- `joinery-core-X.XX.upg.zip` - Core application (no themes/plugins)
- `theme-{name}-X.XX.upg.zip` - Individual theme archive
- `plugin-{name}-X.XX.upg.zip` - Individual plugin archive

---

## Package Distribution Flags

Themes and plugins carry two independent boolean flags in their manifests
(`theme.json` / `plugin.json`) that control distribution. Both default to `true`
when missing, and they govern different sides of the pipeline:

**Example manifest (theme.json or plugin.json):**
```json
{
    "name": "controld",
    "version": "2.1.0",
    "description": "ControlD DNS management plugin",
    "receives_upgrades": true,
    "included_in_publish": true
}
```

- **`receives_upgrades`** — *customer-side, deploy preservation.* If `true`, the
  on-disk copy is replaced from the upgrade payload during a deploy swap. If
  `false`, the live copy is preserved across the swap and `_reconcile_upgradable_assets.sh`
  will not re-download it (nor, whatever the flag, one whose row says `uninstalled`). Mirrored to the database column
  `thm_receives_upgrades` / `plg_receives_upgrades` so the admin UI can
  toggle it; uploaded packages are auto-set to `false` so a deploy doesn't
  wipe them.
- **`included_in_publish`** — *publisher-side, packaging filter.* If `true`,
  `publish_upgrade.php` puts this package into the upgrade archive and
  `publish_theme.php`'s catalog endpoint advertises it. If `false`, it is
  skipped. Manifest-only — there is no DB column and no admin UI for this
  flag, since it has no meaning on a customer site.

If a manifest is missing, it's auto-generated with both flags `true`.

---

## update_database Behavior

### Advisory Lock

`update_database.php` uses a PostgreSQL advisory lock (`pg_try_advisory_lock(99999)`) to prevent concurrent runs. If a second process tries to run while one is already in progress, it exits immediately with "already running." The lock is released automatically when the database connection closes.

### Halt on Migration Failure

Migrations stop on the **first failure** — subsequent migrations are skipped. Fix the failing migration and re-run `update_database.php` to continue.

### Migration `test` Semantics

Each migration has an optional `test` SQL query that returns a row with a `count` column. The runner interprets it as:

- **`count > 0` → migration is skipped** (already applied)
- **`count = 0` → migration runs**

This works naturally for INSERT-style migrations — test whether the row already exists:

```php
// Insert a row — skip if it already exists
$migration['test'] = "SELECT count(1) as count FROM emt_email_templates WHERE emt_name = 'my_template'";
$migration['migration_sql'] = "INSERT INTO emt_email_templates (emt_name, emt_body) VALUES ('my_template', '...')";
```

> **Note: do not use migrations to seed `stg_settings` rows.** Setting names and defaults are declarative — see "Declarative Settings (no migration)" below.

**Drop-table migrations require inverted logic.** If you test for the table's presence the same way, the migration is skipped *while the table still exists* — the opposite of what you want. Use a `CASE` expression to flip the sense:

```php
// Drop a table — run while table is present, skip once it's gone
$migration['test'] = "SELECT CASE WHEN EXISTS(
    SELECT 1 FROM pg_tables WHERE tablename = 'old_table' AND schemaname = 'public'
) THEN 0 ELSE 1 END as count";
$migration['migration_sql'] = 'DROP TABLE IF EXISTS public.old_table CASCADE;';
```

The `CASE` returns 0 while the table exists (→ run) and 1 once it has been dropped (→ skip). The `DROP TABLE IF EXISTS` makes the migration idempotent — safe to run even if the table is already gone.

### Declarative Settings (no migration)

Setting names and defaults are declared, not migrated. Every `update_database` run reseeds them via `Setting::seed_declared()`, which uses `INSERT ... ON CONFLICT (stg_name) DO NOTHING` — existing rows are never overwritten, only missing ones are filled in.

- **New core setting** → add an entry to `public_html/settings.json` with a sensible default. Reseeded automatically on existing sites; included in `joinery-install.sql` for fresh installs.
- **New plugin-owned setting** → add an entry to the plugin's `plugin.json` under `settings`. Seeded by `PluginManager::syncSettings()` when the plugin is activated.
- **Changing the default value of an existing setting** → edit `settings.json` (or `plugin.json`). Existing sites keep whatever value they have (ON CONFLICT DO NOTHING). If you also need to *correct* a wrong value on existing sites, add an UPDATE migration with a tight WHERE clause (e.g. `WHERE stg_value = '<old default>'` so admin overrides aren't trampled).

**INSERT-into-`stg_settings` migrations are deprecated.** They duplicate what `seed_declared` already does, drift from the declarative source, and clutter migration history. UPDATE/DELETE migrations against `stg_settings` remain a valid tool — only INSERT-only seed migrations are off-limits.

The same principle applies to core admin/profile menu rows (declared in `public_html/admin_menus.json`) and plugin menu rows (declared in `plugin.json` under `adminMenu` / `profileMenu`).

### Column Defaults

A `default` in `$field_specifications` is enforced in both layers. `SystemBase::save()` applies it to unset fields on a new model row, and the updater declares it on the column itself — at table creation, on `ADD COLUMN` (Postgres backfills existing rows), and reconciled under `--upgrade` when a declared default is absent from the live column — so raw-SQL inserts get the same value the model path gets. The reconcile pass only *adds* missing defaults: a live default that differs from the declaration is reported as a drift warning and left unchanged, and a live default with no declared counterpart is left alone.

### Index Management

`update_database` reconciles ordinary (non-unique) indexes from the data class the same way it reconciles unique constraints. Declare an index and the run creates it; remove the declaration and a cleanup run drops it.

**Two declaration surfaces.** Plain btree indexes — the common FK / filter-column case — are declared inline in `$field_specifications`:

```php
'ord_usr_user_id' => array('type' => 'int8', 'index' => true),                 // single column
'cal_subject_type' => array('type' => 'varchar(32)', 'index_with' => array('cal_subject_id')),  // composite, in order
```

Anything beyond a plain btree goes in a table-level `$index_specifications` array:

```php
public static $index_specifications = array(
    array('columns' => array('cal_subject_id'), 'where' => 'cal_delete_time IS NULL'),   // partial
    array('columns' => array('prd_attributes'), 'method' => 'gin'),                       // method override
    array('columns' => array('LOWER(usr_email)')),                                        // expression
    array('columns' => array('usr_email'), 'unique' => true, 'where' => 'usr_delete_time IS NULL'), // partial-unique
);
```

Each entry: `columns` (required, array of bare names or SQL expressions), optional `method` (default `btree`), optional `where` (partial predicate, stored verbatim), optional `unique`.

**Division of labour.** Whole-table uniqueness stays with `unique` / `unique_with` (real `UNIQUE` constraints — FK-referenceable, read as constraints). Uniqueness scoped by a predicate, or over an expression, uses an `$index_specifications` entry with `unique => true` — a partial unique index expresses "unique among active rows," which a plain constraint cannot. The two never describe the same index.

**Naming.** Managed indexes get a deterministic, 63-char-safe name that is a complete fingerprint of the definition (columns and order, method, predicate, uniqueness), ending in the reserved suffix `_idx` (plain) or `_uidx` (unique). **Those suffixes are reserved for system-managed indexes — never hand-create an index ending in `_idx` / `_uidx`.** Because the name is a fingerprint, changing a definition produces a different name: the run creates the new index and a cleanup run drops the old one. There is no in-place recreate.

**Flag gating.** Create-missing runs when `cleanup || upgrade`; drop-obsolete runs only when `cleanup` — identical to unique constraints. So in plain `upgrade` mode a changed definition creates the new index immediately but leaves the stale one until the next `cleanup` run; the stale index is redundant, never wrong. A unique index whose data contains duplicates (scoped by its partial predicate when present) is skipped with a warning, never failing the run. Indexes are made before migrations, and a migration is often what clears such duplicates, so a run that skipped one tries the index pass again once its migrations are done (the `INDEXES (after migrations)` step); only data still in the way leaves the index for a later run.

**Drop safety.** The obsolete-drop pass only touches an index when all three hold: its name carries the reserved suffix, it does not back a constraint and is not a primary key, and it is not in the class's declared set. Primary keys, constraint-backing indexes, and hand-made indexes are never dropped.

### Plugin Tables

The core table pass (`runCoreTablesOnly`) runs with `include_plugins => false`; plugin schema is managed by `PluginManager` (`DatabaseUpdater::runPluginTablesOnly()`), which core cannot enumerate on its own. `update_database` touches plugin schema at two points:

1. **Before migrations** — `PluginManager::syncTables()` creates missing tables and adds missing columns for every active plugin's data classes, and does nothing else. It runs after the core table pass (a plugin table may reference a core one) and before the migrations step, so a migration that reads or writes a new plugin column finds it on the first run.
2. **After migrations** — the Plugin & Theme Sync step runs `PluginManager::sync()`: the same additive pass again (a no-op by then), then column modifications, unique constraints, indexes, foreign keys, plugin migrations, deletion rules, menus and settings.

Plugin tables are also synced on plugin activation and from the admin Plugins page ("Sync with Filesystem").

### Agent File Regeneration

After migrations and plugin sync, `update_database` regenerates DB-managed agent files (`CLAUDE.md`, `GEMINI.md`, etc.) from the `agf_agent_files` table — the table is the source of truth, the on-disk files are generated output. Only rows previously written to disk (`agf_last_written_time IS NOT NULL`) are regenerated, so a never-written customer baseline row stays dormant until the customer opts in.

A drift guard protects out-of-band edits: if a target file on disk was changed since it was last written (its sha256 no longer matches `agf_last_written_hash`), the row is **skipped with a warning** rather than overwritten. Resolve a skipped row from `/admin/admin_agent_files` — writing from there prompts for confirmation and backs the on-disk copy up as `<filename>.old` before overwriting. See `specs/implemented/agent_files_management.md` for the full design.

### Agent File Upgrades (Customer Baseline)

The `default_agents_template.md` file ships inside the upgrade tarball. When `update_database` runs it compares the template's normalized SHA-256 against each Customer baseline row's `agf_template_baseline_hash`:

| Row state | Result |
|---|---|
| Baseline hash is null (pre-feature install) | Skipped — no surprise updates |
| Hash matches template | Already up to date, no action |
| Row content matches new template | Admin hand-applied the update; baseline hash bumped silently |
| Row content unchanged from its baseline | **Auto-upgraded** in place; new content and hash written; regeneration step picks it up |
| Row edited *and* template changed | A **candidate row** is created (or rolled forward if one already exists) |

The candidate appears in `/admin/admin_agent_files` with a **"Candidate for #N"** badge and an inline panel:

> **An updated agent template is available.** [Compare] [Switch to new version]

- **Compare** opens a read-only side-by-side view of the current content vs the candidate.
- **Switch to new version** moves target filenames from the active row to the candidate, archives the previously-active row (name prefixed `Archived — `, target filenames cleared), and writes the new content to disk.

There is at most one candidate per active row. Subsequent template versions roll the same candidate forward — the admin always sees "the latest upgrade is available," never a backlog.

---

### The compatibility check before the swap

A plugin that says it is built on another (`uses`, or `extends`) is read against that plugin before the new code goes live, because that is the last moment the site holds both copies: staging has every plugin as it will be, the live tree as it was. The rules of the reading are in the [Plugin Developer Guide](plugin_developer_guide.md#reaching-core-and-other-plugins).

- **Which pairs.** Only where exactly one of the two is kept by the deploy (`DeploymentHelper::preserveReason()`: not in the release, a local fork, published as kept). A kept plugin is read against a replaced one with the live copy as the before; a replaced plugin against a kept one with no before.
- **Which code reads.** Root reads, with the staged release's own `includes/PluginCompatibility.php`, so a fix to the reader works in the upgrade that brings it. Nothing else is loaded. The live copy is not replaced before the swap, and the file is not one of the deployment files an upgrade updates itself with.
- **Which code switches off.** `utils/plugin_compatibility.php --off`, the running release's tool, run from the live tree as the web user (`DeploymentHelper::runCompatibilityTool()`), as the last thing before the swap. It calls the running release's `PluginManager`. All that crosses from the incoming release is the findings on its standard input: JSON with `"format": 1`, the release being applied, and for each plugin the things it lost. A format the tool does not know switches nothing off and is said.
- **Every upgrade runs it**, with no findings on most. It begins by putting back what an earlier run that was killed between the switch-off and the swap left off. A plugin that is in the findings again stays off, and so does every plugin that requires it.
- **It cannot hang an upgrade.** The tool has 120 seconds, set inside its own command (`timeout`), so the tool is what is stopped. Each plugin it had not reached is named in a warning as possibly still on.
- **Where it is said.** Each line goes into the transcript and into the run's result under `warnings`, which the management node's job page shows.
- **When the upgrade does not land.** `performRollback()` ends by running the restored release's tool with `--back-on`, and a swap that fails runs it before stopping. Every plugin the run switched off is switched back on without being read again, the ones others require first, and each row gets back what it held before the run. A plugin a person has switched, or told to stay off, since is left alone.
- **An upgrade from a release without the tool** switches nothing off: the findings are printed and put in the result's warnings.
- **An upgrade that applies the release already running** marks nothing, so a failure of it puts nothing back; the next sync reads the plugin again.
- **It never stops an upgrade.** A reading that fails, a tool that fails or is stopped, a plugin that cannot be switched off: each is a warning.


## DeploymentHelper API

**Validation:**
```php
DeploymentHelper::validatePHPSyntax($directory, $verbose)
DeploymentHelper::testBootstrap($stage_dir, $verbose)
```

**Rollback:**
```php
DeploymentHelper::performRollback($target_site, $preserve_failed, $verbose)
```

**Compatibility check:**
```php
DeploymentHelper::readCompatibility($live_dir, $stage_dir, $kept_plugins)
DeploymentHelper::runCompatibilityTool($live_dir, '--off' | '--back-on', $payload)
```

All methods return structured arrays with success status, errors, and detailed results.

---

## Who owns the code, and how the browser upgrades

The code a site runs belongs to root, and the web server cannot write it. Every
file the PHP pool executes or includes — `public_html`, `maintenance_scripts`,
`vendor`, the release manifest, the site directory itself, `config/*.php` — is
owned by the tree owner at 755/644, and the pool has read and nothing else.
Everything the pool writes — `uploads`, `static_files`, `cache`, `logs`,
`storage`, `backups` — is `www-data:www-data` 0770, and none of it is ever
executed.

The point is what a break-in gets. A bug that makes the web server write one
file can write data, and data does not run. Before, the same bug left PHP in the
tree, and the tree is what the next request executes.

The tree owner is root on a node and the developer's account on a development
box. `fix_permissions.sh` records which in `{site}/config/tree_owner`, root-owned
so nothing else can name it, and the root actor reads it to know whose installers it may run. The record is the answer once it exists: `--dev` and `--production`
decide only what is written the first time, so a tool that passes a mode without
knowing the box — `upgrade.php` passes `--production` everywhere — cannot change
whose a tree is.

`fix_permissions.sh` changes entries by handing what `find` picked to `_own_entry.pl`,
which goes to each one folder by folder without following a link and changes the
entry it has open. A `chown` or `chmod` by path would follow a link the web user
put in a folder's place after `find` looked. An entry that is gone, or is a link
by then, is passed over. So is one its owner holds a lease on (`fcntl F_SETLEASE`),
named, where it is to stay that owner's. Anything else that could not be changed is
named, and the script exits 1. `config/release_manifest`, the copy of the signed file list a
container gets back after a rebuild, is root's alone; `_kept_manifest.sh` makes it,
always as a new folder put in the old one's place.

### A site whose code the web server could write

Root runs a site's own files: its installers every time something changes, its
scripts and requests every minute. If the web server's account owns that code, or
can write to it, root would be running whatever that account put there. So the host
converger looks first, before it reads a line of the code (`tree_refusal` in
`_plugin_installers_start.sh`): at the site's folder, `config` and the config file,
and every file and folder in `public_html`, `vendor` and `maintenance_scripts`.
Where one belongs to `www-data`, or is writable by everybody or by a group
other than its owner's, nothing of the site runs as root: no installer, no request,
no permission sweep. A look that cannot be finished counts as a no for that run, and
the next one looks again. The usual cause is a `chown -R www-data` over the site or over
one folder of it.

The site goes on serving. The admin pages and the health check say that the
server cannot hold the site's files, and the converger's log says which file and
why, on the lines that start with `permissions:`. It is never repaired by itself,
since nobody but a person can say whether what is in the files is what was shipped.

**Whatever else is about to run a site's own file as root asks first**, of root's copy
of the converger, which no site can change:

```bash
/usr/local/sbin/joinery-host-converger --check-tree SITE /var/www/html/SITE
```

It exits 0 where root may, and 1 with the reason where not. It changes nothing. These
ask it, and do nothing where the answer is no:

- `utils/upgrade.php` run as root, before it loads a file of the site.
- The management agent, before each script it runs as root from a site's code. The host
  report needs no answer, since every file it reads is checked by signature, so the
  management node goes on hearing about the site.
- The root timers whose program is in a site's code: the hourly security check, the
  nightly container refresh (`joinery_tree_condition` in
  `_tree_trust.sh` writes the line into their units), the certificate retry, and
  `joinery-https-check`.
- A tool on a container host that runs one of the site's scripts inside the container
  (`site_code_refusal` in `_site_engine.sh`).
- A site container's start. The start command, the health check and the converger it
  asks are the image's own copies, in `/usr/local/lib/joinery`: root's command there is
  kept at the site's release, which can be older than the image. Where the answer is no, the site starts and serves
  without one of its scripts run as root: PostgreSQL and PHP keep the sizes they had,
  and nothing of its code changes hands. A site that is not set up yet, or is held
  quiet, does not start, since only its own scripts could do either.

A new root timer, agent word or host tool that runs a file of a site asks it too.

To settle it, as root on the server (in a site container: inside it):

1. Stop everything that runs as the web server's account, so that nothing can write
   while you look. The site is down until step 6.

   ```bash
   systemctl stop apache2 php8.5-fpm cron; pkill -u www-data
   ```

   In a site container:

   ```bash
   echo "settling whose the code is" > /run/joinery/supervisor.hold
   service cron stop; service apache2 stop; service php8.5-fpm stop; pkill -u www-data
   ```

2. Take the code back. This gives it to root, removes links the web server's account
   left in it, and leaves the mark under which still nothing of it runs.

   ```bash
   /usr/local/sbin/joinery-host-converger --take-tree-back SITE
   ```

3. Compare it with what was shipped, using a fresh copy of the release and never
   the site's own files. It names each package that is not as it was signed, with the
   first file that differs, a file nobody shipped among them.

   ```bash
   mkdir -m 700 /root/release && cd /root/release
   curl -sL https://getjoinery.com/utils/latest_release | tar xz --no-same-owner
   curl -s 'https://getjoinery.com/utils/upgrade?serve-verify-key=1' > keys
   php public_html/utils/verify_package.php --tree /var/www/html/SITE --keys=/root/release/keys
   ```

4. Put the shipped files in the place of what it names. For the core:

   ```bash
   rsync -rlt --checksum --delete --exclude=/plugins --exclude=/theme public_html/ /var/www/html/SITE/public_html/
   rsync -rlt --checksum --delete maintenance_scripts/ /var/www/html/SITE/maintenance_scripts/
   cp RELEASE_MANIFEST RELEASE_MANIFEST.sig /var/www/html/SITE/
   ```

   Remove the folder of a plugin or theme it names, and install it again from the
   admin pages afterwards. Read one you wrote yourself line by line: nobody else can
   say what belongs in it. Repeat step 3 until it prints `tree: ok`, or names only
   what you have read. Look through `config/` as well: it holds the site's own
   settings, which no release lists.

5. `vendor/` comes from no release. Empty it and have it filled again:

   ```bash
   find /var/www/html/SITE/vendor -mindepth 1 -delete
   php /var/www/html/SITE/public_html/utils/composer_install_if_needed.php
   ```

6. Set the permissions, bring the database to the release you fetched, which may be
   newer than the site's was, remove the mark, and start the services. The next tick
   converges in full.

   ```bash
   bash /var/www/html/SITE/maintenance_scripts/install_tools/fix_permissions.sh SITE --production
   cd /var/www/html/SITE/public_html && runuser -u www-data -- env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HOME=/var/www LANG=C.UTF-8 php utils/update_database.php
   rm /var/lib/joinery/sites/SITE/tree_taken_back
   systemctl start cron php8.5-fpm apache2
   ```

   For a site container, restart the container in place of the last line.

The folders above a site (`/var/www`, `/var/www/html`) hold no code. The converger
gives those back to root by itself, since whoever owns one can put another folder in
the site's place.

### The upgrade lock

One upgrade of a site runs at a time. A run of root's holds
`/var/lib/joinery/sites/{site}/upgrade.lock`, in the folder only root writes in; a run
that is not root (a developer's own tree) holds `{site root}/uploads/.upgrade.lock`.
Each minds the other's: root also holds the one in `uploads/` where it is a plain
file, and a run that is not root looks root's up in `/proc/locks`, both once they
hold their own. A run turned away says which of the two is held. Whoever asks
whether an upgrade is running (the converger's tick, a move to a data root, the
agent) asks for both, and passes over anything that is not a plain file. The kernel
lets go of the lock when the run ends, however it ends.

Code that runs as root keeps what it writes for a site in root's folder
(`RootState::ownDir()`), not in `uploads/`, `logs/`, `cache/` or `static_files/`: the web
user owns those, and the owner of a folder can put a link under any name in it, which
root would then open, make or change.

### The Updates page

`/admin/admin_updates` (System > Updates, superadmin) is a site's one page about updates. It shows:

- **What this site runs**, from the release's own `RELEASE_STATEMENT` at the top of the code tree (`ReleaseProvenance`): the version, the public core and agent commits (linked to `getjoinery/joinery` and `getjoinery/joinery-agent`), the public log entry, and the `utils/verify_release.php` command that checks them from another computer (below). It says whether the site installs only logged releases (`PackageSignature::nodeLog()`). The page is served by the machine it describes, so it points rather than proves.
- **Update**: the running version, the upgrade source and the version it offers (asked live), and **Update now**, which queues an `upgrade` root request and shows its transcript. A site with a management node (`ManagementNodeStatus::is_managed()`) is told its updates normally come from there and gets the button too; the origin publishes releases and gets none.
- **Install history**: the last 25 `ReleaseInstall` rows.
- **Not signed by Joinery**: every plugin and theme whose trust is `unsigned`, `unlogged` or `found` (in the site's files, approved by nobody), with who approved it and when, from the `unsigned_package_installed` event log row the installer writes. Said plainly as not logged.
- **Kept out of updates**: every local copy (`receives_upgrades: false`), the version and release it started from (`ForkRecord`), the version the source ships, and the security fixes it does not list (the versions, "none", or "not known"). The **Updates from Joinery** switch is on the Plugins and Themes pages.

### Verifying a release

`utils/verify_release.php` checks, from any computer, that a release is built from the public code and is in the public log. It runs from a clone of the public repository with no site, settings or database (`ReleaseVerifier`, which resolves core classes with `ClassAutoloader::restrictToCore()` and loads the four plugin classes it reuses by path):

```bash
php utils/verify_release.php 0.8.467 --source=https://getjoinery.com
```

It downloads the core archive from the upgrade source (`/static_files/joinery-core-<version>.tar.gz`, served without a credential) and reads the release statement in it. The core and agent commits the statement names must each be on the `main` branch of `getjoinery/joinery` and `getjoinery/joinery-agent` on GitHub: the branch's history is fetched (commits only) and the commit must be an ancestor of its tip, the test publish applies (`ReleaseCommit::onRemote()`). A commit GitHub serves by hash is not enough, since it serves any commit in a repository's fork network that way. Each commit's files are then read from GitHub, or from a local clone when one is named. Then:

- **The statement**: signed by a statement key the core commit lists, its log entry proven under a log key the commit lists, its key chain walked from genesis, and the keys it installs exactly the commit's `release_keys/` (`ReleaseStatementPublisher::verifyDocument()`).
- **Sigstore**: every log key the commit lists is in Sigstore's trusted root (`ReleaseLogClient::trustedRoot()`); the log serves the statement's entry bytes at its index today, and the checkpoint it serves today is signed by its key (`LogTileReader`, which reads Rekor v2's checkpoint and entry bundles). The served bytes are compared, not proven under today's checkpoint; the entry's place in the log is proven by the statement's inclusion proof under its signed checkpoint.
- **Plugins and themes**: each manifest is rebuilt from the core commit and must be the one the statement records. The prebuilt Go binaries a plugin ships (the relay sealer in mailbox, the mail gateway in mail_apps, the DNS program and Caddy in dns_filtering) are taken from the statement and their source stamp from the commit; a release that records none of a program's binaries shipped none.
- **The core archive**: signed by a release key the commit lists, carrying exactly what its manifest lists, with that manifest the one the statement records; and every manifest line is either the commit's own file with the same bytes or a file publish builds that passes its check: the agent binaries (decompressed, against the statement), `manifest.json` (its signatures verify, its keys are the commit's, its `source_commit` is the statement's agent commit), the systemd unit (the agent commit's file), the support bundle (the statement's hash, its own signed manifest, every file the commit's or a plugin's prebuilt Go binary the statement records) and its index, the license copies (the commit's files), and every `RELEASE_STATEMENT` (the statement itself). And the other way round: every file the core commit ships into the core archive (its `public_html` less what publish leaves out, and `maintenance_scripts/install_tools` and `sysadmin_tools`) must be listed, so an archive that drops one does not verify.
- **Rebuilds**: the agent is rebuilt from the agent commit with the inputs `manifest.json` records, and every Go program a plugin ships prebuilt from the core commit, each with the official toolchain its `go.mod` pins (the statement's `go_toolchain` must be the agent's pin), and each must be byte-identical. Any Go 1.21 or later fetches that toolchain, checksum-verified, as publish does (`--go=PATH` names which Go); without one, or with one that is itself the pinned version, the two are reported as not run. Run as root, the verifier does not compile: the toolchain fetch and each build run as `nobody` (`GoBinaryPublisher::asAccount()`), in a directory under the temporary folder that `nobody` makes for the run and removes after it, and root copies each built file back to hash it; where that switch cannot be made the rebuilds are reported as not run.

`--offline` fetches nothing: the commits come from `--core-repo` and `--agent-repo`, and the checks that need GitHub or Sigstore are reported as not run. `--core-archive`, `--statement`, `--core-repo` and `--agent-repo` read local copies instead of fetching; `--no-rebuild` skips the builds; `--keep` keeps the working files. It exits 0 when every check that ran passed and 1 when one failed. The Updates page prints the command for the release a site runs, with that site's upgrade source.

### Root requests

Installing a plugin, upgrading, saving a doc from the admin editor — anything
that writes the code — is a **root request**: a small JSON file the web side
writes into root's queue for the site, `/var/lib/joinery/sites/{site}/root_requests/`, naming a kind from a fixed list. Everything root writes back lives beside it in that root-owned directory: the request's outcome under `root_request_outcomes/`, its transcript under `root_request_logs/`, the plugin installer records, the converge stamp and `host_converger.last`, and `certificates.json`. Nothing of root's is under the site's `cache/` or `logs/`; `includes/RootState.php` is where PHP reads the paths.

| kind | what root does |
|---|---|
| `upgrade` | `php utils/upgrade.php --verbose` |
| `publish_upgrade` `{notes}` | republish the release this site runs, with the notes (`publish_upgrade.php` with the running version): refused on a site that may mint a version, so a request signs no new code, and on a site that has nothing to publish (`DeploymentHelper::publishes()`). A site managed by another management node publishes this way from its Upgrades page |
| `install_plugin` `{name}` | fetch a plugin by name from the upgrade source into a working directory of root's own, verify it, and install it |
| `install_theme` `{name}` | the same for a theme |
| `install_package` `{type, staged_dir, replace?, unsigned_ack?}` | verify a staged upload and install it; an unverified one only with the owner's acknowledgement, under the unsigned restrictions; with `replace`, the installed copy of the same name is set aside first (kept in `.replaced/`) |
| `write_agent_files` | write `CLAUDE.md` and its siblings from the database |
| `save_doc` | write one file under `docs/`, in the directory the key names |
| `set_receives_upgrades` `{type, name, value}` | write the fork mark (`receives_upgrades`) into a theme's or plugin's live manifest, and with it keep or remove the fork's record of what it started from (`FORK_RECORD`): false keeps the operator's copy across deploys, true lets the next deploy replace it |
| `remove_plugin` `{name, install_id}` | delete an uninstalled plugin's directory and its replaced copy (`plugins/.replaced/`), once root has read for itself that the row says uninstalled and the manifest does not say `is_system` (`PluginRemoval`) |
| `remove_theme` `{name}` | the same for a theme deleted on the Themes page, and only one that is neither the active theme nor the applied look (`ThemeRemoval`). The web side removes the theme's row once the files are gone: on the next view of the Themes page, or the next sync |
| `host_helper` `{helper, argv, stdin?}` | run one of the plugins' root helpers in `/usr/local/sbin` with the words given (see [Root helpers](#root-helpers)) |

A **name** crosses, never a command. The arguments stay in the file and are read
by the PHP that acts on them, so nothing a web request wrote becomes a shell
word — and no argument names a place. `save_doc` carries the document key, and
root derives the directory from it: `plugin/<name>/…` is that plugin's `docs/`
and anything else is core's. `install_package` carries `<staging id>/<name>`,
and root resolves it under `uploads/staging/` and nowhere else.

### Root helpers

The web user holds no sudo rule. A plugin page that needs root to change the machine (turn the mail gateway on, stop the mail listener, make or destroy a signing key, switch the document editor off) asks for one of the plugin's helpers through the queue: `RootRequest::helper($helper, $argv, $stdin, $wait)`.

- **Root's list decides.** The runner (`_plugin_installers_start.sh`, `host_helper_verbs`) holds the helpers that may be named and the first word each may be given: `joinery-dkim-add` and `joinery-dkim-remove` (one word, a domain), `joinery-mail-listener` (`on`, `off`), `joinery-mail-gateway` (`on`, `off`, `status`, `csr`, `install-cert`), `office-editor-ctl` (`off`). `RootRequest::HELPERS` is the same list, so a mistake is refused before it is queued; `tests/unit/root_request_test.php` holds the two to each other. No helper's `remove` is on it: that is the plugin's host remover.
- **Every word is held to one pattern**: a letter or digit first, then letters, digits and `. _ : , -`. The mail gateway's verbs take more words (a site, a name, addresses), at most eight; every other helper takes exactly one. No word can be an option, a path or shell syntax. The helper checks its arguments again itself. Input text (a certificate chain) is at most 64 KiB.
- **The helper must be root's**: a regular file in `/usr/local/sbin`, owned by root, writable by nobody else. It runs for at most ten minutes and is killed if it does not stop then. Its output is the request's transcript; a helper prints nothing secret.
- **Helper requests go first.** The runner carries them out before it converges, and looks at the queue again before it exits. On a quiet server a call is answered in a few seconds; behind an upgrade or an install it waits for that to finish.
- **After the document editor's `off`, the next tick converges in full.** The site saves that a plugin is off only once it has the answer, so the run that carried the `off` out cannot say which plugins are on. It ends without a converge stamp, and a plugin back on by then (an upgrade that did not land) gets its host part back within a minute or two.
- **A full converge switches off what a plugin that is off left on.** An installer run already under way as the document editor's plugin was switched off can put its host part back after the `off`. So a full converge that has read which plugins are on runs `off` for one that is not, when its host part is there and is this site's (`switch_off_left_parts`). A database that does not answer is never read as every plugin off.
- **The answer may come late.** `helper()` returns `state`: `done` (with the helper's exit code and output), `refused` (nothing was asked), or `queued` (root had not answered in `$wait` seconds; `RootRequest::await($id, $seconds)` reads it later). A caller that must learn the outcome even if its own request dies during the wait passes `$asked`, which is handed the request's id the moment it is queued. So nothing is recorded on a helper's success unless it is read from a fact on disk or from the request's own outcome: the signing key helpers' callers look at the key file, the mail listener keeps the request's id from the moment it is queued and records its outcome if the page never heard it (`mailbox_listener_settle()`), and the mail gateway holds its switch to the files its helper keeps (`MailAppGateway::settle()`).
- **A button that is several calls in a row runs them in a background worker**, not in its request: `MailAppGateway::startChain()` starts `plugins/mail_apps/utils/gateway_chain.php`, which holds one kernel lock for the whole change and writes each step to a record the page shows.
- **A caller that is already root runs the helper itself** (an upgrade switching a plugin off): a request made there would wait on the runner that is running it.
- **A test never reaches a helper.** The test harness answers every `RootRequest::helper()` call `refused` unless the suite stands in its own answer (`RootRequest::$helper_stand_in`).

Starting the document editor is not a request: the site writes a file and a path unit of root's starts the service (see the office editor plugin's overview). The web user holds no right over any service.

### The PHP service's fence

On a standalone server PHP-FPM runs inside a set of systemd restrictions, written by `host_housekeeping.sh` (section 12) as `/etc/systemd/system/php{version}-fpm.service.d/joinery-sandbox.conf` for every PHP-FPM version on the machine. A site container is not fenced this way: it has no systemd, and its runtime confines it.

**What the fence does.** PHP runs as the web user from its first process and cannot become root (`NoNewPrivileges`, so sudo and every setuid program refuse). The disk is read-only to it (`ProtectSystem=strict`) except:

| Writable | Why |
|---|---|
| `{site}/uploads`, `static_files`, `cache`, `logs`, `backups`, `storage`, for every site in `/var/www/html` | The site's data folders |
| `{site}/config/backup-ledger`, for every site that has one (its arrival restarts PHP once) | The backup engine's record of what it uploaded, the one folder inside `config/` the web user owns; a backup started from the Backups page writes it |
| `/var/lib/php` | Sessions |
| `/run/php` | The pool's sockets |
| `/var/lib/joinery/sites` | The root request queue |
| `/var/log/joinery-php` | PHP-FPM's own log, `php{version}-fpm.log` (rotated by `/etc/logrotate.d/joinery-php`) |

The code tree, `vendor`, `config`, `/etc` and `/usr` are not writable. Nothing runs from a folder PHP can write, nor from `/tmp`, `/var/tmp` or `/dev/shm` (`NoExecPaths`, and `memfd_create` is refused), though a script handed to an interpreter already on the machine still runs. PHP has its own empty `/tmp`, does not see `/home` or other users' processes, cannot make memory that is both writable and executable, and cannot reach a cloud provider's metadata address (`IPAddressDeny`). Its sockets are IPv4, IPv6 and Unix ones only, so `net_get_interfaces()`, which asks over netlink, answers with nothing: `IpAddress::ofThisMachine()` lists the machine's own addresses from the kernel's tables in `/proc/net`. `systemd-analyze security php{version}-fpm` scores it about 3.4, against 9.6 unfenced.

**What goes with it.** The same section writes three PHP settings files: `pool.d/zz-joinery-sandbox.conf` (the log's place, and `PHP_INI_SCAN_DIR` so a command-line PHP a page starts also reads `/etc/joinery/php-web-cli.d`), `conf.d/99-joinery-sandbox.ini` and `/etc/joinery/php-web-cli.d/joinery-sandbox.ini` (both `pcre.jit=0`: the regex compiler cannot run under the fence; cron's PHP keeps it). It writes `/etc/joinery/jail-roots`, the site roots and `/usr`, which is where the parser jail's daemon may be granted reads, so the fence and the jail follow a new site together. The fence settings of a PHP version that is no longer installed are removed, and the host report reads the fence only from the versions that are there. A version is there while its PHP-FPM program or service file is: the folder `/etc/php/{version}` a removed package leaves behind does not count. Housekeeping takes the platform's own files out of such a folder, leaves anyone else's, and neither it, the worker sizing (`tune_php_fpm.sh`) nor the data root script writes there.

**When it is written.** All three must hold, or no file is written and the run says which did not:

1. sudo lets the web user run nothing (`sudo -l -U www-data`). The section first removes the four sudo rule files plugins once wrote, by name.
2. The parser jail's launcher is absent, or its daemon runs a command for a caller that may not gain privileges.
3. Every site set up on the machine (a folder in `/var/www/html` with a config file) is on a release that knows the fence: its tree has `includes/php_sandbox_proof_route.php`. One PHP service serves every site, so one site on an older release, which still reaches root through sudo, holds the fence off them all and is named in the reason. A folder counts whether Apache serves it or not: a set-aside copy of an old site holds the fence off the machine until it is moved out of `/var/www/html`.

A server already fenced stays fenced when one stops holding, and the run warns. Every standalone server is fenced, whoever owns its code tree. `/etc/joinery/php-sandbox.off`, a file only root can make, takes the fence off a machine and keeps it off. It is for a developer's machine, where tests and tools run PHP in ways the fence refuses; `setup-dev.sh` makes it there, with PostgreSQL's.

**It proves itself.** When a file changed (the first fence, or a site added or removed) the service is restarted and every site Apache serves is asked for `/php_sandbox_proof` over loopback. Each site is asked once before the restart as well: one that does not answer even then (its database down, a fatal error) after three tries is named in the run and not asked afterwards, so a site broken for a reason of its own never takes the fence off the others. Its name is kept in `/var/lib/joinery/php-sandbox.silent`, and every later run asks it once, with no restart: when it proves itself it leaves the list, when it answers and does not, the fence is taken back as below, and while it stays silent the run says so. The proof: PHP writes and removes a file in each of the site's data folders and its request queue, says whether it is fenced, and seals a secret to a new key and opens it again (`PhpSandbox::proof()`). The page answers only a loopback request carrying a token root wrote a moment before into `/var/lib/joinery/sites/{site}/php_sandbox_proof` and removes afterwards; anyone else gets the site's not-found page. A site that does not prove itself within 15 seconds: the fence is removed whole, PHP restarted, the run fails (a failed converge), and `/var/lib/joinery/php-sandbox.failed` records the release and the reason. No fence is written again while that mark names the running release or a newer one; a newer release clears it and tries again. A run killed between the restart and the end of the proof leaves `/var/lib/joinery/php-sandbox.proving`, and the next run restarts and proves again.

**Reading the state.** `host_report.sh` reports `php_sandbox`: its `state` is `fenced`, or `not_fenced` with the reason the section left in `/var/lib/joinery/php-sandbox.why`; its `binding` is `startup`, or `any_page` with the reason section 13 left in `/var/lib/joinery/php-ffi-preload.why`. The node's Overview tab shows them as "PHP fence" and "PHP binds system libraries". The agent word `php_sandbox_status` (the state in full, with a count per site of the writes the fence has refused since PHP started) is the Overview tab's **Fence details**; on the machine the same is `bash maintenance_scripts/sysadmin_tools/php_sandbox.sh status` as root. A management node reads a fence and cannot take one off. In PHP, `PhpSandbox::fenced()` reads the kernel's flag for the running process. On a fenced server the test dashboard does not run suites; it names the terminal command.

### System libraries are bound only at PHP's start

Post-quantum sealing calls OpenSSL directly through FFI. With `ffi.enable = On` any PHP code may bind any function of any library on the machine; on a standalone server `host_housekeeping.sh` (section 13) narrows that to `ffi.enable=preload`, under which only code loaded when PHP-FPM starts may bind.

- **The one class that binds** is a copy root keeps of the newest release's `includes/MlKem768.php` among the sites on the machine, under the class name `JoineryMlKemBound`, at `/usr/local/lib/joinery/ffi/JoineryMlKemBound.php`. It is taken only from a file that is root's in a tree that is root's, checked with `php -l` and moved into place whole. `/usr/local/lib/joinery/ffi/preload.php` loads it at start; a copy that is missing or broken is skipped, PHP starts, and sealing reports itself unavailable until the next converge puts the copy back, restarts PHP and says so as a warning.
- **The tree's `MlKem768`** hands its work to `JoineryMlKemBound` when that class is loaded and does the work itself otherwise (command-line PHP, a container, a server without the copy). Nothing in a site's tree is loaded at PHP's start.
- **The settings** are one file per PHP-FPM version, `conf.d/99-joinery-ffi.ini` (`ffi.enable=preload`, `opcache.preload`, `opcache.preload_user`), read after `php.ini`, whose `ffi.enable = On` stays and is what the machine falls back to when the file is removed. Command-line PHP is not touched: cron seals as before.
- **A page's own `FFI::cdef()` or `FFI::new()` is refused.** A function `MlKem768` already declared can still be called by code that reaches the bound handle by reflection.
- **Every site must hand off.** The settings are written only when every site set up on the machine has a `MlKem768` that hands its work to the bound class; a site on an older release would lose sealing, so it keeps binding as it was for the whole server and is named in the reason.
- **What it does not stop.** A page can start command-line PHP, where binding is always allowed, so a library function run as the web user inside the fence stays reachable. What start-up binding takes away is binding inside the PHP-FPM worker itself: its memory, other requests' data, and the code cache every site on the server runs from. A child process reaches none of those.
- **A change is proven** as the fence's is: PHP is restarted when the settings file or the copy changed (so a release that changes `MlKem768.php` restarts PHP-FPM), and every site answers `bound=1` and `sealing=ok` on its proof page; a site silent at the time is kept in `/var/lib/joinery/php-ffi-preload.silent` and asked by later runs, as for the fence. Otherwise the settings file is removed, PHP restarted, the run fails, and `/var/lib/joinery/php-ffi-preload.failed` holds it off for that release.
- It stands apart from the fence: either can be on without the other. `/etc/joinery/php-sandbox.off` removes both. One PHP service serves every site on a server, so sites on different releases share the newest release's copy.

### A file function of web PHP opens no web address

`host_housekeeping.sh` (section 4) holds `allow_url_fopen = Off` in every PHP-FPM `php.ini`, on every server, a site container and a developer box included. Under it `file_get_contents()`, `fopen()`, `copy()` and their like refuse an `http://`, `https://` or `ftp://` address on a web request, so a file name an attacker reaches is never a fetch.

- **What still works:** curl, which every fetch of the platform uses; sockets (mail, TLS); local files.
- **Command-line PHP** keeps PHP's default, On: an upgrade, a scheduled task and a test are not web requests.
- **A line set back to On** is rewritten at the next run, and PHP-FPM restarted once. A `php.ini` that cannot be written is a housekeeping warning.
- **A file read after `php.ini` that turns it back on** (a `conf.d` settings file, or a pool's `php_admin_value`, `php_admin_flag`, `php_value` or `php_flag`) is an owner's file: housekeeping names it in a warning on every run and changes nothing in it.
- The helpers are `host_files_ensure_url_open_off()` and `host_files_url_open_overrides()` in `_host_files.sh`; a first install's tuning applies it too.

### A service outlives one of its processes

When a machine runs out of memory the kernel ends one process, and systemd's default is then to stop the whole service it belonged to. `host_housekeeping.sh` (section 10g) writes `/etc/systemd/system/{unit}.d/joinery-oom.conf` with `OOMPolicy=continue` for PostgreSQL, Postfix, every PHP-FPM version and the agent, which each replace a lost process by themselves. The setting takes effect at once; nothing is restarted for it.

- **PostgreSQL and Postfix start again when they fail**, 5 seconds after the first failure and at most a minute after later ones. systemd counts every restart since the service was last started by hand or by a boot, and running well in between does not clear the count; `systemctl restart` does. Ubuntu's own units give them no restart. One stopped with `systemctl stop` stays stopped.
- **One that keeps failing is reported.** systemd calls such a service `activating (auto-restart)`, not `failed`. `host_report.sh` lists it in `failed_units` from its second restart on, which raises `plane:failed_units`.
- A site container has no systemd: `_site_supervisor.sh` starts PostgreSQL, PHP-FPM, Apache and cron again when their main process is gone, and cron starts the agent. It has no mail server.

### PostgreSQL's fence

On a standalone server each PostgreSQL cluster runs inside a set of systemd restrictions of its own, written by `host_housekeeping.sh` (section 14) as `/etc/systemd/system/postgresql@{version}-{cluster}.service.d/joinery-sandbox.conf`, one file per cluster. A cluster made since the last run (`pg_createcluster`, an OS upgrade's `pg_upgradecluster`) has no file and runs unfenced until the next run fences and proves it. Such a cluster also has no connection logging: section 5 writes `conf.d/10-joinery-logging.conf` (each connection logged with the client's address, the file `install.sh` writes at a first install) to any cluster without one and reloads PostgreSQL. A file of that name already there is left as it is. **A cluster's settings folder belongs to the database user, and no script writes into it as root.** `install.sh`, `_pg_admin.sh`, `host_housekeeping.sh` and `tune_postgres_memory.sh` read and write `pg_hba.conf`, `pg_ident.conf`, `postgresql.conf` and the files in `conf.d` through `host_files_owner_read`, `host_files_owner_write` and `host_files_owner_remove` (`_host_files.sh`). They act as the owner of the path (from the file's folder up to `/`, the first folder that is not root's: `/etc/postgresql` and the version folder are the database user's too) and refuse a link that is not root's anywhere on it. Root acting there would follow a link that user planted, and make, overwrite, hand over or copy out whatever file it names. `installer_contract_test.php` fails on a line in those scripts that writes there any other way. A cluster that does not restart inside its fence has the fence taken back and held off for the release, unless it does not start without the fence either: then the fence is not the cause, nothing is held off, and the first run that finds the cluster running fences it again. A fenced cluster that checkpoints has passed its proof; `jit` found on there (an `ALTER SYSTEM`) is warned of and fails the run, and the fence stays.

- **What it does.** The disk is read-only to the database except the cluster's data folder (as `pg_lsclusters` gives it), the folder a tablespace or a moved write-ahead log points to, `/run/postgresql` and `/var/log/postgresql`. A tablespace's folder is taken only when it is the database user's own and holds a `PG_*` folder. The cluster has its own empty `/tmp` (a `COPY ... TO '/tmp/...'` lands there), does not see `/home` or devices, cannot gain privileges, and cannot make memory that is both writable and executable.
- **The query compiler is off.** That last restriction stops PostgreSQL's query compiler, which fails a query outright where the planner chose to compile it. The section writes `conf.d/joinery-jit.conf` in each cluster: `jit = off`, and `jit_provider = 'joinery_none'`, a library that does not exist, so a session that turns `jit` back on runs its query uncompiled with no error. A cluster whose `postgresql.conf` reads no `conf.d` folder, or whose data folder cannot be read, gets no fence, and the reason is kept.
- **It proves itself.** Only a running cluster whose own files change is restarted, once; the others are not touched. It must then answer a `CHECKPOINT` and report `jit` off within 30 seconds. One that does not: every settings file and compiler file on the machine is removed, the fenced clusters restarted, the run fails, and `/var/lib/joinery/postgresql-sandbox.failed` holds the fence off for that release and until a newer one. A stopped cluster gets no file: it is fenced by the first run that finds it running, so every fence is a proven one. Sizing the database never restarts it; this section restarts it only when one of its own files changed.
- **It waits for a backup.** While `pg_dump`, `pg_dumpall`, `pg_restore` or `pg_basebackup` runs, a change is not made; the next run makes it.
- **The off switch.** `/etc/joinery/postgresql-sandbox.off` takes the fence off the machine and keeps it off, as PHP's does for PHP. A site container is not touched.
- **Reading the state.** `host_report.sh` reports `postgresql_sandbox`: `fenced` when a cluster has its file and no running one is without, else `not_fenced` with the reason the section left in `/var/lib/joinery/postgresql-sandbox.why`; the node's Overview tab shows it as "PostgreSQL fence". A stopped cluster, such as the old version an OS upgrade leaves, has nothing running to fence and does not count.

### Scripts root starts

Root runs the site's PHP only through its own tools: the short list `RootEntry::ROOT_TOOLS` (the upgrade, the two publishing tools, the package checks, the test runner, the backup check and a few more). Any other command-line script that loads the site, started as root, becomes the web user before anything else of the site loads: its user, group and group list are `www-data`'s, and its environment is `PATH`, `LANG` and `HOME` only. Its working directory is kept where the web user can open it and is the account's home otherwise. Root cannot be taken back.

- A script that needs a file only root can read (a key, a password file) reads it before it loads the site, as `reset_admin_password.php` does, or is one of root's tools.
- Where the switch cannot be made the script stops with `Not run: ... It is not run as root.` and exit 70. It never carries on as root.
- Each such script is noted once in `/var/lib/joinery/sites/<site>/unlisted_root_scripts.log`.
- A lock root holds is never handed to a process that runs as the web user, which could hold it after the run or let it go during it. Root's shell scripts hold their locks on descriptor 9: a shell call that starts a web-user process, or a site script that becomes one, closes it for that child (`9>&-`), and `DeploymentHelper::asWebUser()` ends its command with the same. A lock PHP takes as root is opened close-on-exec (`fopen` mode `e`), as the upgrade lock is.
- A listed tool resolves core's classes alone: no plugin's class, no theme's copy of a core class, no plugin's library. A plugin class it names is a missing class, and a `class_exists()` probe for one answers no. The step of a root tool that needs a plugin's code is a child it starts as the web user (`DeploymentHelper::asWebUser()`), as the upgrade, `install_bundle.php`, `install_extension.php` and the test runner do.
- Three listed tools are the server manager's own files and resolve that one plugin's classes beside core's while it is active (`RootEntry::PLUGIN_PAIRS`): the two publishing tools and the package fix runner.
- Adding a tool to the list is a decision about what root runs: the tool must load only core.

### Installing an uploaded package

The queue and `uploads/staging/` are both writable by the web user — they have
to be, the web side writes them — so a request file proves that *something
running as the web user* wrote it, and never that an operator asked. A kind that
moved a staged directory into the tree on the request's say-so would therefore
turn the one bug this whole model is about into root code execution: stage a
`plugin.json` and a `migrations/migrations.php`, queue the request, and root
moves the directory into `plugins/` and includes the migration as root.

So root does not trust the request. The admin page accepts the upload, unpacks
it under `uploads/staging/` — outside the tree, where a path escape or a symlink
fails as `www-data` and can do nothing — and submits `install_package`. Root
(`utils/install_extension.php --staged=<dir>`, run by `utils/root_request.php`)
copies the staged directory into a temporary directory of its own, and asks
**who built it**: `PackageSignature::verify()` against `config/release_verify_keys`
(see [What root verifies before a deploy](#what-root-verifies-before-a-deploy)).

- **`signed`** — the bytes are exactly what our release key signed, whoever
  queued the request. Root copies them into the tree, as it does for a
  marketplace install. The row records `plg_trust = 'signed'` (`thm_trust`
  for a theme).
- **anything else** — `unlogged` (signed by our release key but not shown to
  be in the public release log) included — the request fails with exit 3 and the verdict in its
  transcript, the staged bytes stay where they are, and the request panel on
  the Plugins or Themes page opens **the warning**: installing an unsigned
  package is extremely dangerous; it gets everything the site has, including
  all mail. The page shows the package's name, version, author and file count,
  the verdict, and one button, **Install anyway**. That button is a POST behind
  the second-factor step-up (`SessionControl::require_recent_second_factor`;
  an account with no second factor cannot press it). Once confirmed, the page
  mints an acknowledgement naming the step-up marker
  (`PackageAcknowledgement::mint`) and submits `install_package` again with it.
  Root checks the acknowledgement before anything moves
  (`PackageAcknowledgement::check`: the named marker row exists, is a `stepup`
  for the session the acknowledgement names, was fresh when the warning was
  answered, the acknowledgement is under fifty minutes old, and the requester
  is a live superadmin) and installs under the **unsigned restrictions**:
  root records `plg_trust = 'unsigned'`,
  writes an `unsigned_package_installed` event-log row, and emails every
  superadmin the name, version, approver, time and address with the warning
  repeated. A package whose verdict was `unlogged` takes the same path with
  its own warning ("signed by Joinery but not in the public release log …")
  and is recorded `plg_trust` / `thm_trust` = `'unlogged'`, with an
  **Unlogged** badge. Refusing it outright would gain nothing: removing its
  signature makes the same bytes `unsigned`. The plugin's `host_installer` is never run
  ([the converger skips it](#a-host-installer-runs-only-out-of-a-package-we-built)),
  the page shows an **Unsigned** badge until a copy Joinery signed is on disk
  again, and the health panel lists it.

The marketplace has no acknowledgement path: it is first-party only, so a
marketplace archive that does not verify is a publishing defect and
`install_plugin` / `install_theme` refuse it outright.

The database half of any install (tables, migrations, the row) is the
package's own code, so root never runs it, whoever built the package:
`install_extension.php` re-executes itself with `--register` as `www-data`
(`DeploymentHelper::asWebUser()`), and refuses rather than falling back to
root when it cannot. The email that tells the superadmins of an unsigned
install is sent by such a child too (`--tell-admins`), since sending mail
reaches the mail plugins; the row's trust value and the event log row are
root's.

**On a host that refuses unsigned packages** (`unsigned_packages=refuse` in
`/etc/joinery/host_restrictions/restrictions`, read through `HostRestrictions`;
a multi-tenant host, see [Installation](installation.md)) there is no way past
the refusal. The page shows "This host installs only signed plugins and themes"
with the package's facts and no button, `PackageAcknowledgement::mint()` refuses
before any step-up, and `install_extension.php` refuses an unverified plugin or
page theme with or without `--acknowledged`, and from disk even when its row
already says `unsigned`. A style theme still installs. Each refusal exits 3, as
any unverified package does. `PackageSignature::publisherBox()` is false there
whatever `config/` holds, and the host converger never takes the publishing-box
shortcut there.

**On the publishing box** (`PackageSignature::publisherBox()`: it holds
`config/agent_signing_key`) an uploaded unsigned plugin or page theme is refused
the same way, with "This is the publishing box: it installs only signed plugins
and themes" (`PackageAcknowledgement::refusal()`, which the page, `mint()` and
the installer share). That box runs a plugin's `host_installer` as root without
verifying it, and the acknowledgement is a database row the web tier can write,
so an unsigned upload there would hand web-tier code to root. Its own plugins
are written into its tree as source, and an install from disk still trusts them.

The shell form still works for a self-hoster with one, and is the same code:

```
sudo -u <tree owner> php utils/install_extension.php plugin --staged=<dir> [--replace] [--acknowledged]
```

`--replace` is needed to overwrite a package that is already installed; the
copy it replaces is kept under `.replaced/`. `--acknowledged` is the operator's answer to
the warning the command prints for an unverified package; the restrictions
apply exactly as they do from the page, with "an operator at a shell" as the
approver.

What a web-tier attacker gets from this: someone already running code as the
web user can write the step-up marker row and forge the acknowledgement, and
root will copy their PHP into `plugins/` — under the restrictions, with every
superadmin told. That is the accepted residual (the read-only tree's "nothing
persists" becomes "nothing persists unless they forge one row"); root never runs
their code as root. A stolen admin session cannot do it at all: the marker
needs the second factor at the keyboard.

### Root runs a plugin's file only out of the release's own copy

Every release's statement (`public_html/RELEASE_STATEMENT`) names each plugin and
theme it holds, with the hash of that package's signed list of files. It arrives
with the core, which root verified, and only root can change it. Root starts a file
of a plugin only when the plugin is that very copy. Signed alone is not enough: a
copy from an earlier release is signed for good, with every fault closed in it since.

The comparison is `ReleaseProvenance::standing()`, by hash and never by the plugin's
version number. A plugin that did not change keeps its hash from one release to the
next. The folder is held to the signed list the way an unpacked archive is
(`fresh`): a file beside the signed ones is a no, in a folder called `cache` too, since
the class loader would load it. Where the core has no statement, the signature alone
decides; one that cannot be read is a no. These ask:

- The converger, before a plugin's `host_installer` and `host_remover`.
- The Publish form's request on a site that passes releases on
  (`utils/root_request.php`), before it starts the Server Manager plugin's publisher.
- The package fix runner's timer, and the management agent before a plugin's script it
  runs as root. Both ask root's copy of the converger, which puts the
  `--check-tree` question first:

```bash
/usr/local/sbin/joinery-host-converger --check-package=PLUGIN SITE /var/www/html/SITE
```

An upgrade takes a theme or plugin only as the copy the downloaded core's statement
names (`upgrade_refuse_other_copy()`). Another copy under the name ends the upgrade
before anything is deployed; one the release does not hold is skipped.

So a plugin that is unsigned, edited, or older than the site's release stays installed
and active, and keeps what its installer set up. Its server part does not run again until
the release's copy is back: the Plugins page says `Host setup: refused`, with the reason.
For a local fork that takes **Updates from Joinery** turned on, and then an upgrade. The
host part of a plugin that the site's release does not hold is taken off by hand, by a
person who has read its `host_remover`.

The converger runs every active plugin's declared `host_installer` as root.
Before it does, it asks that of the plugin directory (`php utils/verify_package.php
<dir> --as-released`, a thin CLI over `PackageSignature`) and skips the installer, with the
verdict in the converger's log (the journal, `journalctl -u joinery-host-converger`, on a host with a data root; `/var/log/joinery/host_converger.{site}.log` on one without), on a no. The publishing box, which holds `config/agent_signing_key`,
trusts its own tree: every plugin there is the source the archives are built
from, and its live manifests are stale the moment a file is edited.

The host converger carries them out — a root timer running every minute, plus a
`.path` unit that fires the moment a request is queued, so an operator watching
a transcript sees it move in seconds. The queue is worked under the runner's
one lock (above), so two ticks inside one upgrade cannot both take it. The page that submitted the request polls
its transcript and shows it as it grows.

A machine with no converger cannot upgrade or install anything until it has one,
because nothing else can write the new code in. Every page that submits a
request says so before its button rather than after, and the request is written
either way — a converger that comes back finds it waiting. `install.sh` installs
one on every new box; `HostConvergerNotice` reports a missing or stalled one.

---

## Common Issues

**"The upgrade lock could not be taken":**

The message names the file and the reason. It is not another upgrade running; that says so. See § *The upgrade lock*.

**Permission Errors:**

One script sets every permission on a site, and it is the only thing that
should. Correcting them by hand risks handing the code back to the web user,
which is the state the ownership model exists to prevent.

```bash
sudo bash /var/www/html/{site}/maintenance_scripts/install_tools/fix_permissions.sh {site} --production
```

Where the web server's account owns the code itself, look at the code first: see
[A site whose code the web server could write](#a-site-whose-code-the-web-server-could-write).

**Validation Failures:**
- The most recent failed deployment is preserved in a `public_html_failed_*` directory
- Inspect for syntax errors or missing dependencies
- Fix and redeploy

**Preserved Theme Overwritten:**
- Check manifest has `"receives_upgrades": false`
- Restore from public_html_last/ if needed

**Rollback Failed:**
- Check public_html_last/ exists
- Manually restore from backup
- Fix permissions after restore

**Infinite Redirect Loop (site behind Cloudflare):**
If a site sits behind Cloudflare and the CF SSL/TLS mode is set to **Flexible**, Cloudflare proxies to origin over plain HTTP. A naive certbot HTTP→HTTPS redirect would bounce forever between CF and origin, taking the site down.

The Joinery vhost bakes a `RewriteCond %{HTTP:CF-Visitor} !"scheme":"https"` guard into the redirect rule, so it cannot loop in any CF SSL mode (or with no CF at all). The admin Settings page also surfaces a yellow warning banner whenever the platform detects it's being served from Flexible-mode CF — so the misconfig is visible without needing to read logs.

---

## Apache Vhost

Every site installed by `install.sh` has the same Apache vhost shape, regardless of whether it sits behind Cloudflare, behind another CDN, or is exposed directly to the public internet, and regardless of whether the origin has its own TLS certificate.

**Shape.** Defined by template files in `maintenance_scripts/install_tools/` (single source of truth per deployment mode) — `default_proxy_vhost.conf` for Docker reverse-proxy sites, `default_virtualhost.conf` for bare-metal sites. `install.sh write_universal_vhost` substitutes the placeholders (`{{DOMAIN_NAME}}`, `{{SITE_NAME}}`, `{{PORT}}`) and writes the result to `/etc/apache2/sites-available/${sitename}.conf`. `render_vhost.sh` keeps it current on every converge: a site's own vhost, and on a machine with container sites the proxy vhost of each, so a template change reaches sites installed before it. It writes only over its own earlier render, or a file that is exactly what a template in `vhost_history/` rendered to; a vhost somebody edited is left alone, with the new render beside it as `<site>.conf.new`. Apache is reloaded once for all of them and watched for a moment: if it stops, the previous vhosts are put back, Apache is started, and that render is not tried again until the template changes (`.<site>.conf.refused`).

**Every host answers on any address** (`*:80`, `*:443`) and is chosen by name, so a change of the machine's address (an IP swap, or a provider re-addressing it) needs nothing re-rendered. **A machine carries one bare-metal site.** Several sites share a machine through Docker, whose proxy vhosts are on any address too. Apache considers vhosts pinned to a connection's exact address before any `*` vhost, so a second, hand-made site pinned to the machine's IP would outrank the Joinery site on every request to that address.

- **The logs** of a bare-metal site, `{site}/logs/access.log` and `error.log`, are written by a process that is the web user, never by root: the folder is the web user's, and root would follow a link left there under a log's name. The vhost's `JOINERY_SITE_LOG` is that process; it opens the file anew for every write, so a rotated log needs no reload. Apache's lines reach it through a pipe with a tab in front, and it takes the tab off. A line too long for one write can arrive in two parts, and the second would begin a line with text its visitor chose, such as an address for fail2ban to ban; that part is written with `torn: ` in front, which no jail's filter matches.
- **Port 80** — proxies/serves traffic, plus a `RewriteRule` that redirects to HTTPS. The redirect carries a `CF-Visitor` guard so it cannot loop under CF Flexible mode and is a no-op when no CF is in front. A certificate challenge (`/.well-known/acme-challenge/`) is never redirected to HTTPS: it is answered over HTTP, and `www` sends it to the apex over HTTP.
- **Port 443** — reads the Let's Encrypt lineage at `/etc/letsencrypt/live/${domain}/` when one exists and the **placeholder certificate** at `/etc/ssl/joinery/${domain}/` otherwise. The directory is chosen by a per-site `Define` (`JOINERY_CERT_DIR_${sitename}`, set to the placeholder and overridden inside `<IfFile>` on the Let's Encrypt path), and the block is guarded on `${JOINERY_CERT_DIR_...}/fullchain.pem`. Apache evaluates `<IfFile>` and `Define` at config-parse time, so the switch to the real certificate happens on the reload after it lands. The placeholder is a ten-year self-signed EC certificate naming the apex and `www`, minted by `_placeholder_cert.sh` (`mint_placeholder_cert`) from `write_universal_vhost` at install and from `render_vhost.sh` on every converge, only when neither file exists. It is there so the site **answers TLS from the first minute**: an edge redirects the HTTP-01 challenge to https, and a box with no `:443` listener fails that hop (525) in Full mode too, so it could never receive its first certificate. Nothing trusts the placeholder and nothing is meant to — the `:80 → https` redirect stays guarded on the Let's Encrypt path alone, so a direct visitor is never sent onto a certificate their browser will warn about, and the retry timer's `have_real_cert` refuses to count it as done. With neither file (no `openssl` at install) there is no `:443` host, no parse error, and the site serves port 80. Under the same guard the `www` name has its own `:443` host on the same certificate, answering only with a 308 to the apex, so a TLS connection whose SNI is `www.<domain>` never falls through to the first `:443` vhost on the address — on a shared host that is another site's certificate *and* another site's content. Every `:443` host states the TLS policy in both templates: TLS 1.2 and up, forward-secret AEAD suites only, no session tickets.

**The origin certificate is issued for every install.** `install.sh` runs `provision_origin_cert` during install, and the rule it applies is *the name reaches this box* — which is what an HTTP-01 challenge actually requires, and which is true both when the name resolves to the box and when it resolves to an edge (Cloudflare, another CDN) that forwards to it:

1. **The name reaches this box** (`name_reaches_here`: a nonce is written where the site serves files, fetched through the name with redirects followed, and compared; it costs nothing at Let's Encrypt) → HTTP-01 through `certbot certonly --apache`, for the apex **and `www`** whenever `www` resolves and reaches here too. `--apache` answers the challenge through the running vhost; `certonly` keeps certbot from editing that vhost, which the renderer owns. A `--deploy-hook 'systemctl reload apache2'` is recorded as the lineage's `renew_hook`, so a renewal writes the files and reloads Apache and nothing else. Whether the name reached the box directly or through an edge is a word in the log, not a gate. Every certificate request, here and in the DNS-01 path, `issue_origin_cert.sh` and the mail gateway's installer, passes `--key-type ecdsa`: the key is elliptic-curve by statement, not by whatever the box's certbot defaults to.
2. **The name does not reach this box, or HTTP-01 failed**, and a matching DNS-API credentials file exists at `/etc/letsencrypt/<provider>.ini` → LE DNS-01 with the matching certbot plugin. Plugin map:

   | NS pattern                | certbot plugin              | credentials file                          |
   |---------------------------|-----------------------------|-------------------------------------------|
   | `*.ns.cloudflare.com`     | `certbot-dns-cloudflare`    | `/etc/letsencrypt/cloudflare.ini`         |
   | `awsdns-*`                | `certbot-dns-route53`       | `/etc/letsencrypt/route53.ini`            |
   | `ns[1-5].linode.com`      | `certbot-dns-linode`        | `/etc/letsencrypt/linode.ini`             |
   | `ns[1-3].digitalocean.com`| `certbot-dns-digitalocean`  | `/etc/letsencrypt/digitalocean.ini`       |

   Each plugin reads its credential file in its own standard format; certbot's docs cover the schemas.
3. **Neither path produces a cert** → the install proceeds on HTTP. The `:443` vhost stays dormant via the `<IfFile>` guard, and the retry timer below keeps asking.

All three DNS states at install end in the same place — a certificate for apex + www, renewing on certbot's timer, with the vhost untouched:

- **DNS points at the box:** issued during the install.
- **DNS points at Cloudflare (or another edge):** issued during the install, through the edge; the placeholder is what lets the edge's https hop complete. Cloudflare must be on **Full**, not Full (Strict), until the first certificate lands: Strict refuses the placeholder (526), so the challenge cannot get through. That is the one true limit, and the installer, the retry timer's journal line and the node's health panel all say so when they see it. The probe tells that case from the other way an https hop can fail: 525 or no answer means the hop reached no site here (`name_reaches_here` returns 2 for the first and 3 for the second). A site with no certificate at all has no `:443` host, so every certificate attempt (`provision_origin_cert`, each tick of the retry timer, `issue_origin_cert.sh`) first mints a missing placeholder and reloads Apache (`ensure_placeholder_cert`); on a Docker host, whose proxy vhosts are written once and never re-rendered, that is the only thing that makes one. A 525 with a certificate file in place is then the edge sending the name to another server, or Apache not answering on 443, and the probe says so.
- **DNS points nowhere yet:** the retry timer issues it once the name reaches here.

**Adding a new DNS provider.** Edit `detect_dns_provider` in `install.sh` — add one `case` clause mapping the provider's NS-record signature to its tag, and document the plugin package + credential file format in the table above.

**Issuing or re-issuing by hand.** `sudo /var/www/html/<site>/maintenance_scripts/sysadmin_tools/setup_ssl.sh <domain>` re-enters the same decision tree. `sudo .../sysadmin_tools/issue_origin_cert.sh <domain>` is the operator's tool for a name that needs `www` added to an existing lineage, or for a container's certificate issued on its Docker host: it probes reach for both names, prints the exact certbot line, asks, passes `--expand` only when the lineage already exists, reloads Apache and verifies at the origin with SNI that each name is covered. Neither deletes anything. `sysadmin_tools/strict_readiness.sh <name>=<origin-ip> ...` is the read-only check of the same fact from outside, one line per apex and www.

**A certificate deferred at install time arrives on its own.** When no certificate landed, `arm_ssl_retry.sh` installs `joinery-ssl-retry@<domain>.timer`: every five minutes it asks `name_reaches_here`, does nothing until a request for the name lands on the box, then issues once and disables itself. A self-signed placeholder does not count as done. The reach probe is what makes an indefinite retry safe — Let's Encrypt counts failed validations, and a failed probe is one HTTP fetch that costs nothing. A restore that lands the site on a different domain re-arms the timer for the new name and disarms the old one.

**Renewal.** `install.sh server` enables `certbot.timer` (or asserts `/etc/cron.d/certbot` where there is no systemd) rather than inheriting it from the package. `host_housekeeping.sh`, on every converge, sets every lineage the machine renews through Apache to `installer = None` with a `renew_hook` that reloads Apache (`host_files_heal_renewal_confs` in `_host_files.sh`), so certbot never edits a vhost. That covers every certificate on the machine, whatever its name, and a Docker host's proxy vhosts through the host's own converger; a lineage issued by webroot or DNS is left alone, and a `renew_hook` already set is kept. In `render_vhost.sh`, the lines certbot's Apache installer inserts (an `Include` of its options file and its redirect block) are recognised as certbot's, not an operator's, so a vhost carrying them is re-rendered rather than held for a hand-apply.

### The strict-ready contract

A node guarantees this to an owner who flips Cloudflare to Full (Strict), with no operator step on the node:

- The origin presents a certificate that names the apex **and `www`** under SNI, issued over HTTP-01 through the edge, with no credential file and no operator step.
- It renews on certbot's timer, and a renewal never edits the vhost.
- When renewal stops — more than a day past the two-thirds-of-life due date with the same certificate still on disk, or the timer off, or `www` uncovered — the admin header and the health panel (`includes/CertificateNotice.php`, `VaultHealth::checkCertificates()`) say so, with the command. They read the converger's certificate summary (`RootState::certificatesFile()`, root's `/var/lib/joinery/sites/{site}/certificates.json`), which the host converger writes from `/etc/letsencrypt` on every converge, and on a quiet tick once it is a quarter hour old or as soon as a certificate is issued or renewed; a managed node's management node watches the same origin certificate over the wire (`RunNodeUptimeChecks::check_cert_expiry()`).
- It answers TLS from the first minute, with the placeholder until the real certificate lands, so an edge that redirects the challenge to https can deliver it.
- The one limit: the edge must be on Full, not Strict, until the first certificate has landed. Strict refuses the placeholder, and the HTTP-01 challenge cannot get through. The retry timer keeps asking; the health panel says to set Full until then.
- On a managed node the management node also says when the origin answers with a certificate for other names — the placeholder, or a shared fallback vhost — because that is exactly what Strict would reject.
- The edge must let the challenge through. Cloudflare's Under Attack mode, or a firewall rule that challenges every request, stops Let's Encrypt's validator at the edge; renewal fails while that is on, the alerts say so, and nothing on the node can work around it. Outside that, the encryption mode does not matter once a certificate exists: Flexible, Full and Full (Strict) all pass the challenge.

---

## Rebuilding a site on new hardware

A restore brings back a site's data and leaves the target machine its own code and its own `config/` ([what a restore brings back](backups.md#what-a-restore-brings-back)): `Globalvars_site.php` holds the site role's database password and its `secret_box_key`, `backup_site_key` its identity as a recipient of its own backups, and all of that belongs to the machine. So a rebuild is **install, then restore onto the installed site**.

**Sealed values survive a chain rebuild only with `--adopt-secret-key`.** By default the new machine keeps its own `secret_box_key`, so every value sealed on the old one is dead there: stored credentials (the backup target, OAuth client secrets, IMAP passwords, cloud accounts) are entered again, and regenerable secrets are minted again, which changes the Joinery Direct signing key. `restore_chain.sh --adopt-secret-key` keeps the new machine's config and takes only the old machine's `secret_box_key` into it, so everything sealed there opens here. `restore_project.sh` has no such flag. See [Sealed Secrets](sealed_secrets.md#prevention--scrub-on-copy).

```bash
# 1. On the new box: server prerequisites, then the site
sudo ./install.sh -y server
sudo ./install.sh -y site --bare-metal <site> <domain>

# 2. Bring the backup down and restore onto it
bash maintenance_scripts/sysadmin_tools/restore_project.sh <site> <archive> --domain <domain> --force
#    or, for a chain:
bash maintenance_scripts/sysadmin_tools/restore_chain.sh <site> \
     --artifacts <chain dir> --key-file /tmp/k --domain <domain> --adopt-secret-key --force
```

Plugins and themes the site uses are fetched from the upgrade source. Those changed or made for the site come out of the backup and wait on the Plugins and Themes pages, off, until somebody puts them back there. Where the old machine was not broken into, `--with-code` takes its code along as it was.

The restore reconciles the result to the new box: the domain, the deployment shape (`docker` vs `baremetal`), the paths, a regenerated virtualhost, and an armed certificate retry. It **refuses** if the restored database will not open with the new machine's credentials, rather than leaving that to show up as `SQLSTATE[08006]` on every page. What it reconciles and why is in [Backups](backups.md#what-a-restore-reconciles).

Cross-shape rebuilds work in both directions with no extra step: a container backup landing on a plain server, or the reverse. Neither installs the virtualhost the backup carries — see the same section.

**The dashboard** copies a working node onto a new server from its backups: the node's **Copy** tab (Server Manager, *Site copy*) installs a dormant copy at the node's own release, backs the node up and applies that backup chain there, its owner approving each export on the node itself. It cannot rebuild a node whose server is gone: its **restore_project** / **restore_chain** jobs restore a node's own backups onto that same node, which must already have a working site to approve them.

**A PostgreSQL major-version jump needs nothing special, upwards.** The dump-and-restore path crosses it: a PG 16 dump restores onto PG 18 as an ordinary restore.

**Downwards it is refused.** A dump carries the syntax of the version that wrote it, so a newer dump cannot load into an older server. The restore reads the version out of the dump header and stops before touching the target database, reporting `RESTORE_SERVER_TOO_OLD`. The target must run a PostgreSQL at least as new as the source — which for a container target means a base image carrying it.

---

## Configuration

**Required settings** (in `/config/Globalvars_site.php` or stg_settings):

| Setting | Description |
|---------|-------------|
| `baseDir` | Base directory (e.g., `/var/www/html/`) |
| `site_template` | Site directory name (e.g., `joinerytest`) |
| `system_version` | Current version (e.g., `3.25`) |
| `upgrade_source` | URL of upgrade server to download from (e.g., `https://getjoinery.com`) |
| `root_node` | Domain of the deployment this code is written and published from. Empty everywhere else. Machine-written, not shown on the settings page. |
| `composerAutoLoad` | Composer vendor path |

**Note:** A site acts as an upgrade server when the `upgrade_server_active` setting (*This deployment publishes upgrades*) is on, or when the **Server Manager** plugin is active and the site has published at least one release. A publish that finishes turns the setting on (`SmPublishing::say_so()`), so a site that publishes has it on: the Upgrades menu item and root's package-fix scripts read the setting alone. A Server Manager site that has never published is a management node for its own sites only: it serves no releases, its Upgrades and Staged Rollout menus are hidden, and it offers no Publish until the setting is turned on. `DeploymentHelper::isUpgradeServer()` answers that question; use it rather than re-deriving it, so publishing and consuming behaviour cannot drift apart. The `upgrade_source` setting specifies where a site *downloads* upgrades from.

The distinction matters beyond the upgrade endpoint: any control that edits a file the upgrade replaces wholesale belongs only on a publishing instance, because on a consuming site the edit is discarded at the next upgrade. Version-controlled manifests like Joinery AI's [recipes.json](../plugins/joinery_ai/docs/overview.md#shipped-recipes) are for the same reason edited only on the publishing checkout.

### The database role

The website connects to PostgreSQL as the site's own role, `joinery_{site}`:
LOGIN, NOSUPERUSER, NOCREATEROLE, CREATEDB, CONNECTION LIMIT 100. It owns the
site's database and every object in it and nothing else, so the connection a
request runs on can touch the site's own tables and no other database, no role
and no server setting, and `COPY … TO PROGRAM` is refused. CREATEDB is what the
test runner (the test database) and the backup verifier (its rehearsal
database) need; neither is a superuser right. `dbusername` / `dbpassword` and
the `_test` pair in `config/Globalvars_site.php` name that role.

The `postgres` role has no password. The shell tools run as root
(`backup_database.sh`, `restore_database.sh`, `copy_database.sh`,
`backup_project.sh`, `remove_account.sh`, `site_db_role.sh`, `_site_init.sh`,
the Mailbox installer and remover) sign in as `postgres` over the local socket
by peer, through `_pg_admin.sh`: `pg_hba.conf`'s `local all postgres` line
names `peer map=joinery_admin`, and the `joinery_admin` map in `pg_ident.conf`
lets `root` and the `postgres` Linux user act as `postgres`. Nothing else can
sign in as `postgres`, over the socket or TCP.

**A root script never reads or writes a site's tables as `postgres`.** The
site's role owns its database, so it can put a view with a function behind it
where a table was, and whoever reads that name runs the function with their
own rights. Such a script calls `site_psql CONFIG …`
(`install_tools/_site_db.sh`), which signs in as the role in the site's config,
and checks what comes back as any value from outside. `postgres` is for what
only it may do: a role, an owner, a new database. It does that from the
`postgres` database, or, where the statement has to run inside the site's, with
`PGOPTIONS="$PG_ADMIN_PINS"` (`_pg_admin.sh`), so a search path or a role the
site set for its database does not reach the session.
`tests/schema/site_db_sign_in_test.php` reads every shell script for this rule.

`host_housekeeping.sh` (section 10d2) keeps the map and the line on every
converge. It changes the line only when every site config on the machine can
be read and none names `postgres` with a password, in either pair, since such
a site's scheduled backup signs in that way as `www-data`. A machine held that
way names the config on every run, and `_pg_admin.sh` signs root in with the
password the machine holds (`config/db_admin.php`,
`/root/.joinery_postgres_password`, a container's `POSTGRES_PASSWORD`, or that
config). Where the peer line is in force with such a site present (`install.sh
server` run over it, a container started on an image that carries the line),
`site_db_role.sh` gives the site its role: the server step, the container's
start and housekeeping each run it. Once root's peer sign-in is proved and
nothing holds the machine, housekeeping clears the role's password, removes
each `config/db_admin.php`, and removes `/root/.joinery_postgres_password` on
a machine with a site. A proof PostgreSQL refuses puts the earlier line back.

`maintenance_scripts/install_tools/site_db_role.sh SITENAME` (as root) does
all of it, idempotently: creates the role once, re-asserts its attributes and
password every run, hands the database and its objects to the role
(`_db_ownership_sql.sh`, one `DO` block over tables, sequences, views,
functions and types in `public`; never `REASSIGN OWNED BY`, which would move
every database on the server), rewrites the four config literals
(`_set_site_db_role.php`, leaving every other byte).
`_site_init.sh` runs it for a new site twice: before the schema loads, with
`--empty` (the proof that the role connects then reads no table), and after.
So the install file is loaded as the site's own role and never as `postgres`.
It is read whole by `_dump_check.php` before a database is made, and a file that
is damaged or cannot be loaded safely ends the install there. The load is one
transaction; when it fails, the database this run made is dropped again and one
that was there before is left alone, so the next run starts from the beginning.
`upgrade.php` runs the script as root on every upgrade, after the last step that touches the schema,
because the upgrade keeps the connection it opened as whatever role the config
named when it started, and what that connection created is owned by that role.
A site still connecting as `postgres` gets its role at that step. `fix_permissions.sh`
holds any `db_admin.php` still on a machine at 0600 root:root and leaves it out
of the `config/*.php` sweep. A restore takes the dump's `OWNER TO` statements
out before the load and hands the restored database to the site's role after
it, so a dump from before the role existed, or from another site, comes back
owned right; a restored config still naming `postgres`, or a role the server
lacks, is given its role in the same run when the restore runs as root. The Postfix role (`iemap_*`) and its grants are untouched: grants,
not ownership.

### PostgreSQL and PHP memory

`maintenance_scripts/sysadmin_tools/tune_postgres_memory.sh` sizes PostgreSQL from the RAM
the machine actually owns and writes the result as `conf.d/20-joinery-memory.conf`:
`shared_buffers` at 20% of the budget (floor 64MB, cap 2GB) and `effective_cache_size` at 50%.
It is idempotent, writes nothing when the drop-in already matches, and restarts the cluster
unit (`postgresql@{version}-main`) only when it wrote. `--dry-run` prints what it would
write; `--no-restart` writes without restarting; `--reload` writes and reloads, so a changed
`shared_buffers` waits for the next restart, and the host report shows it pending.

`tune_php_fpm.sh` sizes PHP-FPM's worker pool from the same budget. The split lives in one
sourced file, `sysadmin_tools/_memory_plan.sh`, which both tuners read:

| Figure | Rule |
|---|---|
| Budget | `--ram-mb`, the cgroup limit, or `MemTotal` less the host reserve (below) |
| PHP workers (`pm.max_children`) | (budget − `shared_buffers` − 128 MB) ÷ 40 MB, at most 8 per CPU, at least 3, at most 80 |
| Spare workers | start 2, keep 1 to 3 idle, never more than the pool |
| `max_connections` | the workers plus 20 (scheduled tasks, the agent, a backup, maintenance), written for a container's budget |
| `max_locks_per_transaction` | 256, written wherever `max_connections` is |

The 128 MB is everything in a site that is not a PHP worker: PostgreSQL's own processes,
Apache, PHP's master and opcache, cron, and the kernel memory a container is charged for. The
40 MB is one worker with the database connection it holds. At 256 MB that is 3 workers and 23
connections; at 512 MB, 7 and 27; at 1 GB, 17 and 37.

**The room for locks.** PostgreSQL holds the locks of all its connections in one room, sized by
`max_connections` and `max_locks_per_transaction` together, so fewer connections means less
room. A database restore needs a lot of it at once: dropping the old schema locks every table,
index, constraint and default in it, about 5,200 for a full site. At 23 connections 256 gives
room for some 23,000, where the packaged 64 gives about 6,300; a machine that keeps the packaged
100 connections has about 14,900. `tests/backups/restore_lock_room_gate.sh` drops the site's
schema on a PostgreSQL set like the smallest container, and fails when the schema has outgrown
the room.

**The CPU ceiling.** Most of a worker's time is a wait on the database, an IMAP server or an
outside API, so more workers than CPUs is right; past 8 a CPU a burst of heavy pages queues in
the CPU's run queue, holding memory, instead of in PHP-FPM's listen queue. The CPUs are
`nproc`, lowered by a cgroup quota (`cpu.max`), which counts as it is: half a CPU allows 4. The
minimum of 3 wins over the ceiling: an AI chat turn holds a worker for its whole run, so on two
workers one chat is half the site.

**The host reserve.** A machine that is its own site runs more than its site: the agent,
sshd, fail2ban, journald, the mail filter, sometimes the office editor. Its budget is
`MemTotal` less a reserve for those: 384 MB, 128 MB more when rspamd is installed, and the
office editor's own `MemoryMax` when its unit is installed (`MEMORY_PLAN_RESERVE_*` in
`_memory_plan.sh`). A 2 GB machine with the mail filter has 1,497 MB: `shared_buffers` 299 MB
and, on one CPU, 8 workers. The host report shows the reserve beside what the machine's other
processes actually hold, so a reserve that has drifted from the machine is seen.

The pool is written as `pool.d/zz-joinery-memory.conf` for every PHP version installed: a
second `[www]` section, read after the packaged `www.conf`, overrides only the lines it names.
Its `; joinery-plan:` line names the budget, its source, the reserve and the CPUs; the host
report reads it. Where `max_connections` was set by hand below the pool plus 20 (a `conf.d`
file of its own), the pool is held to what that leaves. A change reloads PHP-FPM, never
restarts it; with `process_control_timeout = 10s` (host housekeeping's
`zz-joinery-status.conf`) a reload lets a request in flight finish, where PHP's packaged 0
cuts it. A bare-metal machine keeps PostgreSQL's packaged 100 connections, which hold the most
workers the plan gives (80) plus 20.

**One site directly on a machine.** A machine runs one site directly (with its own test site,
which shares its PHP workers); `install.sh site` refuses a second. Several sites share a
machine as containers, each sized from a budget of its own. The root helpers a site asks for
through its root request queue (the mail gateway, the mail listener, the DKIM key helpers, the office editor) and the
document parser's jail serve that one site and its test site: a helper takes a site or domain
name and does not check that it belongs to the caller, because on the machine there is no other.

"RAM the machine owns" is the whole question, and on a shared host only the container knows
the answer. The budget is resolved in one order, and the script skips rather than guesses:

| Source | When it applies |
|---|---|
| `--ram-mb=N` | Always wins when given |
| The cgroup limit | The container has a memory limit |
| `MemTotal` | This is not a container |
| *skip, exit 3* | A container with no memory limit |

The last row is the case with no honest answer: `/proc/meminfo` reports the host's memory,
which is not the container's to size from, and every container on that host reads the same
figure — eight containers each taking 20% of one host claim 160% of it. PostgreSQL keeps its
packaged settings until the container is given a budget.

**Where it runs.** On bare metal, `install.sh server` runs both tuners during the install: that
host is the machine. Host housekeeping runs both again on every converger run, PHP-FPM with a
reload and PostgreSQL with `--reload`, never a restart: it runs every minute, and a restart
drops every connection the site holds. On Docker both tuners run from the container start command
on every start, each before the service it sizes starts, so the values apply from the first
process. It is deliberately not part
of the base image — `install.sh server` is what `docker build` runs to bake that image, so a
figure computed there would be the build host's RAM, frozen into the image and shipped to
every container on every host — and deliberately not in `_site_init.sh`, which runs only on
first boot while `/etc/postgresql` is reset by a container rebuild.

**Giving a container a budget.** `install.sh site --memory=SIZE` (any size Docker takes:
`512m`, `1G`, `1.5g`; at least `6m`) sets the limit, and `--memory-swap` is pinned to the same
figure so the cap is not doubled by swap. The size is checked before anything is stopped. The
limit is recorded in the site's run spec (below), so every later rebuild keeps it; a rebuild
given another `--memory` records that one instead, and `--memory=none` lifts it.
`docker update --memory=512m --memory-swap=512m NAME` changes a running container's budget
until its next rebuild, which reads the run spec again. The container picks up the sizing at
its next start. Containers are unlimited by default: a limit that arrives uninvited OOM-kills a site
that was fitting fine, so it is a decision for whoever knows how many sites share the host.
On any host running more than one site it is worth setting — it is the only thing that tells
each container what share of the host is its own.

**CPU and process ceilings.** `install.sh site --cpus=N` caps the container at N cores
(`1.0`, `0.5`; at least `0.01`), and PostgreSQL's parallel workers follow it
(`tune_postgres_memory.sh` reads `cpu.max`). Without a ceiling, sites on a busy host still share
the CPU evenly, because Docker gives every container the same weight. `--pids-limit=N` caps the
container's processes and threads together, so a fork bomb stops there. A new site gets 512;
an idle site runs 54 to 75 processes and threads, so a value below 128 is refused because the
site would not start. Both are recorded in the run spec like the memory budget: a rebuild keeps
them, a rebuild given the option records the new value, and `none` lifts either. A bad value is
refused before anything is stopped, and the message says whether it came from the option or the
run spec. A CPU ceiling above the CPUs Docker counts on the host (`docker info`'s `NCPU`) is
refused the same way, since Docker would refuse it only after the old container was gone; the
rebase and code-volume scripts check the spec for this before they stop anything too.
`docker update --cpus=N NAME` changes a running container until its next rebuild. On a
bare-metal site all three options are refused.

**The run spec.** A Docker host keeps one file per site, `/etc/joinery/sites/{site}/run_spec`,
that records how its container is run: hostname, restart policy, memory, CPU and process
limits, published ports and volumes, and the site's own network (`network=`, `bridge=`,
`subnet=`, `subnet6=`; see the installation guide's Each site's network). It holds no secret; the environment travels as an env
file. Everything that creates a site container builds its `docker run` arguments from it
(`_site_run_spec.sh`'s `run_spec_args`): `install.sh site`, `rebase_site_container.sh` (whose
rollback recreates the old container from the copy it kept, checked before anything is
removed) and `migrate_site_to_code_volumes.sh` (which adds its new volumes to the spec).
Nothing rebuilds a container's arguments from `docker inspect`, which would drop its limits.
`run_spec_args` also makes the network the spec names exist, exactly as the spec says, before
it gives `--network`, so no caller can run a site onto a missing or different network.
`install.sh` writes the web and database ports and the standard volumes; any other published
port or volume in the spec is the site's own, and a rebuild keeps it.

A container made before the file existed has it read from Docker once, by whichever of those
runs first, while the container still exists. Anything a spec cannot carry (a bind mount,
added capabilities, privileged mode, a network other than the default or the site's own, extra hosts, devices, a CPU quota or
set, restart retries, swap set apart from memory) stops that read with the thing named, and
nothing is changed: recreating the container would lose it. Each line is checked when written
and when read: a value that would not be exactly one argument, or a newer format than the
script reads, is refused. A rebase swapped before run specs existed rolls back from the
argument list it kept then. `remove_account.sh` removes the file, and the site's network, with
the site.

### The deploy tier

`php tests/run.php deploy` is the set `upgrade.php` runs after a swap. It pulls in no other tier and no other tier pulls it in.

It exists because `safe`, `db` and `test-db` are **development** gates. They run in a checkout and are entitled to assert things about one: that the full first-party plugin set is present, that the components manifest lists what the repository holds, that `maintenance_scripts` has the layout the installer expects. A deployed site has none of that and never should — it carries the plugins it uses and no repository around it. Eleven of those suites fail on a production node, for reasons that say nothing whatever about the release.

So `deploy` asks the only question that means anything on a node: **does the code that just landed run on this machine.**

| Check | What it catches |
|---|---|
| `deploy_syntax_sweep` | Every deployable PHP file compiles. The failure in scope: an edit left half-finished on the publishing box, in a file loaded on one page, waiting for someone to visit it. |
| `deploy_bootstrap` | Core classes load, the database is reachable, every core vault consumer's file loads (`PluginBootstraps::failed()` is empty), every vault hook an active plugin declares is read and can be called and its obligations agree with its entries (`VaultDeclaredHooks::deployFaults()`; a plugin Joinery did not build is named and not judged, since nothing reads its hooks on any release), `settings.json` / `admin_menus.json` / `install_bundles.json` parse, the licence shipped. Catches a class that moved between core and a plugin, a require pointing at a path the release removed, or a plugin the release does not replace (a local fork, one the upgrade source does not publish) whose code names something the new core no longer has. |
| `deploy_site_responds` | The homepage and sign-in page come back without a 5xx, through Apache and the theme. The only check that exercises the web SAPI. |

Five rules for anything added to it:

- **No assumption of a repository.** Not the plugin set, not the theme set, not a git checkout, not a sibling directory.
- **Reads only.** It runs on production, after a swap, with a rollback hanging on the result.
- **Core's own, in `tests/`.** A plugin's `tests/` is no part of the tier.
- **A suite runs as the web user.** The upgrade and the publish that start the tier are root; the runner starts each suite as `www-data`, because a suite loads the site and its plugins. A suite that does root's own work declares `needs: [root]` ([Testing](testing.md#deploy-is-not-a-development-tier)).
- **An unreachable dependency is a SKIP, not a failure.** Reverting a working release because a socket would not open is worse than the thing being guarded against.

The sweep compiles rather than lints: `opcache_compile_file()` parses without executing, doing the whole tree in about a second where `php -l` per file takes over a minute. One process shares one symbol table, so two files that legitimately declare the same function name collide — anything that fails the fast pass is re-checked with an isolated `php -l` before it counts.

### Where a site's `upgrade_source` comes from

The setting is bounded: an `https` origin with a host name and optional port and nothing after it, vault gated like every setting that decides what the server runs. Root verifies every archive it downloads against the release key before deploying it, so the setting chooses where a verified archive is fetched from and nothing more — pointing it at a server serving anything else gets a refused upgrade with the verdict, and the bound keeps a typo from becoming that refusal.

It is not a decision anyone makes twice. `_site_init.sh` writes it at install time from the endpoint the install actually fetched its code from — `install.sh`'s `UPGRADE_SERVER`, which defaults to `https://getjoinery.com` and is overridden with `--upgrade-server=URL`. One rule covers both audiences: leave the flag off and the site tracks stable releases; pass it and the site follows wherever it was installed from.

### The root node

One deployment is the origin of the estate: the code is written there, and the
themes and plugins are published from there. The `root_node` setting names it
by domain — `build.getjoinery.com` — and a site is the origin when its own
`webDir` matches that name. It is machine-written and never rendered on the
settings page, because it is a fact about the estate's shape rather than a
preference anyone tunes.

Naming it by domain rather than raising a flag is what makes a site copy or a
restored backup safe. The copy carries the same value, which still names the
origin, and the copy correctly concludes it is not the origin itself.

Five behaviours follow from it, each fixing a state that has no sensible
reading otherwise:

- **It serves its own catalog.** `MarketplaceClient::source()` answers with
  the site itself rather than `upgrade_source`, so the Marketplace lists what
  is actually on this disk. `upgrade_source` records where a site was
  installed from, which on the origin is a site running an older copy of this
  very tree — reading a catalog from it offers to install yesterday's theme
  over today's.
- **It sees every package.** An `audience` naming a customer's sites does
  not have to also name the origin; see
  [Plugin Developer Guide](/docs/plugin_developer_guide.md).
- **It refuses to upgrade itself.** `upgrade.php` stops before its first fetch,
  because applying the last release published from here would replace new work
  with an older copy of itself. Serving upgrades to other sites is a different
  branch and is unaffected — the origin still publishes normally.
- **It always may mint a release number.** Everywhere else that is decided locally, by whether the tree has moved past what upstream delivered; on the origin it must not depend on anything — see [The release channel](#the-release-channel).
- **It refuses to install over itself.** Everything in its catalog is already
  on its disk, so a marketplace install, or the upstream refresh a plugin
  install performs, could only overwrite the working copy with an archive of
  itself. The publisher caches archives per version, so an edit made without a
  version bump would be replaced by the code it replaced.

Every other site leaves `root_node` empty, which is the ordinary case and
changes nothing: empty answers every question it is asked with "not the
origin", so there is nothing to configure on a node and nothing that can be
forgotten there.

### The release channel

`getjoinery.com` serves stable releases. It is a site rather than a flag on a row: no schema, no promotion state to forget, and it reuses the chaining `utils/latest_release` already implements.

A release reaches it by being published *there*, and `publish_upgrade.php` builds its archive from the tree of the site it runs on. The origin, `build.getjoinery.com`, builds and signs every release and manages two machines, dev's and getjoinery's; each takes the release from it and passes it on, dev to its test sites and getjoinery to the world. Root is never logged in anywhere:

1. Publish on the origin (Upgrades page).
2. Apply Update on the getjoinery node (the origin's dashboard: node detail, Updates tab).
3. Publish on getjoinery's own Upgrades page. Root on that server builds the archives from the release it now runs, file for file as received. The origin does not publish for a site that passes releases on.

Dev takes the same three steps, and then rolls the release out to the sites it manages from its own Upgrades page.

On a management node's own machine, steps 2 and 3 are also one button: while a node is behind the version its Updates tab offers, **Apply and publish** sits beside **Publish on {node}**. It queues the apply with the publish that is to follow it recorded on the apply job (`then_publish`: the notes, the version offered, and Deploy to all managed nodes when the node is this management node itself); nothing about the publish goes to the node with the apply. Within a minute of the apply finishing, the `AdvanceStagedRollouts` task judges it by the staged rollout's gate — job completed, deploy tier passed, nothing rolled back, at least the version offered — and queues the publish of the version the node reached, with those notes; an apply that fails the gate is not published, and its job page says why (`ApplyAndPublish`). Auto-notes on that form drafts through the version the apply brings in.

**Only the site that authored the code may mint a release number.** `DeploymentHelper::mayMintReleaseVersion()` answers that from a local fact — whether the running `VERSION` is still exactly what `upgrade_received_version` says upstream delivered — and the publisher asks before anything else: a site running what it was handed republishes that number, and refuses a version that differs from it. So step 3 takes release notes and nothing more; the number is already decided by what step 2 delivered.

The question is deliberately local. Asking which site is the origin would mean every deployment had to be told, and a deployment that was never told reads as free to mint — so the rule would fail exactly where nobody had thought to apply it. The one exception is the origin itself, which always may mint: its `root_node` is already set, and its authorship should not hang on never having received an upgrade — a restore or one accidental `upgrade.php` run would otherwise strand it. A site that has received something but cannot read its running version at all is refused; minting is the unrecoverable direction. An install from a release counts as a delivery: `_site_init.sh` records the installed version as `upgrade_received_version` when the tree's `RELEASE_MANIFEST` lists the `VERSION` file as installed, so a site that has not upgraded yet republishes the release it was installed from. A tree installed from source, with no manifest or with one left from an older release, records nothing.

**A site another management node manages never mints.** `DeploymentHelper::publishes()` gives the whole answer in three words: `new` (a publish here writes a new number), `received` (it republishes the release the site was handed) or `nothing`. A site whose agent is connected to another management node (`agent_join_state`, which the agent writes itself) is upgraded by that node, so the code it runs is that node's to hand it: it answers `received` while it runs exactly what it received, and `nothing` while it does not, because an edited or half-upgraded tree is no signed release to pass on. The publisher, the Upgrades page and the `publish_upgrade` root request each say so and write nothing; the fix is to upgrade the site from its management node. `mayMintReleaseVersion()` is `publishes() === 'new'`. The setting is the site's own, so this guards against an accident; what stops a site publishing what it should not is that it holds no signing key.

A site that may mint never gives a release a number at or below the one upstream delivered to it (`DeploymentHelper::atOrBelowDelivered()`): the site it took its code from minted every one of those, whatever release rows this site holds. A box that becomes the origin is installed from the origin before it, so with no version given it publishes the number after the one it runs (`nextReleasePatch()`), and a lower number given by hand is refused as already existing. A `VERSION` with no release row, left by a publish that stopped, is published again under its own number, and a number already in the public log is passed over. The Upgrades form offers the number the publisher would take, and says why when it is not simply the next one: both ask `ReleaseNumber::next()`.

```bash
# on getjoinery, after upgrade.php brings it to 0.8.199
sudo /usr/bin/php plugins/server_manager/includes/publish_upgrade.php "release notes"
# -> Republishing 0.8.199 -- this deployment is running exactly what it received, not new work.
```

The rule guards a failure with no local symptom. Auto-detect reads the next patch from `VERSION`, so upgrade-to-0.8.199-then-publish would emit 0.8.200 carrying 0.8.199's code, and the origin's next publish would mint 0.8.200 from a different tree. Two archives, one number, and nothing notices: the downgrade guard rejects only *lower*, and the duplicate check reads the local `upg_upgrades` table, which does not hold the other site's rows. The check sits ahead of the auto-detect block precisely because an explicitly supplied version skips that block — a guard inside it would protect only the case nobody gets wrong. The dashboard's publish form is covered too: on a site that may not mint, it offers the running version read-only rather than the next patch.

**A site that republishes serves the release it received, file for file.** Every archive — the core, each plugin and each theme — is staged from exactly the files its received, signed `RELEASE_MANIFEST` lists, each copy checked against the listed hash (`TreeManifestPublisher::republish_artifact()`), and the manifest ships alongside unchanged. A file in the tree that no manifest lists does not ship. A listed file that is missing, or whose bytes differ, refuses the publish and names the file; upgrading the site again restores it. Nothing is regenerated or rebuilt first: the install SQL is the received one (never dumped from the republishing site's own database), `VERSION` already reads the running version, component versions are not auto-bumped, and the agent, relay-sealer, mail-gateway, parser-jail and support-bundle builds do not run. The archive's `config/default_Globalvars_site.php` is copied from the manifest-checked `maintenance_scripts/install_tools/` template, as the authoring site's is.

**Every package is checked before anything is written.** Right after the core is staged, and before the release row is saved or an archive of the release before is deleted, one pass stages every plugin and theme (`TreeManifestPublisher::republish_packages()`). A package that cannot be passed on refuses the publish with everything as it was, and the refusal names every such package, each with its reason. The archive loops tar those same stages, so what was checked is what ships.

Which packages is the release's own word. Its statement names each plugin and theme and records each one's manifest (`ReleaseProvenance::read()`'s `packages`), and the publish reads it from the core it has just staged:

- A package the statement names is staged from its received manifest, and that manifest must be the one the statement records. A copy an earlier release left behind matches its own manifest and is refused here: "this is not the copy release X holds".
- A package on disk that the statement does not name is the site's own (an upload, a theme written there). It is left out of what is passed on, and the transcript says so.
- A named package that is not on disk refuses the publish on a site that has published before, and is listed as not passed on at a site's first publish. Upgrading the site again fetches a missing package from its source; where the source is itself a site that has only made its first publish and does not hold the package, it is there to fetch once that source has upgraded again. The refusal names each package.
- A plugin's own libraries are checked on the staged plugins and the staged core's lock, and on no other folder.

A release that carries no statement names nothing, so every package on disk that does not say `included_in_publish: false` or `deprecated` is staged and none is left out: a folder with no signed manifest may be a damaged package of the release. The refusal for one says that the site's own package is left out by `"included_in_publish": false` in its manifest.

A site that has never received an upgrade mints freely, as does one whose tree has moved past what it received. That is every independent deployment: it authors its own code, and it is configured with nothing.

The ordering earns something beyond housekeeping: getjoinery is running the code it serves, so a build reaching strangers has at least come up on a real site first.

getjoinery keeps `upgrade_source = https://build.getjoinery.com` permanently, which is not circular — upgrades flow *into* getjoinery from the origin, releases flow *out of* getjoinery to the world. Dev's `upgrade_source` names the origin the same way.

**A site that passes releases on does not hold the origin's signing key.** A site whose `config/agent_signing_key` is the key that built the agent it ships signs its own tree, and a republish of a tree signed that way is refused; it has a key of its own, minted at its first publish.

`latest_release` also accepts `?version=X.Y.Z` to serve one specific published release, for reproducing a build. Installers use plain `latest_release`: a pinned installer needs a bump on every publish, and a stale pin hands out old code to people who asked for current code.

---

## Marketplace

The marketplace admin page lets superadmins browse themes and plugins available on the upgrade server and install them with one click. It is the primary way a site adds plugins and themes — the ZIP upload on the Plugins/Themes admin pages is the secondary path, for custom packages that are in no catalog. Because node upgrades only refresh packages already on disk, the marketplace is how a site *acquires* one it doesn't have.

**Admin Page:** `/admin/admin_marketplace` (permission level 10), opened from **Add New** on System > Plugins and System > Themes
**Files:** `adm/admin_marketplace.php`, `adm/logic/admin_marketplace_logic.php`, `includes/MarketplaceClient.php`

The client is core and ships to every site; only the *source* site needs the server_manager plugin (it serves the catalog). The same operations are exposed as API actions: `marketplace_catalog` (read) and `marketplace_install` (write), both superadmin-floored — `logic/marketplace_catalog_logic.php`, `logic/marketplace_install_logic.php`.

### How It Works

1. `MarketplaceClient` fetches the catalog from the upgrade server (`publish_theme?list=themes` and `?list=plugins`)
2. Compares with locally installed themes/plugins
3. Shows a card grid with install buttons for items not yet installed
4. Install queues an `install_plugin` / `install_theme` root request and the page shows its transcript; root downloads the tar.gz into a working directory of its own, verifies it against the release key (`PackageSignature`), and only then puts it in place (`AbstractExtensionManager::refreshFromUpstream()`, run by `utils/install_extension.php`). The API action answers with the request id, which the caller polls through `root_request_status`.
5. After install, files are on disk and synced to the database — user must activate separately via Themes or Plugins admin page

The marketplace is first-party only: an archive from it that does not verify is refused outright. So is one from a newer release than the site runs, and the page says to update the site first ([Plugin Developer Guide](plugin_developer_guide.md#a-package-from-a-newer-release)). Nothing in the web tier downloads or extracts an archive; `refreshFromUpstream()` throws from a web request.

### Prerequisites

- `upgrade_source` setting must be configured (URL of the upgrade server), or
  the site is the origin named by `root_node` and serves its own catalog
- The upgrade server must have the **Server Manager** plugin active

### Overwrite Protection

- A marketplace install of a name already on disk replaces the directory with the verified archive (`refreshFromUpstream()` sets the old copy aside as `.refresh-<name>-<pid>` until the new one is fully in place, and sweeps a stale one at its next run). It refuses when the live manifest says `receives_upgrades: false`: that directory is a local fork, and the refusal names the Updates from Joinery switch as the way to take the shipped version instead.
- **A local fork** — a live manifest saying `receives_upgrades: false` — is carried over the incoming copy by every deploy, whatever the incoming manifest says (`DeploymentHelper::preserveReason()`). Every uploaded package is marked one when it is installed. Turning **Updates from Joinery** on, on the Plugins or Themes page, writes `true`, and the next deploy replaces the directory with the shipped version. A mark the operator has set counts from the moment it is set, while root's write is still queued (`DeploymentHelper::queuedUpdateMarks()`); `public_html_last` is the undo.
- **Where a fork cannot be made.** Two kinds of site hold every package exactly as their release has it, and refuse to make a local fork of one (`AbstractExtensionManager::forkRefusal()`). The site releases come from: its tree is the release, no deploy lands there, and the mark would be an uncommitted change in the tree that follows the public repository. And a site that passes on the release it received (`DeploymentHelper::republishes()`: other sites upgrade from it and its publish is not a new release), for a package that release holds: a fork is not what the site received, and its publish refuses to pass it on. The refusal is asked wherever a fork is made: the Updates from Joinery switch and Keep my changes (the page, and the `set_receives_upgrades` root request, which decides for itself), and an upload (the page, and the installer). On those sites the pages show "Updates from Joinery: always on here" in place of the switch. Turning updates on is never refused. Such a site may still hold and fork its own packages, which its release does not hold. A fork is made on a site no other site upgrades from.
- **A fork remembers what it started from.** When the mark is written `false`, the site writes `FORK_RECORD` into the fork's folder (`ForkRecord::keep()`): the hash of the package's signed file list, the key that signed it, the package's version, and the release, public commit and publish time its `RELEASE_STATEMENT` names. The site writes it only for a list a key it trusts that day signed, so the record still answers after that key is retired. It counts while the list on disk is the one it names and the manifest says `false`; turning Updates from Joinery on removes it. `ForkRecord::of()` reads it, and with the list tells the files apart: changed, added, removed, and any it could not read. The Plugins and Themes pages show "started from 1.3.5, release 0.8.537" and those counts under the **Local fork** badge, opening to the file names; the Updates page has a **Started from** column. A fork with no signed list, or one whose key was retired before any record was kept, reads "starting version not known". An upload never brings a record of its own (the installer removes one), a replace by upload carries the record of the copy it replaces when both hold the same signed list, and Download leaves the file out of the ZIP. The record says what the site holds and guards nothing: whoever can write the folder can write it. A fork still reads `tampered` to every check that asks whether a package is exactly what was shipped.
- **A fork is told which security fixes it lacks.** A package's manifest lists the versions that fixed a security problem (`security_fixes`, see the [Plugin Developer Guide](plugin_developer_guide.md#marking-a-security-fix)). The catalog carries each package's list, and the site keeps it with the catalog it remembers. A fork lacks a fix when the source lists an entry whose version is not a key in the fork's own manifest (`ForkRecord::lacks()`): entries are never removed, so a copy that does not list a fix was made before it, and no version is compared with another. The Plugins and Themes pages show "Security fixes published for this plugin that this copy does not list:" and each fix under the **Local fork** badge, nothing when there is none, and "not known" with the reason on hover when the site cannot tell: it remembers no catalog, the source did not say, the source lists a fix in a form this version of Joinery cannot read, the source does not offer the package, the fork's manifest cannot be read, or the remembered catalog is more than a week old and says "none". The site releases come from has no source to ask and shows "not known". A fork's owner who makes a fix by hand adds its entry to the fork's manifest.
- **An edit made on the node** leaves a package Joinery's: it is not a fork until the operator says so. The Plugins and Themes pages compare each shipped, non-fork package's files with its signed listing (`PackageSignature::editedSinceInstall()`, once per page load, reading only the files and the node's key) and show **Edited since install**, naming the first differing file, beside one that no longer matches. **Keep my changes** marks it a local fork through the same `set_receives_upgrades` root request as turning the switch off, and the confirmation says the cost. An edited package that is not a fork is still replaced by the next deploy, and the deploy's package table says so: "Edited here, will be replaced", with the file. An unsigned package has no listing to compare with and is never reported as edited.
- An upload that names an installed package shows the replace panel on the Plugins or Themes page (both copies' version, author and file count; Replace or Discard). Replace queues `install_package` with `replace: true`, and the installer sets the installed copy aside as `.replaced/<name>.<UTC time>` in `plugins/` or `theme/` (`DeploymentHelper::setAsidePackage()`, the newest kept copy of a package only) after the verdict and the acknowledgement, never before. The kept copy holds the live copy's classes and tables, so it lies one level below the packages, where nothing that lists them meets it; a deploy carries it over, and the signature check judges it as the package it was. The event log has a `package_replaced` row. A system package is refused: every deploy pulls it fresh.

### Catalog Endpoint Fields

The `publish_theme.php` catalog endpoints (`?list=themes`, `?list=plugins`) include:
- `name` — display name (unchanged for backward compatibility)
- `directory_name` — filesystem directory name (used for matching and downloads)
- `display_name`, `version`, `description`, `author`, `is_system`, `included_in_publish`
- `security_fixes` — the versions of the package that fixed a security problem, version to one line, from its manifest; an empty object when it lists none. Every entry is sent, whatever its number. A source whose core has no reader for the key sends none, which a site reads as "not known", not as "none"

A site keeps the catalog for a day in `cache/marketplace_<type>.json` (`MarketplaceClient::published_names()`, `published_versions()`, `published_security_fixes()`), so a page asks nothing of the source. When the copy is a day old the source is asked again. An ask that fails, or an answer that names no package, leaves the copy standing and is not repeated for an hour: `cache/marketplace_<type>.failed` beside the copy holds the address that was asked, and its file time is when. A site with no upgrade source set records nothing there, and a record for another address does not count, so a source that is named or corrected is asked at once.

What a site keeps of `security_fixes` goes through the reader a manifest does (`ComponentBase::security_fixes_of()`). From an item listing more than 1,000 security fixes, or a catalog answer over 4 MiB, none are kept. An entry the site cannot read is never taken for "none": the entries it can read are kept, the package is remembered as holding one it cannot (`security_fixes_unread` in the copy), and a fork that lists every readable entry is told "not known".

---

## Related Documentation

- **[Plugin Developer Guide](/docs/plugin_developer_guide.md)** - Plugin development
- **[Server Manager](/plugins/server_manager/docs/overview.md)** - Server management, publishing, and backup targets
- **Specifications:**
  - `/specs/implemented/upgrade_system.md` - Feature parity analysis
  - `/specs/implemented/fix_publish_upgrade_system.md` - Publish upgrade fixes
  - `/specs/implemented/theme_plugin_distribution_refactor.md` - Separate archive distribution
  - `/specs/implemented/server_manager_publish_upgrade.md` - Moving publish/upgrade into server_manager plugin
  - `/specs/implemented/upgrade_graceful_theme_download.md` - Graceful handling of missing archives

---

*Last Updated: 2026-08-22*
