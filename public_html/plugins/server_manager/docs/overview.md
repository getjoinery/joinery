# Server Manager

The Server Manager plugin provides a web UI for managing remote Joinery production servers. Operations include status checks, backups, database copies, and applying updates -- all from the admin interface at `/admin/server_manager`.

The system has two components:
- **PHP plugin** (`plugins/server_manager/`) -- admin UI, job creation, command generation
- **Go agent** (`/home/user1/joinery-agent/`) -- runs a management node's own job queue, and on a managed node takes work from its plane over the [agent channel](#the-agent-channel)

## Quick Start

**Deploying a management node from a site.** A site with no management node can make one from its
own **Management Node** page (Admin → System → Management Node): *Deploy a management node* takes a
domain and the first administrator's email, and either a provider, region and API token (a new
server is created there) or nothing more (a server the owner already has: the page shows one
command to run on it, as root). The server installs Joinery with this plugin (install bundle
`management_node`) and reports back; the page then says to point the domain at the server, to sign
in with the first password it showed once (the node asks for a new one), and offers **Join this site
to it**, which opens the same page's Connect form filled in. It is a server rollout of the core
`management_node` payload (`ManagementNodeRolloutPayload`, docs/server_rollouts.md). A management
node upgrades itself afterwards; it is not updated from the site that made it.

### 1. Install the plugin

The plugin is already in the `plugins/` directory. From the admin panel:

1. Go to `/admin/admin_plugins`
2. Click **Actions** on "Server Manager" and choose **Install**
3. Click **Actions** again and choose **Activate**

The plugin creates its database tables automatically: `mgn_managed_nodes`, `mjb_management_jobs`, `ahb_agent_heartbeats`, `bkt_backup_targets`.

### 2. Install and start the Go agent

#### Release channel (how the agent normally arrives and stays current)

The agent ships inside the platform release. Publishing an upgrade bundles a signed agent artifact into `public_html/agent_dist/` — **core, not this plugin**, because every node must receive it and no plugin may arrive as a side effect of a core upgrade. The plugin builds and signs the artifact; the core archive delivers it:

- `manifest.json` — agent version, the agent commit the binaries were built from (`source_commit`), and per architecture the artifact filename, its sha256, and an Ed25519 signature over the raw binary
- `joinery-agent-linux-amd64.gz` / `joinery-agent-linux-arm64.gz` — the binaries
- `joinery-agent.service` — the systemd unit

On the publishing management node, `publish_upgrade.php` cross-compiles both architectures from the agent's source checkout on that machine (`/home/user1/joinery-agent`, or the folder the `AGENT_SOURCE_DIR` line of root's `/etc/joinery-agent/joinery-agent.env` names, the line the agent's own build reads too; `AgentDistPublisher::sourcePath()`) whenever the source version differs from the bundled one, and signs them with the key at `{site root}/config/agent_signing_key` (generated on first publish; the `.pub` sibling holds the base64 public key that gets baked into the built agent). The key is `600 root:root`, pinned by `fix_permissions.sh`: a publish is a job of the management node's own agent, which runs as root, so root is the key's only reader and an operator login on the box cannot copy it. A publish that runs as root gives every file it creates the owner and group of that file's parent directory before it exits, so nothing root-owned is left in the tree.

Bundling is the first thing a publish does, before the VERSION file, the archives or the release row, because its outcome decides whether the release happens at all:

- **The source's version is one this machine's own agent rolled back** — the publish is refused, before anything is compiled and also when the bundle already holds that version. The agent's watchdog names a version in `/usr/local/bin/joinery-agent.rejected` when a new binary of it did not keep running for three minutes and the earlier one was put back, and keeps every such build that is not older than the agent running in `joinery-agent.rejected.build` beside it; the publisher reads both (`AgentDistPublisher::rolledBackHere()`), because the first names the newest failure only. An agent that did not keep running on the machine that built it is not shipped to any other. The way on is a fix and a higher version in `main.go`.
- **No agent source on this box** — the existing artifact carries forward unchanged and the publish proceeds. Publishing never depends on a Go toolchain being present.
- **Source version matches the bundle, built from the source's HEAD** — `agent_dist` is left byte-identical. It sits outside every plugin tree, so a rebuild changes no plugin's tree hash and bumps no plugin's version.
- **Source version matches the bundle, built from an earlier commit** — the source is rebuilt with the bundle's recorded inputs (version, signing key, `baked_keys`) and compared. The same bytes record HEAD as `source_commit`; different bytes refuse the publish until the version in `main.go` is raised. The release statement names HEAD as the agent commit, and `utils/verify_release.php` rebuilds the binaries from it, so they must be HEAD's.
- **Source is newer and the rebuild succeeds** — the fresh artifact is bundled, replacing the agent's own files only (`AgentDistPublisher::ownFile()`: the binaries, the unit, `manifest.json`); the support bundle and the release statement beside them go on into the new `agent_dist`, and because this happens before plugin archives are built it is captured in the `server_manager` archive and its tree hash.
- **Source is newer and the rebuild fails** — the publish is refused. The build error is printed, and the VERSION file, archives and release row are all left untouched. Shipping here would mean releasing an agent the publisher already knows is out of date, and the resulting fleet has no way to tell.

The last line of a publish names the agent version the release carries. `plugins/server_manager/tests/agent_bundle_drift_test.php` asserts the same invariant on its own, so a bundle that falls behind its source is caught by the safe test tier rather than by the next release.

The converger has a second job: it is the **root actor** that carries out root
requests. The code tree belongs to root and the web server cannot write it, so
an upgrade, a plugin or theme install, a docs save — anything that writes code —
is queued by the page as a named request and run by the converger as root, with
its transcript polled back onto the page that asked. See
`docs/deploy_and_upgrade.md`. On a managed node the agent does the same work
through its own jobs; the converger is what a self-hosted box has instead.

**First install** is handled by the core installer `maintenance_scripts/install_tools/install_agent.sh`, which runs at every root moment — site install, code upgrade, container start, the node-detail **Run Plugin Installers** action, and the host converger's timer on a box whose upgrades run from the browser (`docs/deploy_and_upgrade.md`). It installs the bundled binary, writes the env file with the right `JOINERY_CONFIG`, and sets up systemd or cron supervision automatically.

The installer is core rather than a plugin's, and runs on every Joinery instance: the agent does a machine's own root-level checks and repairs, and only a management node has `server_manager` turned on. The artifact stays in this plugin's tree because this plugin builds and signs it, and it reaches every node regardless — the plugin is `included_in_publish` and `receives_upgrades`, both independent of whether it is active there.

**The agent runs on every deployment.** The installer converges the bundled binary and starts it under supervision at each root moment; there is no setting that stops it. Running it connects the machine to nothing: an agent that has not joined a management node takes its updates from the site's own tree, runs its recipes, and mails the site's superadmins when a case opens.

Joining a management node is the owner's decision, made in one of three ways:

- the machine's own **Admin → System → Management Node** page
- `php utils/agent_control.php --join=URL` (also `--leave`, `--status`) on the machine
- `install.sh --management-node=URL` at install time, which has the site's agent ask to join the named plane in the same step. A site this management node provisions passes it automatically, along with `--enable-agent`, which the release being installed may read and which a current `install.sh` accepts and ignores

None of those enroll anything. A join is a request; approving it here after comparing key fingerprints is what binds a node, unchanged.

The Management Node page prints `sudo bash {site root}/maintenance_scripts/install_tools/install_agent.sh {sitename}` when no binary has reached the machine yet, for an owner who does not want to wait for the host converger's next run.

**Every later version change is handled by the agent itself.** Between jobs, the agent compares its own version with the bundled manifest. When they differ, it decompresses the artifact, checks the sha256, verifies the Ed25519 signature against the public key embedded in its binary, keeps the current binary as `.bak`, renames the new one into place, and exits cleanly for its supervisor to restart. The signature check is the security boundary: the site tree is writable by the web user while the agent runs as root, so the agent never installs anything the publisher did not sign. An artifact that fails verification is refused, logged under a `=== Self-update ===` header, and not retried until the manifest changes. The update check and the poll loop share one job lock, taken before a job is claimed: a process holding the lock is either running a job or about to exit for a swap, and in both cases the poll skips its tick, so the plane never hands a job to a process that will not live to report it.

**A restart from outside holds the same lock.** `install_agent.sh` (an upgrade by hand, the host converger, a container start) can replace and restart the agent too. The job lock is therefore also a kernel lock on `/etc/joinery-agent/job.lock` (`joblock.go`), which the installer holds from its check for a running job until the restart is made. So an agent that is about to be restarted asks for no job, and an agent that has asked for one is not restarted until the outcome is posted: the installer waits ten seconds for it, then leaves the binary to the agent's self-update and says `restart deferred to agent`. The job marker (`/etc/joinery-agent/job-running`) is read first, because an installer run by the agent's own job would otherwise wait for its caller. Stopping a site's container ends the agent in it, so what stops one and keeps the site (a replacement, a move or rebuild, a memory change, a restart, the host's own move onto its data root) first takes the lock inside it (`site_agent_hold`, `install_tools/_site_run_spec.sh`): a replacement or a move finds an agent at work busy and changes nothing, and the others wait a short while, then go ahead and say that a job was cut off (`agent_job_cut_off` in what `restart_container` and `site_limits` answer). The lock goes with its holder, however that ends; the file stays, and is root's alone, because whoever can read a file can lock it. `unjoined_refresh.sh` takes it for the restart it makes.

**The public log.** An agent that holds a release statement key and a log checkpoint key installs only a binary whose release is in Sigstore's public log. Before fetching the binary it reads the release's `RELEASE_STATEMENT` — `agent_dist/RELEASE_STATEMENT` on a machine with a site tree, the artifact kind `agent_statement` over the channel otherwise — and checks it offline: the statement's signature against a statement key it holds, the log entry bound to that statement, the checkpoint against the log's key, the inclusion proof, and that the statement records this binary's sha256 under `agent/<platform>`. The checks are `releaselog.go`, the same four `includes/TransparencyProof.php` makes. A binary that fails any of them is refused with the update state `unlogged` and not retried until the release changes. The keys are written to the key files before the swap, each file replaced whole by a rename; if they cannot be written, the binary is not installed and the next check tries again. The keys held are the ones compiled into the binary (`-X main.releaseStatementKeysB64`, `-X main.releaseLogKeysB64`, set by `AgentDistPublisher` from `release_keys/` and recorded in the manifest as `baked_keys`) plus `/etc/joinery-agent/release_statement_keys` and `/etc/joinery-agent/transparency_log_keys`, which are read only when root-owned and not writable by group or others. The statement's `key_chain` is walked in memory from those keys; before a swap the install step appends every key held and every key the chain proved to the two files, and nothing removes them — so once a machine has held the keys, every later binary must be logged, including one built without keys. An agent holding no keys updates on the signature alone. On a site node the agent's requirement and the site's own (`config/release_log_required`) are separate stores and start at different moments: the site's when its converger first writes keys from a bundle, the agent's when it first runs a binary built with keys. The agent never reads the site's `config/` key files, because the tree's owner can write there on some machines, and a key added is trust added. Every field of a statement is read by its exact name, as PHP reads it, so the agent and the PHP readers never see different values in one statement.

Before the swap, the agent runs the verified new binary with `--version` and refuses one that does not answer with the version the manifest names (a binary built for another machine, or one that dies before `main`), as it refuses a bad signature. After the swap the new version is **on trial**: `.pending` beside the binary names it with the count of its starts. It is trusted, and the `.bak` deleted, once a process running it has kept running for three minutes (`trialUptime`). A start that finds the previous start of the same version still on trial (it died first: a crash, an out-of-memory kill) puts the `.bak` back, records the version in `.rejected` and which build of it in `.rejected.build` (the version and the binary's sha256) and exits, the supervisor starts the previous agent, and that build is never reinstalled; a release whose binary of the same version is another build (the release's, where the one that died was the site's own) is tried once. `.rejected.build` keeps every build that failed and is not older than the agent running, the newest first, so a later failure leaves an earlier one on record; a record goes once the agent running, or the release on offer, is newer than its build. A deliberate stop during the trial (the operator's switch, a signal, a restart a job asked for, a move, a leave) starts the trial afresh rather than counting against it. No newer version is installed over one still on trial, so the `.bak` is always a binary the machine has seen run. Before every start, the systemd unit's `ExecStartPre` and the cron keepalive run the same start guard: while a swap is on trial with a `.bak` kept, a binary that cannot answer `--version` is replaced by the `.bak` and marked rejected. That covers a binary that never reaches the agent's own watchdog in `main`. The unit itself is converged from the release's `agent_dist` on a site, and on a machine with no site from the copy built into the binary (the same `install/joinery-agent.service`), which the agent puts back within a minute of it going missing or being edited.

The dashboard's Agent Status bar surfaces all of this from the heartbeat row (`ahb_bundled_version`, `ahb_update_state`): a pending update, a refused (verification-failed) artifact, a binary refused because its release is not in the public log (`unlogged`), a rolled-back version, or an agent built without an update key.

A paired agent also reports where its self-update stands on every poll (1.65.0 and later): its verdict on the version on offer (`update_state`, a closed set: `none` when nothing is on offer, `current`, `update_pending`, `fetch_failed`, `verify_failed`, `unlogged`, `version_rejected`, `unsigned_build`, `no_binary`) and that version (`update_offered`), stored as `mgn_agent_update_state` and `mgn_agent_update_offered`, with `mgn_agent_update_since`, since when it has reported `fetch_failed` or `update_pending` and nothing else (empty otherwise). It sends them only once a check has concluded since it started, and an absent report leaves the last one standing. A refusal raises the `plane:agent_update_refused` incident at once; a day of `fetch_failed` or `update_pending`, counted to its last check-in, raises it as a warning. Only a finding about the release is a refusal: a transfer that broke off, a full disk and a machine too busy to start the new binary in ten seconds are `fetch_failed`, tried again by itself at the next check and, while it keeps failing, every 15 minutes. A new binary that ends by itself is a refusal only where the installed one still answers `--version`: a machine with no thread or memory to give fails both. The support bundle follows the same rule, where such a try leaves the last verdict standing. A siteless machine holds its support bundle to the same bar: with the log keys, it installs a bundle only when the release statement in the public log records its bytes (artifact `support_bundle`), keeps the keys the statement proves first, and reports its verdict on every poll as `bundle_state` (`current`, `unlogged`, `verify_failed`), stored as `mgn_agent_bundle_state`; a refusal raises `plane:agent_bundle_refused`. Publish writes the binaries and the bundle before the statement that records them, so an `unlogged` verdict, on either, is reported only once it has stood 15 minutes; an unlogged bundle is tried again whenever the statement beside it changes.

#### The agent of the site that writes new releases

That site's agent is the only way in to its machine, and a publish runs as one of its jobs. So its agent has a road of its own that needs no release: it builds itself from the agent's source and restarts into the result (the `build_own_agent` word, agent 1.156.11+).

- **Update agent**, on the Upgrades page, queues that job alone. No release is made. It is the road a fix in the agent takes when a publish cannot run until the agent is newer.
- **Publish** queues it ahead of the publish job (`ApplyAndPublish::createPublishJob()`). A node's jobs are handed out oldest first and one at a time, so the publish runs under the agent the first job left running. The publish job's page names the agent job it follows; the publish does not depend on how that job ended, since a source that does not compile, and a version that was rolled back, are both refused by the publish's own agent step above. **Re-run** on a publish job's page is a press of the same button: it is refused beside a publish under way and makes the agent job first (`ManagementJob::rerun()`).

Both are offered only where the site writes new release numbers (`DeploymentHelper::mayMintReleaseVersion()`) and its agent reports the word (`JobCommandBuilder::can_build_own_agent()`). A site that passes on the release it received takes its agent from that release, like any node.

The plane sends the word's name and nothing else. Everything the agent uses it reads on its own machine:

1. It refuses unless something will start it again, as `restart_agent` does.
2. It takes the account that owns the site's checkout, that account's agent source (`joinery-agent` in its home, or `AGENT_SOURCE_DIR` in root's `/etc/joinery-agent/joinery-agent.env`), and the address that source was cloned from. The address is never printed.
3. As that account, never as root, it clones the `main` branch of that address into the build cache (`~/.cache/joinery/joinery-agent-build/own/src`). The account's working checkout is not read or changed, so what is built is what was pushed.
4. It reads the version in the copy's `main.go`. The version already running ends the job with nothing to do. An older version, a version the watchdog rolled back here, and any version while another new binary is still inside its three minutes are refused before anything is compiled.
5. As that account it fetches the official Go that `go.mod` pins and compiles with the publisher's recipe (`GoBinaryPublisher::officialGo()` and `goBuild()`), with the version and the running agent's own three key lists baked in. The recipe is written in both places; `tests/unit/agent_own_build_recipe_test.php` holds the two together, so the same commit compiles to the bytes the release's build has.
6. Root takes the result only as a plain file of that account's, checks that it answers `--version` with the version built, installs it as any update is installed (`.bak`, `.pending`, the swap) and restarts once the job's result is posted. The account removes its copy.

The new agent is on trial for three minutes like any update. One that does not keep running is put back by the watchdog, and the next publish refuses its version (first case above).

**A build of its own gives way to the release's.** Beside the binary the agent keeps `joinery-agent.selfbuilt`, the version and sha256 of a build it made itself. When a release offers that same version, the same bytes only remove the note; other bytes are installed through the ordinary checks (signature, the public log, `--version`, the trial), so the site ends on the binary every other node has. A build made over an earlier build of its own that no release had replaced is noted before it, with the earlier one kept after: if the new build is rolled back, the one that comes back is still known as the site's own.

#### Manual install (bootstrap fallback)

For a management node that has no bundled artifact yet, build and install by hand:

```bash
cd /home/user1/joinery-agent
PUBKEY=$(cat /var/www/html/joinerytest/config/agent_signing_key.pub) make release
sudo bash joinery-agent-installer.sh --verbose [--config /path/to/Globalvars_site.php]
```

`make release` compiles the binary (passing `PUBKEY` bakes in the update-verification key so the manual build can still self-update later; `STATEMENT_KEYS` and `LOG_KEYS` bake in the release-log keys, in the forms the publisher passes) and packages it into `joinery-agent-installer.sh`, a self-extracting script that handles both fresh installs and upgrades with automatic rollback if the new version fails to start.

The installer detects the host's supervision capability:

- **systemd hosts**: installs `/etc/systemd/system/joinery-agent.service`; start with `systemctl start joinery-agent`.
- **No systemd** (Docker containers, minimal hosts): installs `/usr/local/bin/joinery-agent-supervise` plus `/etc/cron.d/joinery-agent` (`@reboot` + a once-a-minute keepalive) and starts the agent immediately. Logs go to `/var/log/joinery-agent.log`.

**A hung agent is restarted, not only a dead one** (agent 1.89.0, `liveness.go`). Every half minute, while it is alive, the agent sends systemd `WATCHDOG=1` and writes the time to `/run/joinery-agent/alive`. It states the watchdog's timeout itself (`WATCHDOG_USEC`, three minutes); the unit only allows the messages (`NotifyAccess=main`) and carries no `WatchdogSec`, so a unit converged ahead of its binary never kills an older agent that sends nothing. The agent stops saying it is alive when its poll has not reached the management node for 20 minutes, or its self-update check has not come round for 20 minutes, while no word is running within its deadline (a word inside its deadline holds the job lock legitimately, up to a restore's four hours); or when any word is still running ten minutes past its own deadline. It logs why, once, with every goroutine's stack. systemd then aborts it and `Restart=always` starts it again; in a container the keepalive aborts an agent that has run for more than three minutes with a file older than three minutes, and starts it. A missing file (an agent older than the watch) is never read as a hang. `agent_report` (1.90.0) gives the file's age as `alive_age_seconds`, and the `agent_supervision` recipe fails when the agent answering it has a heartbeat older than three minutes or none at all: the agent is running, so its heartbeat is not being written and a hang would go unnoticed.

Both modes create:
- `/usr/local/bin/joinery-agent` — the binary
- `/etc/joinery-agent/joinery-agent.env` — configuration (from example, first install only)

`--config PATH` stamps `JOINERY_CONFIG` into the env file, pointing the agent at the right site without editing anything.

**Every management node needs a live agent.** Jobs sit `pending` until an agent claims them: the node's own paired agent, for every job. A server this management node makes installs itself from its first boot (see [Customer-Cloud Fulfillment](#customer-cloud-fulfillment)), and no job is run without an agent. The **Server Manager → Provisioning** page shows an agent heartbeat badge as requirement #1.

#### Configure (usually not needed)

The agent reads database credentials directly from `Globalvars_site.php` — no manual configuration required on a standard Joinery install.

The default config path is `/var/www/html/joinerytest/config/Globalvars_site.php`. If your install is at a different path, set it in the env file:

```bash
sudo nano /etc/joinery-agent/joinery-agent.env
# Set: JOINERY_CONFIG=/var/www/html/mysite/config/Globalvars_site.php
```

Other optional settings in the env file:

| Setting | Default | Purpose |
|---------|---------|---------|
| `JOINERY_CONFIG` | `/var/www/html/joinerytest/config/Globalvars_site.php` | Path to Globalvars_site.php |
| `HEARTBEAT_INTERVAL` | `30s` | How often to update the dashboard status |
| `AGENT_NAME` | `joinery-agent` | Name shown in the admin dashboard |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | _(from Globalvars)_ | Override DB credentials if needed |

#### Start

```bash
sudo systemctl start joinery-agent
sudo systemctl status joinery-agent
```

The dashboard at `/admin/server_manager` should now show **Agent Status: Online**.

If anything is wrong, the agent logs to the systemd journal (systemd hosts) or `/var/log/joinery-agent.log` (cron-supervised hosts):

```bash
journalctl -u joinery-agent -f      # systemd
tail -f /var/log/joinery-agent.log  # cron supervision
```

Common startup errors are self-explanatory — missing `DB_NAME`, wrong password, or plugin tables not installed. Each error message tells you exactly what to fix.

#### Upgrade

Agents upgrade themselves from the bundled artifact after each platform release lands (see **Release channel** above). The manual-install path also accepts upgrades: re-running the generated installer stops the service, swaps the binary, restarts, and rolls back automatically if the new version fails to start.

### 3. Add managed nodes

A node is added in one of three ways:

#### From the node

A site this management node did not install is enrolled from the node's own **Admin → System → Management Node** page: the admin there enters this management node's URL, the node's agent generates a keypair and asks to join, and the request appears in the dashboard's **Agents asking to join** panel here for approval after a fingerprint comparison; approving it creates the node's record (see [Join approval](#join-approval)). The plane never needs a shell on someone else's machine — there is no discovery scan (see `specs/ssh_single_bootstrap.md`).

#### A machine this management node provisioned

A cloud instance created from Remote Install runs two agents on a docker box: the site's, inside the container, and the host's own, beside it. Both ask to join on their own, named `<slug>` and `<slug>-host`. The instance is known by both the addresses the provider reported for it (IPv4 and IPv6), so a join from either family is recognised as that machine. The site's join is approved on the provision's node, from its API Keys tab, where the provider is asked first to confirm the instance is running at the join's address. The host's join is approved from the dashboard banner: the same provider check runs, then the host node is made at the instance's IPv4 and named on the placement record, which is what routes host-scope work (certificates, site removal) to it.

Rejecting a join is reversible for a day. The dashboard lists joins rejected in the last day with a **Reopen** button; the machine keeps its key and asks again every five minutes, so a reopened request is answered by the same fingerprint the operator already compared and can then be approved like any other. `joinery-agent leave` on the machine is what discards the key.

#### Manual

`/admin/server_manager/node_add` (**Connect Site** on the dashboard) makes the record alone, for a site whose join request is approved on that node's own **API Keys** tab, or for a machine this management node only watches (a mail relay, a DNS server). Saving it does not contact the machine.

| Field | Example (Empowered Health) | Example (ScrollDaddy) |
|-------|---------------------------|----------------------|
| Display Name | Empowered Health Production | ScrollDaddy Production |
| Slug | empoweredhealthtn | scrolldaddy |
| SSH Host (the machine's address) | 23.239.11.53 | 23.239.11.53 |
| Hosted at | One of our cloud accounts (main) | One of our cloud accounts (main) |
| Docker Container Name | empoweredhealthtn | scrolldaddy |
| Container User | _(blank)_ | _(blank)_ |
| Web Root Path | /var/www/html/empoweredhealthtn/public_html | /var/www/html/scrolldaddy/public_html |
| Site URL | https://empoweredhealthtn.com | https://scrolldaddy.app |

**SSH User**, **SSH Key Path** and **SSH Port** are a note for the person who opens a shell on a relay or a DNS server by hand. No operation of the management node opens an SSH session, so a managed site needs none of them.

Save with **Connect Site**, then connect the node's agent from the node, as above. Jobs run on the node once its agent has paired.

## Admin Pages

All pages are at `/admin/server_manager/...`. Each page's `@joinery-admin` header sets who may open it ([Permissions](../../../docs/permissions.md)): the dashboard, node detail and the job pages at 7, which run the look jobs (check status, logs, file head, page probe and the other reports) and read their redacted output; the other pages at 8; the backup target pages (keys), and the pages that add hosts, nodes or machines, provision a server, or manage domains, transfers or service tenants, at 10. What a POST on a page does needs its own level (`SmActionLevels`): 8 to change a node (restart, update, publish, run a backup, cancel a job, triage an incident), 10 for anything destructive or key-changing (restore, delete, purge, move or copy a site, reboot, root access, a join's or an escrow's trust, a credential, the data root's encryption, deleting a release). Below 8, node detail shows only its reading tabs. The API actions declare the same levels.

The UI is organized around a **dashboard + node detail** pattern. The dashboard shows the fleet overview; clicking a node opens a tabbed detail page with all operations for that node.

| URL | Purpose |
|-----|---------|
| `/admin/server_manager` | **Dashboard** -- agent status, node cards with health dots, publish upgrade, recent jobs |
| `/admin/server_manager/incidents` | **Incidents** -- every condition on every node that needs, or needed, a person; triage several at once (see *Incidents* below) |
| `/admin/server_manager/incident?id=N` | **Incident** -- one incident: its state, its timeline, its evidence, triage and notes |
| `/admin/server_manager/fleet_security` | **Fleet Security** -- whether anything needs a person, then every machine and site container and whether it is patched; **Install security updates everywhere** (see *Fleet security* below) |
| `/admin/server_manager/machines` | **Machines** -- every machine we pay for: managed, servers in our cloud accounts no node runs on, and machines written down by hand (see *Machines* below) |
| `/admin/server_manager/node_detail?mgn_managed_node_id=N` | **Node Detail** -- tabbed page for a single node (see tabs below) |
| `/admin/server_manager/node_add` | **Connect Site** -- the record a node's own join request is approved against |
| `/admin/server_manager/targets` | **Backup Targets** -- CRUD for cloud storage targets (any provider in `StorageProvider`), and Where new backups go |
| `/admin/server_manager/jobs` | **Jobs** -- global job history with filters by node, status, and type |
| `/admin/server_manager/handover` | **Handover** -- hand machines to another management node, or receive them from one: make or withdraw a handover code, check every node against a code, hand the ticked ones over, and follow each machine leaving or arriving (see *Handing machines between management nodes*) |
| `/admin/server_manager/job_detail?job_id=N` | **Job Detail** -- single job output with live polling; **Cancel** a pending job, **Mark as failed** a running agent job its node will not report, **Re-run** a finished one |
| `/admin/server_manager/domains` | **Domains** -- managed domain registrations: hand-overs waiting for a registrar push, failures, and the full ledger |
| `/admin/server_manager/transfers` | **Server Transfers** -- hosted sites moving to their customers' own Linode accounts: state, code expiry, what Linode last said, the last email and check, and any to-do (see [Hosted tier](hosted_tier.md#moving-a-site-to-its-customers-own-linode-account)) |
| `/admin/server_manager/publish_upgrade` | **Upgrades** -- a release from publish to every node: the version running and the newest published, the publish form (version, notes with Auto-notes, a box for each node the release is then rolled out to, and a button that rolls the published release out to the ticked nodes with no publish; on the site that writes new releases, **Update agent**, which has this site's own agent build itself with no release); rollouts, the one under way with **Stop** first and the newest finished one open; the upgrade history with Keep, Delete and archive retention. `/admin/server_manager/rollouts` sends here (see *Staged rollout* below) |

### A management node for one's own servers, and one that sells hosting

Most management nodes run only their owner's servers. The pages for selling hosting to other people appear only on one that sells it (`SmHosting::enabled()`): the **This management node sells hosting** setting (`server_manager_offer_hosting`, off by default) is on, or something sold is on record here (a buyer's hosting order or draft, a registered domain, a service tenant, a transfer or a hosted trial). A provision an admin made (a site copy, an adoption, an install) is not selling. Migration `sm_031` turns the setting on where something sold is on record.

| Where it does not sell hosting | What it shows |
|---|---|
| Provisioning, Domains, Service Tenants, Server Transfers menus, and the Server Account settings item | Hidden (they follow the setting) |
| Domains, Service Tenants, Server Transfers pages | *Not used here*, and nothing they could act on |
| Provisioning page | **Cloud Accounts** alone: the cloud accounts its own servers are created, copied and adopted in, and the test-account cleanup where a test account is held. The **Cloud Accounts** menu item opens it everywhere |
| `/start`, the buyer's `/profile/server_manager/*` pages, `/services/authorize` | Not found |
| Dashboard | The Main and Test tabs only when something is on the Test side |

Everything else (the dashboard, nodes, backups, incidents, fleet security, machines, jobs, site copies) is the same either way. Publishing follows its own switch (see *Dashboard Features*), and the Specifications menu item follows that one too.

### Node Detail Tabs

The node detail page (`/admin/server_manager/node_detail?mgn_managed_node_id=N&tab=...`) has seven tabs:

| Tab | Purpose |
|-----|---------|
| **Overview** | Top to bottom, most wanted first. **The node at a glance:** the health dot, the name, the node number (**Node #N**) and any install state, the Actions menu, then the facts a person looks for: the address (with the instance's IPv6 when a provision recorded it), the site, the release (current, a newer one available, or ahead of this management node), and how long the machine has run with whether the site answers from outside. Under them **Refresh** (`refresh_status`): one ask that queues a `check_status` (the site: figures, database, scheduled tasks, version, plugins) and, on a node whose agent ships it, a `host_report` (the machine: services, units, reboot, kernel, updates, SSH, fail2ban), leaving either alone while one is already queued or running, and returns to the page; both also run on their own every hour. The **Diagnostics** tab holds the questions asked when something is wrong, each a job whose answer is on the job page: **Reports** (Install Report on a node whose agent ships it, and **Compare edge and direct** on a node with a site and an address of its own; see *Edge versus direct*), **The machine** (each question with what it answers, on a node whose agent ships its word: **What is using the disk?** (`disk_usage`), **Listening ports** (`listening_sockets`), **Network** (`net_health`, not on a container site's own node: its host is asked), **Web workers** (`web_workers`), **Site state records** (`site_state_report`), **All containers** on a Docker host (`container_inventory`), **Mailbox** (`mailbox_status`: the spam-learning counts and the site's mail domains, each with its mailbox and arrival counts and a **Check this domain** button on the job page that asks the word for that domain, whose answer offers **Send a test message** (`mail_test_send`) for an ordinary domain) and **Mail relay** (`relay_status`) where the site's Mailbox plugin is on), **Logs** on a node whose agent ships `site_log` / `site_log_count` / `log_table_tail` (the last lines of a site log file, how many problem lines the error and scheduled-task logs hold since a time, or the newest rows of a log table, read on the node; where the site's Mailbox plugin is on and the agent ships `mail_log_summary`, **Mail received (24 h)** and **Mail received (7 days)**: what the site's own mail server did with its mail, as counts; when the node last reported its owner's log-access switch off, the Logs box shows that reason instead) and **Diagnose and repair** (its Reset a host file, Lift a ban and Run installer forms only for a person who may change the node, level 8). The Actions menu also offers **Run Plugin Installers** (every active plugin's `host_installer`, as root, idempotent: how a bare-metal node picks up system-service configuration after a plugin is activated) and **Run Host Housekeeping** on a node whose agent ships `host_converge`. **Then what needs a person:** an install state's banner, a monitoring problem, and how many of this node's incidents need a person (red when a critical one is still happening). **Then Health, Agent and Security** (below), Incidents (this node's incidents, linked to their pages; see *Incidents*), SSL Setup when a certificate is still to be issued, the connection details, on a sold hosted site's node **Move to customer's Linode** (the transfer check, run as the tab opens, with Re-check and Start; see [Hosted tier](hosted_tier.md#moving-a-site-to-its-customers-own-linode-account)), DNS, reverse DNS (see *Reverse DNS*; for a site moved to its customer's own Linode account, a pointer to their own Cloud Manager; for a node with no record of its cloud server, **Adopt cloud server**, see *Adopting a cloud server*), recent jobs, and the connection settings form (collapsed by default) |
| **Health**, **Status** and **Details and configuration** (on Overview) | Under the header the Overview tab has three parts. **Health** is the gauges. **Status** is one line per subject that can need a person, in a fixed order (Incidents, Backups, Services, Certificates, Machine, Service for a probed machine, Stored secrets, Plugin checks, PHP where old code serves or on a container site, Agent, Setup, Security, Recent jobs): a coloured dot (green fine, amber worth a look, red a problem, grey neutral), the subject, and its finding in a sentence, such as *All 5 running* or *3 certificates, the soonest for 54 more days*. The **Backups** line, on a node the scheduler backs up (`FleetBackupPolicy::is_eligible`: a live, enabled, working site), says whether backups are configured, running and succeeding: switched off for this node (amber), no backup storage chosen or the storage switched off (red), or the verdict the backup incidents read (`IncidentBackupVerdict`): backed up, with when (green), no backup yet in a new node's first two days (grey), taken but not proven whole (amber), or failed, stopped, never backed up, not landing or no recovery key (red), each with the schedule and the storage it goes to. Each line opens to the full account below; a red one opens by itself, and the Incidents line, when any incident needs a person, lists only those. **Details and configuration** is the same kind of list, closed: Operating system (with any release upgrade Ubuntu offers, and the running kernel from `host_report`'s `os.kernel`; a node inside a container, `os.container`, reports its image's Ubuntu and its host's kernel, and the row says the kernel is its host's), PHP workers, Plugins, PHP, Databases, Connection (where it is hosted, SSH, web root, backup target, the encryption layers, notes), DNS once its records are in place, and Reverse DNS or Cloud server. **Health:** a bar each for disk, memory, swap and load, coloured by one rule (green under 75%, amber 75 to 90%, red over 90%, and a disk under 10% free is red too), with marks on the bar at 75% and 90%. On a bare-metal server with a data root (the report's `disk_pool.root_keeps_bytes` is above 0) the Disk bar is coloured by free space instead (red under 1 GB, amber under 2 GB): the data root's file fills that disk to its last 3 GB by design, and the bar says so. The Data root bar is also red under 5 GB free, or under a quarter of a data root smaller than 20 GB. Disk, memory and swap come from the `host_report` (`mgn_last_host_report`) where the node sent one, else from the status check; the disk's free space is the node's own `avail` figure, not total minus used, and its inode use sits under it. A data root stopped by hand reads **stopped by hand**, with when and what stopped with it and how to start it, where one down for any other reason reads not mounted. Under the data root's bar, the version of its script (`host_report`'s `data_root_script`) and the copy a run starts, where they differ, any service kept on the data root that is installed with no drop-in ordering it after the data root (it could start before the data root is mounted), a line where the folder underneath the data root is not locked (`data_root_script`'s `mountpoint`: closed but not locked, holding files written while the data root was down, not lockable, or not reachable), and each such service in a list. Load is read against the machine's processor count (`host_report`'s `cpus`); from a node whose report has none it is a number without a bar. The box ends with when its figures were read. **PHP workers** (a Details row) (`host_report`'s `php_workers`): how many requests PHP works on at once, sized from what memory and how many CPUs (the plan's line in `zz-joinery-memory.conf`; see [Deploy and Upgrade](../../../docs/deploy_and_upgrade.md#postgresql-and-php-memory)), or in amber PHP's packaged figure, not sized to the machine; the host reserve beside what the rest of the machine actually holds (amber when it holds more); and **PostgreSQL restart pending** when its memory drop-in changed after PostgreSQL last started and is the value in force (read with `postgres -C` and `postmaster.pid`, no database login: host housekeeping writes the drop-in and never restarts PostgreSQL). **Services:** each expected service (web server, PHP, database, scheduled tasks, fail2ban) running or not running, as systemd says, or not on this machine. Whether a service also answers is the node's own check: its `service_health` recipe restarts one that does not and opens a case if that fails. A **Restart** button on a node whose agent ships `restart_unit` (the agent itself and sshd are never offered); where the mail apps gateway is installed, a **Mail apps gateway** row: off while no site has mail apps on, else running, not running or not answering, with its version, sites, connections, any site not answering and any certificate under 14 days, and **Restart** and **Why?** (its journal); on a Docker host each site container running, not running, or held stopped (with who held it, when and why, or a switch-over's old container, kept stopped until it is removed), with a Restart on a node whose agent ships `restart_container` for any container not held, and on a node whose agent ships `hold_container` **Hold stopped** for a running one (the system modal asks why; the reason is kept on the job, never sent to the host) and **Start** for a held one, and under its name the site's own figures: memory in use against its limit and its peak since it started, CPU (a share of one core) and bytes sent since the report before, the disk its volumes hold, its processes against their ceiling, an amber count of the times the kernel killed a process in it for memory, and an amber count of the outbound packets its limits dropped since the report before (or, for a running site its limits do not cover because it is still on Docker's default network, a line saying so). A container site's agent cannot see the host, so its Services tile names the host's node instead, and its Health box carries **On its server**: the same figures from the host's report, with a bar when the site has a memory limit. Inside a container the Memory bar is the site's own memory out of its limit (or out of the whole server where it has none), not the server's. **Certificates:** each name the site serves with its days left (green over 30, amber 14 to 30, red under 14, where the node renews), or **self-signed** in amber for a certificate that signs itself (the install placeholder: a visitor reaching the machine directly gets a browser warning, one through a proxy serving its own certificate does not). **Machine:** reboot pending, the last reboot this management node asked for (asked; waiting for the machine to come back; back, by when; not done, with the node's reason; or, after thirty minutes with no host report carrying a new boot id, not seen back), **Reboot** behind the system modal (`reboot_machine`; in place of the button, the reason this management node will not ask: a container site, a data root mid-run, or an encrypted data root with no escrow holder), failed units (with **Why?** on a node whose agent ships `unit_journal` and **Clear** on one that ships `reset_failed_unit`, both offered only for a unit on the compiled list), the kernel's events for the last 24 hours, each with when it first and last appeared (`kernel_event_times_24h`) and weighed by what it means: out of memory, disk full and I/O errors in red, connections dropped for a full connection table (`conntrack_full`) and kernel warnings in amber, and SYN queue overflows (`syn_flood`) in grey as bursts of new connections answered with SYN cookies, since every machine pins `tcp_syncookies` on and nothing is dropped, when the machine booted and how the run before it ended (`last_boot`: the power button, a restart or power-off asked for, or no shutdown recorded, in amber; a failed job's page says so when its machine, or the server its site runs on, booted while the job was running), the machine's outbound limits (on, off, not installed, or not in force with the reason, and on a bare-metal machine an amber count of the web server's user's drops since the report before; the figures each site gets (while off, the ones turning them on puts back) and whether they were set from this management node or on the machine, and each site whose own figures differ, marked where this management node set them; on a node whose agent ships `outbound_limits`, **Turn limits off** or **Turn limits on**, behind the system modal, and **Set the figures** for the machine or one container site), when security updates last ran (with **Install security updates now** behind the system modal on a node whose agent ships `install_security_updates`: the nightly run's updates, now), the security fixes waiting (`host_report`'s `security_pending`, from the machine's hourly check: how many, the critical ones by name with their new versions, when it checked, in red when any is critical; "not checked yet" where the check is not installed), the services on replaced code that only a reboot moves, with since when and why the machine is still waiting (`RebootWhenQuietRunner::services_owing_reboot()`), and the rest of `services_needing_restart` as picking up updated code at its next restart, on a container host the site containers' OS (the nightly replacement's last check and run, the sites it replaced or passed over, any hold, a run under way, and in red a host running site containers that has never checked; with **Refresh now** behind the system modal on a node whose agent ships `refresh_site_containers`: the nightly run, now), and the release upgrade with the date of Ubuntu's own check (Ubuntu re-checks only when someone logs in). Plugin Checks, **Plugins** (a Details row: each plugin switched on with its version, the count installed and off, from `check_status`'s `plugins`) and stored-secret health follow. **Agent:** whether it checks in (connected, late, not checking in, or being deleted) with its last check-in and key fingerprint; its version against the newest this management node ships; whether its scripts verify against their signed release; whether its owner lets this management node read its logs; **Release keys**: one sentence, whether the site and the agent trust the keys this management node signs releases with (match, or differ: the node may refuse its releases), from the status check's `release_trust` against the keys this management node expects, with the short fingerprints folded under **Key fingerprints** (the release key, the statement key, and the keys allowed to approve a change of keys, for the site, the agent and what is expected) (on the box that publishes, the keys its repository lists and their authority, which the next release installs; elsewhere, the set this management node holds), and the dashboard marks a node whose set differs with **release keys differ**, and one whose agent reports its keys (1.81.0 or later) and whose status data holds none, or none for the site it hosts, with **release keys not reported** (`ReleaseTrustView::attention()`); and **What it watches**, one line per recipe in plain words with whether it repairs or only reports and what its check last said, from `mgn_agent_recipes` as the agent reported them at its last poll (see *Recipes* under the agent channel). Pairing and keys stay on the API Keys tab. **Security:** failed SSH sign-ins in the last 24 hours (bots trying passwords; thousands a day is ordinary), whether passwords and root sign-in are accepted (or, where sshd refuses every account with `DenyUsers *`, as the installer leaves a machine, the one line *SSH login is off for every account*), sshd's other effective settings when the node reports them, and fail2ban's banned addresses per jail. Every value from the node is escaped, and an unreadable fact shows as unknown |
| **Backups** | Target indicator, run database/project backup, backup file browser with scan, per-file upload-to-cloud and delete, restore full project from a `.tar.gz` archive, restore from an incremental chain; the Backups box states the last backup, the last full backup, the oldest held and **Last verified restorable**; each run of a chain has Prepare, **Verify** and Restore, and each standalone backup **Verify**, Bring back to node and Delete |
| **Database** | Restore from a backup file, and the record of database operations |
| **Updates** | Version comparison, apply update. The node is compared with the release this management node offers, or, on a management node that publishes no releases, with what its upgrade source offers. **Publish Release on This Node** on this site's own row only where it publishes (`DeploymentHelper::isUpgradeServer()`). Another node that serves releases shows a **Publishing** box linking to its own Upgrades page instead: this management node upgrades it but never publishes for it (`JobCommandBuilder::build_publish_upgrade()` and `ApplyAndPublish::request()` refuse any node but this one) |
| **Copy** | Copy this site onto a new server and keep it dormant there; see [Site copy](#site-copy). On a dormant copy's own row, a pointer to its source's tab |
| **Jobs** | Job history filtered to this node, with status and type filters |

### Running a command on a node

There is no way to. A management node holds no mechanism for running an
instruction it composed at runtime on a managed node — no Console tab, no
`node_exec.php`, no `run_command` job (decision A1).

What a node accepts instead is a **primitive**: a name it looks up in a
vocabulary compiled into its own agent, with parameters validated against a
declared shape. A job names an operation; it never carries a command. A node
refuses anything outside that vocabulary whatever this plane asks, so what the
fleet can be made to do is bounded by what was built and signed, not by what
someone can compose.

Work with no primitive yet is done over the operator's **own SSH key**. That is
deliberate and it costs something real: those sessions are not recorded, where a
console run produced a job row with its command, operator, output and exit
status. The audit trail was given up knowingly, because a recorded path that can
run anything is still a path that can run anything, and a compromised plane
would have used it. `sshd` stays on across the current fleet (A11), so this is
the working route until the vocabulary covers the operation.

### Asking a node from outside the node page

`ObserveWordAsk` is the one way anything other than the node page asks a node a
question: the support desk's tool turns and the `server_manager/ask_node` API
action. Its `WORDS` list holds observe words only (every one a look, level 7, in
`SmActionLevels`; `mailbox_status` is sent as `spam_learning_status`, the word it
widened, to an agent that predates it), and each ask goes through the word's own `JobCommandBuilder`
builder, so the closed parameter sets, the log-access switch and the
reported-vocabulary check all apply. An ask that names a parameter its word does
not take is refused, naming the ones it takes (`ObserveWordAsk::KEYS`), so a
misspelt or invented parameter is never answered as though it had not been sent. Each ask is one job on the node's own list,
with `requested_by` recorded beside the word's parameters, so the node page shows
every answer and who asked for it.

`POST /api/v1/action/server_manager/ask_node` takes `node` (the slug), `word`,
`params` (an object of the word's parameters) and `wait` (1–90 seconds, default
60). It returns the job id, `status` (`completed`, `failed`, or `waiting` when the
node has not answered yet; the job still finishes on the node's list), the
agent's outcome and error, the processed `result` and the redacted transcript. With
neither `node` nor `word` it returns `nodes`, every node on this management node in
slug order: its slug, name, host's slug, whether it is enabled, a relay or has had its
site removed, its Joinery and agent versions, its last poll, and the words it offers;
never an address, port, key or account, and no job is queued. Only
a machine key whose scope names the action reaches it (`requires_scoped_key`), at
the look level; `requested_by` is `api_key:{id}`. A working session's machine
holds one such key, made on **Admin > API Keys** with only this action chosen.

`POST /api/v1/action/server_manager/mail_test_send` is the one operate word a
session may ask, at the change level (8), for the same kind of key: `node`,
`domain`, `wait`. It queues `mail_test_send` and returns the job and its processed
result, whose token finds the message at the probe mailbox. `ask_node` never
reaches it.

### Dashboard Features

The dashboard shows:

- **Agent Status** -- online/offline indicator with version and last heartbeat time
- **Managed Nodes** -- rows with health-based status dots (green=healthy, yellow=warning, red=problem, gray=no data), grouped by what a node is. A **host** group is a Docker box: its header shows the placement record (`mgh_managed_hosts` — address, container count against `mgh_max_sites`, whether automated provisioning may place customer containers on it), its first row is the box's own agent node (badged *host agent*, never counted as a site), and the rows under it are the containers placed there. Every other node — a bare-metal site, a relay, a DNS box, the management node itself — is a machine in its own right and is listed flat under **Machines**; a machine has no host record because its box identity is its node. A node placed on a host record that has since been deleted is listed as a machine, not dropped.
- **Publish Upgrade** -- build upgrade archives from management node source code, as a job of the management node's own agent; offered, with the Upgrades and Staged Rollout pages, only on a site that publishes releases (the `upgrade_server_active` setting, or a release already published here). Elsewhere those pages say how to turn publishing on
- **Recent Jobs** -- latest 20 jobs across all nodes

Health dot colors reflect actual server health, not check recency:
- **Red**: Last check failed, disk > 90%, or PostgreSQL not accepting connections
- **Yellow**: Disk > 80% or load average > 5
- **Green**: All metrics healthy
- **Gray**: Never checked or no data

### Edge versus direct

**Compare edge and direct** on a node's Overview answers one question: is the site slow, or is the path to it slow? This management node times the same requests two ways at the same moment: through the site's public name (its edge, such as Cloudflare or a relay) and straight at the machine's own addresses (`mgn_host`, and each public address in `mgn_addresses`, IPv4 and IPv6, which the agent reports at its join and in each escrow state post, and which follows each host report's `addresses`). No agent is involved; `EdgeOriginProbe` runs inside the request.

Each of up to 20 rounds sends, at once down every path, a GET of `/login` and a POST of `{}` to `/api/v1/action/vault_heartbeat`, which refuses it without a session; the POST is there because a request body that never arrives is a stall of its own. A request that takes 5 s or more, or never answers within 10 s, is a stall, and no round starts after 45 s, so a run finishes inside the 100 s the edge in front of this management node allows. The direct legs verify neither the certificate's name nor its chain (an origin behind an edge may present a Cloudflare Origin CA certificate or Apache's fallback one); the result names the certificate each origin presented. Requests identify themselves as `JoineryEdgeProbe/1`, which sites never count as visitors.

The completed job (`edge_vs_origin`) carries each path's requests, stalls, 50th and 95th percentile, statuses, errors and 429s, and one verdict line: *Slow through the edge, fast direct*, *Slow on the server*, or *No problem seen*, with a note when the site's public name resolves to the machine itself and both legs took one path. The POST legs carry no credential, so they count against the site's own per-address limit and land as `no_credential` rows in its request log; a node is compared at most 10 times an hour, and a 429 is reported as the site's limit, not as a stall. **Re-run** on the job page compares again.

## The agent channel

A node's agent polls its management node over an outbound HTTPS connection, takes one job at a time, and posts the result back. Nothing has to reach in: a node behind NAT or Cloudflare works the same as one with a public address, and the poll itself is how the plane knows the node is alive.

**A job names an operation; it never carries a command.** The payload is `{primitive, params}` — a name the agent looks up in a vocabulary compiled into its own binary, plus parameters validated against the bounds that primitive declares. A name the agent does not have, a parameter it did not declare, or an operation class the node does not accept is **refused on the node**, with the reason recorded and reported back, whatever the plane asked for.

Primitives are grouped into three classes, and a node's acceptance policy is set per class:

| Class | What it covers | Accepted unattended |
|---|---|---|
| `observe` | Collectors, status, listing | Yes |
| `operate` | Restarts, disk, certs, upgrades, backup runs | Yes |
| `destructive` | Restores, decommission | **No, anywhere** |

There is no class for running an arbitrary command. The agent's own test suite enforces that structurally: the vocabulary lives in its own package, exactly one file in it may start a process, and that file refuses to execute anything it cannot verify against the signed release manifest.

**A primitive that runs one of the site's PHP scripts runs it as the site's web user, not root.** Such a script loads the site, and with it the site's own code and its plugins'. The exceptions are named in the agent with the one thing each needs root for (`phpWordsRunAsRoot` in `primitives/php_words_user_test.go`): `apply_update`, `publish_upgrade` and `mail_log_summary`. A new PHP primitive fails the agent's tests until it either runs as the web user or is added to that list. Core keeps the matching list of root's own tools in `RootEntry::ROOT_TOOLS`.

The policy lives at `/etc/joinery-agent/policy.json`, root-owned, outside the web tree. A missing file means the shipped fleet-wide policy above. A file that is not root-owned, or is writable by group or other, is refused outright and the node accepts nothing until a human fixes it — trusting a file the web user could have written would defeat the only thing the file is for.

### Connecting a node (the join)

Enrollment is node-initiated and **shares no secret**. On the node, Admin → System → **Management Node**: the site's admin enters the management node's URL — just an address. The node's root agent generates an Ed25519 keypair, keeps the private half at `/etc/joinery-agent/node_identity.json` (mode 0600, root-owned), and sends a join request carrying only the public half, a claimed name and, when the machine has a site, the site's `public_html` path and its domain (`site_domain`, from `webDir`; sent again without it to a management node that refuses the field). The node's page then shows the key's short fingerprint and waits.

On the management node, the request appears on the node's Detail → **API Keys** tab: claimed name, source address, and the same fingerprint. Approving is superadmin-only and should happen **only if the fingerprint matches the node's own page exactly** — the name and address are claims anyone could make; the fingerprint comparison is the entire security of the introduction. Approval binds the public key to the node record, and fills an empty web root from the one the join named; the agent picks it up on its next check and both panels flip to Connected. After that, each status check fills an empty web root and an empty site address the same way, from what the agent reads in the site's own config: the site address becomes `https://` plus the config's domain (`webDir`). A set value is never replaced on its own, and an address another node already holds (other than a copy's source) or this management node's own is left empty and logged. When the site has moved (`manage_domain.sh set`) and its agent reports a domain that differs from the address on record (`ManagedNode::reported_site_domain_mismatch()`, read from the last status check), the node's Overview says so and offers **Update the address to https://…** (`use_reported_site_domain`), which sets it after the same refusals as the fill (`ManagedNode::site_domain_refusal()`); when one applies, the notice names it instead of the button.

**The management node stores only the public half**, so there is no credential on it that could act as the node — and enrollment adds nothing to steal: no token, no code, nothing copied by a human. A wrong approval is visible (the tab stamps the connection time, agent version, and last poll) and severable with the Disconnect button, which forgets the key; no job runs on the node until its agent pairs again.

Requests are rate-limited and expire after an hour (the agent renews its own while it waits). How many may wait is counted by where they came from (`WaitingRequests`): 5 from one network (an IPv4 address, an IPv6 /64), 100 from all strangers together, and 20 from the address of a machine this management node set up or has a host record of, whatever strangers send. The same rule holds a machine that asks this management node to keep its disk key. A server that finds no room asks again by itself. A rejected request retires its keypair — the agent introduces itself with a fresh key on the next ask.

The web tier's only involvement on the node is a handoff through three managed settings: `agent_join_request` (the URL the admin asked for), `agent_join_state` (the agent's progress, which the page renders), and `agent_leave_request` (the admin asked to disconnect). None ever holds a credential.

### Routing

A connected agent is routed to — approving the join is the routing decision, and there is no further switch. An operation with a primitive implementation runs on the node's own agent, and only there: a node without a paired agent is refused such a job at build time, with the fix (pair the node) in the message. Nothing opens SSH: a server this management node makes installs itself from its first boot. Disconnecting the agent therefore stops a node's operations until it pairs again.

Either side can end the pairing, and neither needs the other's cooperation. This plane's Disconnect button forgets the node's key. The node's own Management Node page has a Disconnect too: its agent finishes any running job, sends one signed goodbye to `/api/v1/agent/leave` (so this plane forgets the key immediately), deletes its identity, and then takes no work at all until it pairs again — and it leaves even when the goodbye cannot be delivered, in which case this plane just sees the agent go silent until someone disconnects the node here as well. Both endings run through `AgentChannelEndpoint::forgetAgent()`, so they cannot drift apart.

A node this plane forgot is told so by the plane's own answer, and keeps its key. Every poll after `forgetAgent()` is answered 401 (`This node has not paired an agent with this plane.`, or `Unknown node.` once the node is removed). The agent (1.128.0, `disowned.go`) does not leave on that answer: a management node restored from before the join, or broken, answers its whole fleet the same way. It writes the answer into the connection it reports (`disowned_time`, `disowned_reason` in `agent_join_state`, cleared by the next ordinary answer), and the node's Management Node page reads *No longer managed*, says since when, and offers Disconnect, after which the site can be connected again. A site its management node hosts is told to write to support instead.

The node's Management Node page shows the connection in use however it began (from that page, `joinery-agent join`, a site copy or `move_to_plane`): a connected agent writes it into `agent_join_state` and rewrites it whenever the page's view drifts, and clears a join request recorded while it is connected, which it would otherwise ignore.

**Moving a machine to another management node.** A site moves from its own Management Node page: Disconnect, then Connect to the other address. A machine with no site (a Docker host) has no page, so this plane asks for it: the API Keys tab's **Move to another management node** takes the other management node's address and sends `move_to_plane` (agent 1.67.0; `JobCommandBuilder::build_move_to_plane`). The agent stages a fresh keypair for that management node and files the join there under this node's slug, so an approval there gives it the same slug and its backups keep their folder name. That holds when the machine moves to its own management node too: the plane joining itself shows as its own site's host, but takes its slug from the claimed name (`AgentChannelEndpoint::adoptJoin`). The job's result names the fingerprint to compare before approving it there. The machine stays connected here until then, so an ask that is rejected or never answered loses nothing; once it is approved, the agent stores the new credential, sends this plane the same signed goodbye a Disconnect sends, and restarts onto the new management node. `joinery-agent leave` on the machine cancels a move in flight.

**After a goodbye.** The goodbye also records, on the node, when the agent left (`mgn_agent_left_time`) and, when it followed a `move_to_plane` this plane sent since the pairing began, the management node it went to (`mgn_agent_left_to`, from that job's `management_node`; `AgentChannelEndpoint::recordLeave`). From then on `ManagedNode::agent_moved_away()` answers for the row: the node page says 'Its agent moved to … on …' above every tab and that nothing here reaches the machine; Connect agent, the DNS box and Reverse DNS are not offered (Set Reverse DNS refuses); and fleet backups, patch runs and Deploy to all managed nodes leave it out without listing it. Its uptime check from outside keeps running when switched on, so a row kept only to watch a site that manages itself still does that job. A new pairing clears both fields. A plane-side Disconnect is not a goodbye and records neither.

**Handing machines between management nodes.** The **Handover** page (`/admin/server_manager/handover`, level 10; `ManagementHandover`, rows in `nho_node_handovers`, one per machine per side) moves many machines at once with what each needs to keep working where it goes. The receiving management node's admin presses **Make a handover code**: its address and a machine API key scoped to `server_manager/handover_check`, `handover_receive`, `handover_vouch` and `handover_withdraw`, shown once. It ends after 24 hours, and stays good while a machine it sent is still arriving (`keep_codes_alive()`). The giving side's admin pastes it, presses **Check every node**, and hands over the ticked ones.

- **The check.** The giver refuses a machine that was sold there (a provision `is_sold()`, a paid service tenant, a registered domain, a hosted trial, a server transfer under way), one whose data root key it holds in escrow, one whose agent lacks `move_to_plane`, and a row with no agent that is not watched only from outside. The receiver answers for the rest (`receiver_check_one()`): the row the machine lands in, and what stops it. A live row there with that name is taken back only when no machine is on it or on its way to it (watched only from outside, or its agent left); one with an agent, one being installed and one waiting for its own agent refuse it. Otherwise the newest hidden row with that name is taken back with its history, or a new row is made. Each backup folder the machine has must be on a target the receiver holds for the same bucket and folder prefix (`match_target()`: same provider, `BucketCheck::same_bucket`, same normalised prefix), or the machine is refused; an older, draining folder with no such target is a warning. A cloud server in a provider account the receiver does not hold is a warning.
- **The steps.** **Advance Management Handovers** (every minute, both sides) moves each row along. The giver sends the machine's bundle (`handover_receive`): its settings (`ManagementHandover::CARRIED`, including the never-do baseline and the backup stamps), its backup folders, its cloud server as provider and instance, its owner as an email, its API key pair. The receiver chooses and checks the row, and keeps the bundle on its own handover row (the API pair sealed) without touching the node: until the join, the giver still manages the machine. The giver then sends `move_to_plane` and, when the job reports the new key's fingerprint, vouches for it (`handover_vouch`, which answers where the arrival stands and, asked again with the same key, answers the same; a new machine, answered as row 0, is still found by its name and the code once its row is made, and the answer names that row). Within the minute the receiver approves the pending join with that fingerprint under that name, and in the same transaction the machine lands (`land()`): the row is taken back or made, gets the settings, the owner where an account with that email exists (otherwise the row's owner stays), the API pair and the folders as storage spaces on its own targets (the active one takes the machine's new backups; anything active on another target drains); the join is approved onto it (`AgentChannelEndpoint::approveJoin`, `ajr_decided_by` = `handover`). It then adopts the cloud server where it holds the account and queues a status check; a cloud record there that names another server is listed as owed. When the machine's goodbye arrives naming the receiver, and the receiver says it joined (the move job completes when the join is filed, so a plain `joinery-agent leave` afterwards also names the receiver), the giver lets go (`let_go()`): its incidents close, its uptime check stops, its storage spaces drain, the node is disabled, and its notes say where it went and that its folders are not to be deleted from Stored Backups there; its jobs, incidents and backup history stay readable. A host record whose own machine and every site have been let go is removed with the last of them, so the dashboard shows no empty host. Advance Management Handovers also removes any host record whose every machine was handed over (`retire_handed_over_hosts()`). On the receiver, a host record made for an arriving container is filed under the account its node is filed under (`ManagedHost::attach_node()`), not the receiver's default account. If the goodbye never comes but the receiver says the agent checks in there, the giver records the leave itself and lets go. An agent that leaves for anywhere else ends the row as failed, with nothing let go. A row watched only from outside (no agent) lands as soon as it is received. A container site waits until its Docker host has gone, and the giver's own machine goes last, since its agent is what publishes releases there (afterwards the management node that manages it publishes them from its node page).
- **No key crosses.** Backups seal to the machine's own keys, and each side reaches the bucket with its own credential, so the receiver lists, verifies, restores and prunes the folder's existing backups; the machine's next backup there starts a new chain in the same folder. The agent mints a fresh keypair for the receiver. A node's legacy API secret is opened on the giver and sealed again on the receiver.
- **Withdrawing.** The giver's **Cancel** works until the machine has joined: a queued move job is cancelled, and the receiver is told (`handover_withdraw`) and refuses the join, so the agent stays. The receiver's **Cancel** ends an arrival that has not joined and refuses its join; the giver sees it at its next step and ends its row, the machine staying. Since nothing lands before the join, a cancel leaves every row as it was. An arrival no giver vouches for within a week is given up. Only the code that delivered a machine acts on its arrival. **Withdraw** ends a code and every arrival it sent that has not joined (their joins refused); the giver's next call with the withdrawn code is refused, which ends its row there too, and it starts those machines again with a new code. A machine asked to move just before its giver heard the arrival ended files its join anyway, and an agent renews an unanswered join for ever: Advance Management Handovers refuses any pending join under the name of an arrival that ended in the last week, filed since that arrival was received, while no other arrival of that name is open (`ManagementHandover::refuse_stray_joins`). A handover started again vouches the agent's same staged key, and the receiver reopens the join an earlier cancel refused.
- **Not moved.** The site's `upgrade_source` (vault-gated, set on the site itself: a management node has no way to name where a site fetches its code). For a moved site to take its releases from the receiver, an admin of that site, with the vault unlocked, sets **Upgrade source** to the receiver's address on the site's own settings page. Also not moved: the jobs, incidents and uptime history, and a host record's tier and provisioning switch (the receiver's placement rebuilds the record with its defaults).

Operations cross one at a time. An operation has crossed when `JobCommandBuilder` has a `build_<op>_primitive` method for it; `transports_for()` discovers that by reflection, and `ManagementJob::createFromBuild()` stores the right shape without any caller knowing which transport ran.

**A primitive is routed to a node only when that node says it has it.** Every claim carries the agent's own list of the primitives its binary compiled in, and the plane stores it (`mgn_agent_primitives`). Routing consults that list: an operation missing from it is not sent to the agent — the builder refuses at build time (or, for `check_status`, falls to the probe transport). The node's own account is the only one that is not a guess — a version number says which release a machine runs, and only the machine says what that release compiled into it.

**The version floor.** `AgentVocabulary::FLOOR` is the oldest agent this management node supports (1.43.0). A node whose agent is below it — or reports no version, or no vocabulary at all — is offered `apply_update` and nothing else, which is how it gets back above the floor; the node list flags it. The floor is a constant that rises in a release, never a setting: the code that spoke to older agents is deleted each time it rises, so there is nothing below it for the plane to say. At or above the floor, the node's reported words decide, and an empty report is no evidence of any word.

**Word contracts never change.** A word's name, parameters and meaning are fixed once it ships; its output may gain fields and never loses or redefines one, and the plane reads a missing field as *not reported* (null), never as zero or no. A change to what a word takes or does is a new word with a new name. That is what makes routing by name sufficient on a fleet running several agent versions.

**A feature declares the words it needs.** A feature built from several words asks `AgentVocabulary::missing_words($node, [...])` once, and on a node that lacks any of them shows the one standard state — *Needs a newer agent; update this node*, naming the missing words and, below the floor, the floor (`needs_newer_agent_text` / `needs_newer_agent_html`) — never an error, a blank, or a half-rendered card. Every builder refuses a missing word with the same sentence. A node that is paired and has not checked in yet has reported its version and no words; the same call says that it reports them at its next check-in.

**Both directions of a version gap.** A claim field this plane does not know is set aside unread (`AgentChannelEndpoint::known_claim_fields`) and the rest of the claim is taken, so an agent newer than its management node keeps reporting its vocabulary; a word this plane has no builder for is stored in the vocabulary and never routed. Against a management node that still refuses an unknown claim field, the agent drops only the field the refusal names and claims again. `tests/agent_version_spread_test.php` holds a recorded older agent's poll and a newer agent's poll against this plane; the agent's `vocabulary_test.go` holds the other side.

**Version spread on the node list.** Each node row shows its agent version, how many releases it is behind the agent this management node ships (`agent_dist/manifest.json`), and a *below minimum* badge under the floor. A staged rollout (on the Upgrades page, `/admin/server_manager/publish_upgrade`) is how the spread is closed.

**The management node is a node like any other.** It pairs to its own site, and the work it does for itself — publishing a release — reaches it the same way every other operation reaches every other machine: as a primitive its own agent looks up in its own vocabulary. There is no second job source anywhere in the fleet. A row written into `mjb_management_jobs` by hand executes nothing, on any machine.

**A site managed by another management node publishes on its own.** Its agent takes jobs only from the node that manages it, and that node upgrades it but does not publish for it. Such a site that republishes what it received (getjoinery.com, managed by dev) publishes from its own Upgrades page with one button and the same node boxes: the form queues a `publish_upgrade` root request with the notes the release came with (`ReleaseNotesDrafter::upstreamNotes()`, read from the site's upgrade source; **Write other notes** replaces them), the host converger runs `publish_upgrade.php` as root with the running version and the notes, and the page shows that run's transcript. Root carries the kind out only on a site that may not mint a version (`DeploymentHelper::mayMintReleaseVersion()`), where a publish rebuilds the signed release the site runs file for file, so a request signs no new code. Root's publish is no job of the site's agent, so a rollout ticked on that form is kept as a record (`server_manager_deploy_requested`: the release, the nodes, when and by whom) and started by the **Advance Staged Rollouts** task once that release is the newest published here (`StagedRolloutRunner::start_requested_deploy()`); it is refused, with the reason shown on the page, when a newer release is published in between or the publish has not landed within 60 minutes. A site managed elsewhere never writes a new release number (`DeploymentHelper::publishes()`): one that does not run the release it received has nothing to publish, and its page says so.

### Recipes: what the agent does on its own clock

Besides the words the plane may ask for, the agent carries **recipes**: fixed sentences compiled into its `recipes` package, each one *check, repair, verify, retry, hold, escalate* for one aspect of the host. A recipe takes no parameters and is registered like a primitive, with its own pinned registry test, so a recipe cannot arrive in a build without a human naming it. The loop runs on every agent from 1.27.0, paired or not — a self-hosted box with no management node is exactly the machine that has nobody else to repair it — and nothing on the wire names, starts, stops or arms one.

The loop (`recipes/loop.go`): every ten minutes each recipe's check runs. A check answers *pass*, *fail* or *unknown*; unknown (a container, a box without systemd, a script the node cannot verify) never repairs and never counts. A repair runs only after two consecutive failing ticks, under the same job lock a plane job holds (a tick that cannot take it writes "a job is running" and tries next tick) and the same job marker (`/etc/joinery-agent/job-running`, pid first, then `recipe <name>`). Three attempts per failing run (the attempts since the check last passed, a repair last verified or the escalation closed), the second ten minutes after the first and the third thirty after the second, each due on the first tick at or after its wait even when the timer lands that tick a little early; a fourth is an **escalation** — one open per recipe, appended to on every further failing tick, closed when the check passes — during which the recipe checks and never repairs. An operator working on that aspect sets a **hold marker**, `touch /etc/joinery-agent/hold/<recipe>`: the recipe records that it is held on every failing tick and repairs nothing until the marker goes. The hold directory must be root's and writable by root alone, or the marker is ignored and the ledger says so.

Three recipes are compiled in. **`fail2ban`**: the unit is active with at least one jail, or `host_converge` runs `host_housekeeping.sh`. **`agent_supervision`**: something would restart the agent if it stopped (`agent_report`: systemd supervising this process with a restarting unit, or the cron keepalive installed), and something starts it after a reboot (a unit that restarts the agent but is not enabled fails), or `agent_converge` runs `install_agent.sh`, which writes the supervision and, under the job marker an attempt holds, restarts nothing. The host timer's daily converge already ran that installer, so a lost unit file or keepalive was back within a day; the recipe makes it minutes. An agent that a person started by hand on a systemd box is genuinely unsupervised and the installer cannot fix that without restarting it, so three attempts open a case and a person restarts the agent. **`disk_headroom`** is **check-only** (`Recipe.NoRepair`): the disk has at least 10% and at least 5 GiB available, read from `host_report`'s `disk.avail_bytes` and `disk.total_bytes`; unknown when either is unknown. On a host with a [data root](../../../docs/installation.md#the-data-root) either disk failing opens the case. The data root (`disk_pool`) fails under 10%, or under 5 GiB, or where it is smaller than 20 GiB under a quarter of its size. The root disk keeps the rule above, except on a bare-metal server whose data root records what its root disk keeps (`disk_pool.root_keeps_bytes`, 3 GiB): that root disk holds nothing that grows with the site and is filled to its last 3 GiB by design, so it fails under 1 GiB available whatever its size. It has no repair — there is no safe automatic answer to a full disk — so the loop opens a case on the first failing check, spends no attempts, and closes the case when the check passes. It runs on every node, paired or not, which is how a self-hosted box with no management node is warned about its own disk. Its rule has no slope and no history on purpose: the node holds no series. Register permits `NoRepair` only with no repair word and no repair function, and the registry test pins which recipes are check-only.

Four more are compiled in, and each **repairs with a value the node derived for itself** (`Recipe.NodeDerived`): a recipe may call a word that takes a parameter only when the value comes from the node's own answer — its own expected-units list, its own container list, its own vhost — never from the wire or a file, and the word validates the value against its own compiled set whatever the recipe passes. The registry pins which recipes are node-derived. **`service_health`**: PostgreSQL, PHP-FPM and Apache *answer*, not merely run — `host_report`'s `answers` (a request for the site's own name through Apache that must come back through PHP, and `pg_isready`), beside the unit states; a unit systemd has given up on, or one that runs and does not answer, is restarted with `restart_unit`, the first failing in dependency order (PostgreSQL, then PHP-FPM, then Apache), and an absent unit (a database on another host) is not this machine's to restart. **`container_health`**: on a Docker host, each site container runs and its site answers through PHP on its published port, or `restart_container` restarts the first that does not. A container held stopped (`held` in `host_report`'s `containers`: `hold_container`'s mark, `/etc/joinery/sites/<site>/held`) is left alone, and `restart_container` refuses it. Neither `service_health` nor `container_health` repairs while the data root is stopped by hand (`host_report`'s `data_root_stopped`, agent 1.81.1): what is on it is down on purpose, and restarting a service on it would start the data root again. **`certificate_expiry`** (hourly): every name the site vhost serves has a certificate with at least 14 days left, read over this machine's own connection with SNI (`served_certificates`); fewer means certbot's own timer failed, and `provision_certificate` re-issues the name with the fewest days, the domain taken from the node's own vhost. **`mail_gateway`** (host-scoped): while a site on the machine has mail apps on, the mail apps gateway (`joinery-mail-gateway`, plugins/mail_apps) runs and greets a mail program on 993 and 465 under each site's mail name (`host_report`'s `mail_gateway`); a stopped gateway, or one that runs and no longer greets, is restarted with `restart_unit`. systemd already restarts a gateway that exits. The unit is a constant in the recipe, never read from the report. The agent itself is never one of `service_health`'s units: its supervision is `agent_supervision`.

**`release_files`** (release-scoped: a site installed from a release, never a source checkout) is the deployment files' own recipe: the five files an upgrade starts from (`utils/upgrade.php` and its four companions) match the signed release, read from `upgrade_preflight`'s `manifest` and `files` facts alone (its disk, lock, `VERSION` and theme checks are a rollout's business and never fail this recipe), or `repair_release_files` puts each differing one back from the agent's kept copy or from this management node, asked by the hash the manifest lists. An unusable manifest is unknown here, never a failure: that is the manifest healer's case, and a repair would be refused for the same reason. See *Script trust and the manifest* for the state it clears.

A recipe has a **scope**. `release_files` is release-scoped: its subject is a signed release's own files, and a site that is a **source checkout** (a `.git` at the site root or the web root: the publishing site, a developer's box) has a tree that is the developer's, legitimately different from the last published manifest between publishes, so the recipe never ticks there, the claim reports it `not-applicable`, and both `restore_release_file` and `repair_release_files` refuse on such a site naming the checkout. `fail2ban` is host-scoped: its subject is the machine's units and jails, and an agent inside a container cannot see that machine. `agent_supervision` is site-scoped: its repair is an installer that lives in a site tree and is not in the support bundle a machine with no site runs from. Where a recipe does not apply the loop does not tick it: one journal line and one ledger line (`not_applicable`, with the reason) at start, and the claim reports the recipe as `name:not-applicable`, which the node page's Agent box shows as not here. The host's own agent watches the host.

Two ledgers, both JSON lines, one per recipe: `/etc/joinery-agent/ledger/<recipe>.jsonl` is root-only and is the one the loop reads back (the attempts of the current failing run, the open escalation); an attempt is written when it starts and its outcome when it ends, so a repair that kills the agent is still a counted, failed attempt on the next start. `{site}/cache/recipes/<recipe>.jsonl` is the same lines, readable by the site, written and never read. Events: `check`, `attempt`, `outcome` (`repaired`, `failed`, `report-only`, `interrupted`), `held`, `hold_ignored`, `busy`, `escalation`, `escalation_note`, `escalation_closed`. A `check` line is written on every failing tick and whenever the verdict changes; a pass after a pass, or an unknown after an unknown, writes nothing, so a healthy recipe's ledger is its restarts and a recipe that cannot answer does not fill its ledger with the same answer.

**Armed or report-only** is a compiled constant in the agent (`recipes.ReportOnly`, false: the loop is armed and repairs). While report-only is on, an attempt is ledgered with the outcome `report-only` and runs nothing; the two-tick rule, the backoff, the budget and the escalation count exactly as if it had run, so the ledger shows the path the armed loop would take. Arming or disarming is a release, never a setting. The fail2ban repair counts as run when the converge transcript carries the runner's ok line for `host_housekeeping.sh` and not its failure line; on a machine with no site the runner runs the whole host set and says more after that line, so the line is looked for, never required last.

The recipes an agent runs, each with its mode and, once its check has run, what the check last said, travel in every claim (`recipes`: `name:armed:fail`, `name:report-only:pass`, `name:not-applicable`, comma-separated; the verdict is `pass`, `fail` or `unknown`), are normalised on intake like the vocabulary (`AgentChannelEndpoint::normalised_recipes`, which drops an entry whose verdict is outside that set and drops the verdict from a not-applicable recipe, since one is never checked) and stored in `mgn_agent_recipes`. The Agent box on the node page lists them, one line each, so a person can see whether a node acts and whether its check passes. A failing check is the step before a case: an armed recipe is repairing it on its own clock, and if it cannot, the case it opens is the incident. A report-only escalation opens a case just the same.

#### The case

When a recipe gives up — three repair attempts since its check last passed, and it still fails — its escalation is a **case**: the same node-minted id, the same open/closed state, given a body and a delivery. The body (`recipes/case.go`) is composed once, when the escalation opens: the loop's mode, the attempts that spent the budget (time, word, outcome, bounded detail), a fresh `host_report`, the vocabulary and the recipe list, every field capped before it leaves. The node closes the case: the recipe's check passing again is the one close, and the plane never tells the node a fault is gone. A failing tick while a case is open is a note appended by id, never a second case; a new case cannot open until the old one closed.

On a paired node the case rides the claim in `cases`, a JSON object keyed by source (`recipe:fail2ban`; the unexplained-root classifier's own source lands in the same field once it is built): for each source the most recent case, open or closed, as a summary on every claim, plus the body until a claim carrying it succeeds. A closed summary keeps riding until the next case replaces it, so a close is never lost to a plane that was not listening. `cases` is one of the extras: a plane that predates it refuses the field and the agent drops every extra, as for `recipes`.

Intake (`AgentChannelEndpoint::intake_cases`) caps and re-validates every field — the field as JSON at `MAX_CASES_BYTES`, at most `MAX_CASES_PER_CLAIM` entries, free text at `MAX_CASE_TEXT`, attempts at `MAX_CASE_ATTEMPTS` with details at `MAX_CASE_ATTEMPT_DETAIL`, the host report through `sanitise_host_report`, the lists through the claim's own normalisers, times only as RFC 3339 UTC — and stores the result in `inc_incident_records` (`IncidentRecord`, node-scoped: the case store settled question Q3 names). A new id is stored; a known id is appended to (note count, newest note, a body when one rides); a close the node reports is recorded; a closed id never reopens; a source must be a recipe the node reports or a source the plane knows; at most one open case per source per node (a higher id arriving open closes the older one with a note that its close was not heard, a lower id is refused) and at most `MAX_OPEN_CASES_PER_NODE` open per node. A refusal is logged and costs the claim nothing else.

A stored case is an **incident** (see *Incidents*): intake gives it its plain title (`IncidentTitles`, the plane's own words for the recipe; the node's reason is shown under it as the node's account), its severity (warning), triage `new`, and its timeline: an `opened` event at the node's own opening time, and a `cleared` event when the node reports the close (or when a newer case shows the old close went unheard). A case first heard already closed still opened and still needs a look. Nothing on this side ever closes a case. A case rides every claim, and a claim that changes nothing writes nothing: an open case is re-stamped as still seen at most every ten minutes (`inc_last_seen_time`), and a closed summary, which rides until the next escalation replaces it, is never written again. A note is taken when the node's count is higher or its note time is newer, so a node whose ledger was trimmed and whose agent restarted (its count starts lower) still lands its newest note; the stored count never goes down.

On the node itself the agent also writes a rendered copy of the case outward, `{site}/cache/recipes/<recipe>.case.json` beside the outward ledger, written whole and never read back, carrying the case, its body and its delivery (`local`, or `management node` when a plane is polling). The site's admin header shows an open one as a core notice (`RecipeCaseNotice`) worded "as reported by the agent's ledger", on a paired node too (saying the management node has it). The record carries when the agent rendered it, and the agent renders an open case again on every failing tick, so the notice says when the agent last reported the case and, once that is more than a day old, that the record may be out of date and the agent should be checked. The hourly `RecipeCaseMail` task is the unpaired path only: while a case whose delivery is `local` is open and the agent has rendered it within the day, it sends the superadmins one plain-text mail per recipe per day — no markup, no link, the last send per recipe kept in the `recipe_case_mail_log` setting. A record the agent has not rendered for a day is not mailed until it renders it again, so a stopped agent's frozen record is not a daily mail forever; and a case a management node has is never mailed from the node, because the plane's Incidents page and header line already carry it. The web user can forge that file; what a forgery buys is a lie to the admin and one mail, and nothing root acts on.

| Recipe | Check | Repair | Reading |
|--------|-------|--------|---------|
| `fail2ban` | `host_report`: `expected_units.fail2ban` and `fail2ban_jails` | `host_converge`; verified by the transcript's last line `core installers: host_housekeeping.sh: ok` and the check again | *pass*: active with at least one jail. *fail*: inactive, failed, absent (the installer installs it; an operator who removed it on purpose sets the hold marker), or active with no jails. *unknown*: the unit state `unknown`, jails that could not be listed, or a report the node could not run |

### Log access: what the plane may read of a node's logs

The log words — and `file_head`, which reads host configuration — are gated on the node by its owner. `agent_log_access` is a managed setting on the node, off until its owner turns it on, switched from the setup wizard's Help from Joinery step or the node's own Management Node page (`/admin/admin_management_node`), where what it grants is summed up in the owner's words and listed in full in [Management Node Log Access](../../../docs/management_node_log_access.md). The agent reads it with the same spellings the page does, projects it into a root-owned marker so the file word still answers when the node's database is down, and refuses both words with `this site's owner has not allowed log access (agent_log_access is off)` while it is off — whatever the plane says. The node reports the switch on every poll as `log_access` (`on` or `off`), stored in `mgn_agent_log_access`, so the plane's Logs disclosure shows the reason before a job is queued. A node that was already connected when the switch arrived shows its administrators one notice (`AgentLogAccessNotice`) until they acknowledge it or use the switch.

Whose switch decides is the owner of what is read. A word that reads the node's own site asks the node's switch. A machine with no site of its own (a container host) has no switch: its machine words (`unit_journal`, `file_head`) read only the host, whose only owner is the management node's operator, so they run there, and its agent reports `log_access` as `on` (agent 1.102.0). The one exception is the mail apps gateway's journal, which names the members of the sites it serves: on a machine with no site it is not read (the agent refuses it, and the plane offers no Why? for it). A per-site configuration file there names its site container on the Diagnostics tab. A word that reads one co-resident container site (`site_converger`) asks that site's own `agent_log_access`, read from the site's own database through its host-owned vhost and config volume, and is refused with `the owner of the site <name> has not allowed log access` while it is off, or when the site's database does not answer.



The node reports the release its site runs on every poll (`site_release`, agent 1.156.0+), read from the site's own `VERSION` file and kept in `mgn_joinery_version`. That is where the node page, the fleet list, a site copy and the release archives kept for a node read it: a site upgraded by hand is on record at its new release by its next poll, and nothing reads a release off the site's public pages. A machine with no site, or whose file holds no release number, leaves it out and the last answer stands. After an update the version the upgrade itself reported is stored as the job completes.

The node reports how far its site's setup wizard has got (agent 1.138.0+) on every poll as `setup_progress`: the site's `setup_progress_report` setting, which `SetupProgressReport` writes after every wizard save and hourly — each step's key with `done`, `partly`, `skipped` or `open`, and each install-record line's key with its outcome word, never text. The agent rebuilds it from those closed sets and the plane does again (`AgentChannelEndpoint::setup_progress_of`), storing it in `mgn_setup_progress` when it differs; a poll with no good record sends nothing, and the last answer stands. It carries no log text or member data, so it rides the connection, not the log switch. The node's Overview shows it as the **Setup** line (`SetupProgressView`): green when every step is done or skipped, amber naming the open ones, red when an install line failed (*Plugins did not install*), grey before the agent reports it.

Everything the words return is redacted **on the node** by the agent's `redact` package before it leaves: credential values by the key names `SmSecretRedactor` masks (the two lists are pinned equal by `tests/unit/agent_redactor_parity_test.php`), in the quoted shapes and in the assignment shape in any case (`PGPASSWORD=...`, `password=...`, `api_key=...`; a lowercase name ending in `_key` is a flag or a column and stays readable), the local part of email addresses (the domain is kept, since a mail diagnosis needs it), IP addresses, and long opaque tokens. The plane's `SmSecretRedactor` is the second pass, at display time, as for every transcript. Member addresses, submitted forms and raw payloads are not returned at all: the table word reads a compiled column list that leaves them out.

**Every script word's output is masked the same way, in one place.** A word that runs a shipped script posts the script's stdout and stderr as one text, and beside the answer the script composed there can be what a program it ran printed, a PHP warning, or the site's own error logger. `maskOutput` (`primitives/mask.go` in the agent) runs over all of it; no word is exempt and no registration can switch it off. The `redact` package also reduces a database error to its kind: `Key (col)=(<value>)`, `Failing row contains (<row>)`, `COPY table, line N: <row>`, `STATEMENT: <statement>`, `parameters: <values>`, and a logged `statement:` or `execute <unnamed>:` the same way. A word keeps a value the redactor would mask only by declaring it (`ScriptSpec.Keep`):

- **Lines**: patterns that fix a whole line, name and value shape together (`^SITE_AGENT_KEY=[0-9a-f]{16}$`, the recovery key report's three lines, an uploaded backup's two object names, `RESTORE_OBJECTS_WANT=`).
- **Answer places**: for a word that prints one JSON object, the keys that mark the line as its answer (two at least) and the paths, from the top of the answer, whose values are kept (`root_ssh.keys.fingerprint` in `host_report`, `sockets.address` in `listening_sockets`, `files.*.digest` in `site_census`, `dns.node.answer` in `mailbox_status`). The answer is the last line carrying those keys. A path is a place, not a name: the same name anywhere else in the answer is masked, as is every other string, so a field added to a script is masked until it is declared. Any other JSON line (the error logger writes one per exception) is masked name by name and value by value and stays valid JSON, and a value under a credential's name (one holding `password`, `token` or `secret`) is masked whole.

Each declaration is pinned in the agent's `TestScriptOutputKeepIsDeliberate`. The markers this side reads from a masked transcript (`BACKUP_RESULT=`, `VERIFY_RESULT=`, `STAGE_SEQ=`, `core installers: X: ok`) leave unchanged, which the agent pins with a fixture per marker; `plugins/server_manager/tests/agent_masked_markers_test.php` fails when a marker is read here, by pattern or as plain text, that has no fixture there. When the output cap cut the text, the half line on each side of the cut is dropped before masking.

The scripts keep member data out of their output in the first place: a failed restore's reason is the tools' own complaints and each database error's kind (`BackupVerifier::said`), `restore_database.sh` runs psql without its DETAIL and CONTEXT lines, `recreate_site.sh` keeps a failed container's last output in the host's log directory and prints where, and a site census counts the offloaded files it could not reach and names none.

What a log job returns is recorded as the job's result by `JobResultProcessor` (`process_site_log`, `process_site_log_count`, `process_log_table_tail`) from the node's envelope, reduced to the keys the job page renders and bounded on intake (text at `LOG_EXCERPT_MAX_BYTES`, rows at `JobCommandBuilder::LOG_MAX_COUNT`, columns at `LOG_TABLE_MAX_COLUMNS`, cells at `LOG_TABLE_MAX_CELL`); a completed job whose output was not a log envelope records `read: false` and the job page says so. The job page renders a site_log result as a log box and a log_table_tail result as a table, both through `SmSecretRedactor`. A `unit_journal` result is recorded the same way (`process_unit_journal`) and rendered as the unit's verdict — state, result, exit status, last run — above its journal lines; its lines age out on the same retention window as a site log's, since they are the same kind of thing (`ManagementJob::LOG_EXCERPT_TYPES`). A `reset_failed_unit` result (`process_reset_failed_unit`) is the unit's state, sub-state and result before and after, and whether systemd accepted the reset; the job page shows both states. A reset the node accepted queues one `host_report` (unless one is queued or ran in the last minute), so the Machine tile that offered **Clear** re-measures rather than naming the cleared unit until the next report. A `file_head` result (`process_file_head`) is kept like a site log's — name, path, line count, text at the same cap — and ages out on the same window; each line was redacted on the node by its configuration shape (`redact.Config`: a line whose key names a credential is the key alone, whatever the separator; a secret named later in the line loses its value; addresses in configuration are infrastructure and stay). A `disk_usage` result (`process_disk_usage`) is rebuilt as two size tables, every entry reduced to one path and one byte count, both capped at `DISK_USAGE_MAX_ENTRIES`; nothing in it ages out, because there is nothing in it to age out.

An excerpt does not live on the plane for good. `ManagementJob` declares a retention rule in the method form: after `server_manager_log_excerpt_retention_days` (30 by default; 0 keeps everything) the standard sweep blanks the result and transcript of a completed log job and writes `{"pruned": true}` in its place, so the job row stays as the record that the plane read that node's logs on that day.

A second rule deletes the completed routine jobs (`ManagementJob::ROUTINE_TYPES`: the `never_do_check` every machine gets every five minutes) after `server_manager_routine_job_retention_days` (7 by default; 0 keeps everything). What such a check found is on its node, so the row records nothing. One that failed is kept.

### Reading refusals

A refused job is a terminal failure like any other, and reads as one everywhere a job status is shown — the message says `Refused by the node:` and then the node's own reason. The outcome the node actually reported is also recorded on its own (`mjb_agent_outcome`: `completed`, `failed` or `refused`), so a refusal can be **counted** rather than found by matching the text of an error message. `ManagementJob::refusalCountForNode()` is that count, windowed.

This matters more as the vocabulary grows. A node refusing work is a node whose plane is asking for something it should not be, or whose policy has been tightened without the plane noticing — either way it is the number, not the prose, that an alert reads.

A job this plane gives up on records the outcome `lost` (`ManagementJob::OUTCOME_LOST`), never one a node can send. The node never reported one, and inventing a verdict for it would make the refusal count untrustworthy in exactly the situation where it is being consulted.

### When a claim does not come back

An agent claims a job and then reports. If it never reports — it crashed, the box rebooted, the network went — the job would otherwise sit in `running` holding that node's concurrency lock. **A job is never handed out a second time**: whatever the node was doing may well have happened, and running a move, an upgrade or a restore again, unattended, is worse than not knowing. A lost job fails with the outcome `lost` and a message saying what it did on the node is unknown, and a person decides whether to run it again. It is found lost three ways:

- **The agent checks in idle** (agent 1.72.0+). An agent claims only while it runs nothing and owes no result, and says `idle` on that claim; whatever this plane still has as running for the node is failed as lost (`ManagementJob::markLost`), once it was handed out at least two minutes ago (`IDLE_CLAIM_GRACE_SECONDS`): a claim the agent gave up waiting for can be answered late, after the next one took a job, and its `idle` says nothing about that job. This is what catches an agent or a machine that restarted mid-job.
- **Its claim budget runs out** (`ManagementJob::failStaleClaims`, on every poll and every scheduled uptime pass): 15 minutes, or the primitive's own budget (`PRIMITIVE_CLAIM_BUDGETS`). This covers an agent that never comes back, or one too old to say it is idle.
- **An operator marks it failed**: **Mark as failed** on a running job's page, behind a confirm. It frees the node for its next job.

A result that arrives after any of these still lands: what the node did replaces `lost` (unless a newer job of the same type on the node has finished since, whose facts stand). The agent keeps every result on disk (`/etc/joinery-agent/outbox`) until this plane has taken it or refused it for good — a 4xx other than a rate limit or a refusal for the node's clock — and delivers what it kept before it claims anything, so a result posted to a management node that was down, or one cut off by a restart, arrives once it can. After an hour undelivered a result is sent as its outcome alone; after a day it is dropped and the agent's log says so, by which time this plane has failed the job as lost. A copy's `take_node_id` result is the exception: one whose post failed is dropped at once, because the copy gives up the identity it staged, and this plane never swaps node rows for a take that arrives after the job was given up on. While a unit a primitive started is still running on its own (the data root move), the agent's claim does not say idle, so the move's job keeps the node until it reports.

**Status facts are kept current on a cadence.** Version, certificate, disk and memory facts are measured only by a `check_status` job. Every scheduled uptime pass queues one for each enabled node whose agent offers the primitive and has no `check_status` completed inside the last hour (`RunNodeUptimeChecks::STATUS_REFRESH_SECONDS`, matching the hourly plugin health report), whatever the node's uptime setting — the up/down probe and the facts measure different things. The job table decides, not `mgn_last_status_check`, which the probe also stamps when it reads a site's health document. A queued or running `check_status`, or one completed inside the window, counts as cover, so a stale node yields one job per window. `host_report` rides the same cadence on its own stamp (`mgn_last_host_report_time`), except that a node whose last report says its data root is being encrypted, decrypted or re-keyed is asked every five minutes (`DATA_ROOT_RUN_REFRESH_SECONDS`); a machine this management node asked to reboot, until a report carries a new boot id, and an enrolled machine that told this escrow holder its data root opened after its last report (`DataRootEscrowSync::opened_since_report()`: a site copy's go-back, the provider's restart, a crash) are asked every two minutes (`REBOOT_REFRESH_SECONDS`), so the node page's 'opened by' is never the boot before; and a data root job or a switch of the PHP fence queues one as it ends (`JobResultProcessor::report_after_machine_change()`).

### Endpoints

`POST /api/v1/agent/join`, `/join_status`, `/claim`, `/result`, `/leave`, `/artifact`, `/job_status`. Join and join_status are unauthenticated by nature — until approval there is no identity to authenticate — and grant nothing; they are rate-limited, validated, and bounded in number. Claim and result are signed with the node's key; the plane verifies against the public half it holds, and selects jobs by the identity the **signature** proves, never by anything in the request body. Requests are schema-validated, size-capped, and refused for a clock more than five minutes from the plane's. `job_status` (signed, agent 1.52.0+) answers whether one of the node's own jobs was withdrawn here, cancelled or removed: a node waiting for its operator's approval asks every half minute, and a withdrawn job ends its wait as a refusal and takes the request off the node's page. Any other answer keeps it waiting; nothing on that route can approve a job. These are a separate route family from `/api/v1/management/*`, which runs the other way — the plane calling in to a node's web tier — and stays status-only.

`/artifact` is the one response that is bytes rather than a JSON envelope, and it is described under [Machines with no site](#machines-with-no-site). Its body fetches are metered on their own bucket (`api_agent_artifact_rate_limit_requests`, per node per window) and each is recorded, because they are the expensive ones; the small manifest fetches ride the general agent-channel limit.

The general limit (`api_agent_rate_limit_requests` per window) is counted in two buckets, one request-log row per request written at shutdown with the outcome. A request the node's **signature** proves (a result, a manifest fetch, a leave) counts toward that node's own bucket (`api_agent_node`, keyed `node:ID`); one that proves no node (a join, a missing or wrong signature, an unknown path) counts toward its address's (`api_agent`). A multi-tenant host's sites and a fleet behind one NAT share an address, so an address over its limit refuses only what proves no node: a neighbour whose signature verifies still gets in. A refused request is not recorded, so a bucket drains while it is over. The one request it does not count is a claim that succeeded: a fleet polls on a seconds cadence, which is tens of thousands of requests a day against a few hundred of everything else, and the rate-limit check counts rows with a query. A claim that fails does count, since an unsigned or mis-signed flood looks exactly like that. `AgentChannelEndpoint::meterOutcome()` is the rule.

## Cloud account tabs

The dashboard at `/admin/server_manager` has two tabs, **Main** (our main cloud accounts) and **Test** (the disposable test account). Hosts, machines, the find box, Agents asking to join, Cloud provisions and Recent Jobs show only the selected tab's boxes. `?account=main|test` selects a tab and a cookie remembers it. The other tab shows its node count and a dot when it holds an open incident that needs a person or a pending join.

An account is recorded on a host (`mgh_cloud_account`) or a node (`mgn_cloud_account`) as `main` or `test`. A node placed on a live host takes its host's account; any other node uses its own; an empty value reads as main, so an unmarked box is never hidden from the main tab. `CloudAccounts` holds the labels and the rules.

Main or test is the flag of the cloud account of ours the box is in (see *Cloud accounts*): a server created in, or adopted from, an account flagged test is `test`, any other account of ours `main` (`CloudAccounts::for_provision()`). A box made by hand is marked when it is first saved with the default account's flag (`CloudAccounts::plane_account()`), `main` when there is no default. Add Host and Connect Site ask for the account, with Main preselected. Migration `sm_016_cloud_account_backfill` marks the unmarked boxes a test-account plane created since 2026-10-07, the day its account became the test account; nothing is changed on any other plane.

A join belongs to the account of the box whose address it comes from, or of its provision. A join from an address no box or provision has appears on both tabs. A provision with no node yet belongs to the account it is in. The notices at the top of the page and the Incidents inbox are not filtered by tab.

## Join approval

An agent joins a plane by asking: it sends its name, public key and address, and a join request waits on the dashboard's **Agents asking to join** panel. Each waiting request shows what the machine said about itself: the domain its site names (`ajr_site_domain`, the machine's own word like the name), its other addresses, whether it runs in a container, its agent version and when it asked. The **Auto-Approve Provisioned Joins** task looks up where that domain points, five requests a tick, and the card says whether it is one of the machine's addresses (`ajr_domain_check`: `here`, `elsewhere`, `none`); a site behind a proxy reads `elsewhere`. No page and no join performs the lookup. A person approves it there after checking the key against what the machine printed, or a join from a machine this plane provisioned is approved automatically.

**Automatic approval** (`JoinAutoApproval`, run each minute by the *Auto-Approve Provisioned Joins* scheduled task) approves a pending request only when all of these hold:

1. its source address (IPv4 or IPv6) belongs to a provision that is installing or done;
2. its claimed name is exactly that provision's site name (the site agent) or `<site name>-host` (the host agent);
3. its key equals the one the provision's install showed for that agent — recorded when the server reports its install done (`cvp_expected_site_key`, `cvp_expected_host_key`), read from the host agent's `Key fingerprint:` line and the site agent's `SITE_AGENT_KEY=` line the report carries (for a Starter site, its `site_create` job's output) — and not yet used;
4. the cloud provider reports the instance running at that address;
5. the site node has no agent yet, or no host agent is paired on the machine.

The first three and the fifth are database reads and run before the provider is asked, so a request from a stranger never causes a provider call. Any doubt leaves the request pending for a person; automatic approval never rejects anything. An approved key is consumed, and the request is marked `ajr_decided_by = auto`.

The panel shows, for a request that matches a provision, why it is still there ("no key was recorded from this provision's install", "the key does not match the one the install showed", and so on); a key that differs from the install's is flagged in red. Joins from machines this plane did not provision are always approved by a person. A node made by a join has no site address and its uptime monitoring off; the first site domain its agent reports fills the address and turns monitoring on (`ManagedNode::adopt_reported_site_domain()`; not for a dormant copy or a node being installed), so a joined site that stops answering opens `plane:site_down`. A person approving a join from a provisioned machine approves it as that machine's site node, its host's node, or a site in a container on it, and only once the provider reports the instance running at the join's address. Site copies approve their own agent. Setting `server_manager_auto_approve_joins` switches the automatic approval off.

### A server its owner adds from their own account

Where this management node sells hosting, a member can put a Joinery site they run themselves under its management, and take it out again, from Your Sites (`JoinedServers`, `SiteRemoval`).

- **Add.** *Add a server I already run* takes the site's address and links to that site's own Management Node page with this node's address filled in (`?connect_to=`; shown as a link, since the script policy lets a form's answer go nowhere but this site). A site still holding a connection its management node ended (*No longer managed*) is disconnected first; Disconnect keeps the address, so the form comes back filled in. The owner presses Connect there, which files the ordinary join request, then *Add this server to my account there*, which opens `/profile/server_manager?claim=<fingerprint>` here. Signed in, they press **Add this server** (`claim_server`): the request is theirs (`ajr_usr_user_id`). Nothing is pasted, and a join can only start from inside the machine's own admin console.
- **Approval.** Management is free: any account's claimed request is approved at once (`adoptJoin`, `ajr_decided_by = owner`), within the account's limit. A join from a machine this plane provisioned is the exception: `adoptJoin` refuses it, and it waits on *Agents asking to join*, tagged *member's server* with the account, for a person. The site's setup wizard offers the same join on its Help from Joinery step: **Connect to getjoinery** files the request to the site's `services_url`, and the step links its owner here to finish. Backups are not part of free management: this management node backs such a server up only while the email and backups bundle pays for its site (an active backups service row of the owner's for the address the server reports, `JoinedServers::backups_included`). Without it the node is not eligible for scheduled backups (`FleetBackupPolicy::not_included`), raises no backup incidents, and its Backups line reads *Not included: backups come with the email and backups bundle*. Asking to join from the site's own page records `manager_backups = none` there, so the site keeps offering where its backups go until a manager backup lands or a backups service is rented.
- **Where it stands.** Nobody looks at such an approval, so what the machine says of its addresses is not believed: the node is keyed by the address the join came from, and it is grouped only with a host record that is the same account's own (`ManagedHost::account()`: every live node on it was added from that account, and it takes no new sites). It never joins a host of ours, uses one of its places, or becomes its agent, at the approval or at a later host report; it stands alone, or on a record of its own.
- **Whose it is.** `adoptJoin()` and `approveJoin()` write the claimer onto the node (`mgn_owner_usr_user_id`), and Your Sites lists it under *Servers you run*. One account may have `JoinedServers::LIMIT` of them.
- **Let go.** *Stop managing and remove*, on such a server and on a built site on the buyer's own Linode, forgets the agent, switches off checks and backups, disables the node and closes its incidents (`InstanceTransferFinish::let_go_node`); a bundle bought for the site is cancelled to the end of its paid period, unless its subscription also pays for something the buyer keeps, which the question and the message then say (`SiteRemoval::cancel_bundle`; for a server its owner added, the bundle paying for the owner's service rows at the address the server reports, `JoinedServers::bundle_order_item_id`) and its row leaves the page. The let-go node's row stays, disabled, as a record; like a row whose agent said goodbye, it holds its site address against nobody (`ManagedNode::holds_site_address`): the same machine connected again takes the address, and the name can be ordered as a new site. An order that never built and cost nothing has **Remove**. A site we host ends by cancelling its subscription, and a never-built order that was paid for is a person's to refund.

## Machines with no site

Some machines a management node manages host no Joinery site at all — a mail relay, a Docker host. They run the same agent in a **machine posture**: no site root, no local database, no admin page, and no platform release ever delivered to them. Two things follow, and both are served by the same endpoint.

### Keeping the agent current

A machine with a site tree finds its next binary in `public_html/agent_dist`, put there by its own upgrade, and updates without asking anyone. A machine with no site has no such directory, so it fetches from its management node instead: a signed request to `/api/v1/agent/artifact` for the dist manifest, and — when the version differs from what it is running — for the binary for its architecture.

**Nothing about verification moves.** The agent decompresses, checks the sha256, and verifies an Ed25519 signature against the public key compiled into its own binary at build time, exactly as it does for a locally delivered artifact. The management node does not hold the release key and cannot sign an agent, so a plane serving a hostile binary produces a refusal and a recorded rejection. The endpoint is a delivery route for bytes that were always verified on arrival.

The request names a **kind** from a closed set and, for a binary, an **architecture** matched against a pattern. It never names a file: the plane resolves what to send out of its own manifest, so nothing a node sends is read as a path.

### The support bundle

A script-invoking primitive verifies its script against the signed release manifest before running it as root. On a site that manifest is `RELEASE_MANIFEST` and `RELEASE_MANIFEST.sig` at the site root, beside `public_html`; `install.sh` places it there when it lays down a fresh site (bare metal and the Docker image alike, from whichever archive it actually applied) and `upgrade.php` replaces it on every upgrade. A site tree without it refuses every script primitive, `apply_update` included. On a machine with no site there is no release manifest, so there is nothing to verify against and no script primitive can run at all — which would leave the machine's whole vocabulary in embedded Go.

**Only the site that built the shipped agent signs.** The agent verifies against the key compiled into its binary, so the key that built the bundle in `agent_dist/` is the only one whose signatures any node will accept; `agent_dist/manifest.json` records it as `signing_public_key`. `TreeManifestPublisher::authority()` compares that key with the site's own `config/agent_signing_key` and the publish signs only when they are the same (a bundle that predates the record counts as built here when the agent source is on the box). A site that received its agent from upstream — getjoinery, republishing for the beta testers — holds a different key, and a manifest it signed is one its own agent and every node it serves would refuse. Such a site carries forward the manifest it received: into the core archive from its own site root, and for each theme and plugin from the directory that ships, leaving its live tree exactly as upstream delivered it. A site that republishes (it may not mint a release number) also builds each archive from exactly the files that manifest lists, each checked against its hash (`TreeManifestPublisher::republish_artifact()`; see docs/deploy_and_upgrade.md), and rebuilds nothing — the agent, the support bundle and the other binaries ride along as received. A received manifest that turns out to be signed with the site's own key, or that does not verify against the bundle's key, aborts the publish and says so, rather than republishing a tree nothing can run.

### When a node cannot verify its own scripts

Verification fails in two ways, and they are opposite problems.

**A file does not match its signed hash**, or is not listed at all. The manifest is good and is doing its job: the file on disk is not the file that was published. That script refuses, and nothing repairs it automatically — find out why the file differs.

**The manifest itself cannot be used** — absent, unparseable, or signed by a key this agent does not carry. Nothing is known about any file, so every script primitive refuses at once, `apply_update` among them. A node in this state cannot be repaired by sending it work: the upgrade that would deliver a good manifest is refused by the check that is failing, and no non-script primitive writes a file.

The agent recovers from the second on its own. Every ten minutes it asks whether the core manifest is usable; when it is not, it reads the release its site runs from `public_html/VERSION`, asks the plane for that release's signed manifest over the artifact endpoint (`release_manifest`, naming an artifact and a version — never a path), verifies it against the key compiled into its own binary, and writes the pair to the site root. A manifest that does not verify is refused and not asked about again until what is on offer changes. The plane holds no release key and cannot sign one, so serving these bytes gives it no new authority — the same footing on which it already serves agent binaries. `ReleaseManifestSource` reads the pair straight out of the published archive, so any version still in `static_files` can be served; one pruned by retention cannot, and the agent says so rather than retrying silently.

Recovery is driven by `ArtifactManifests.Usable()`, which reports only on loading the manifest. A hash mismatch is raised by `Verify()` and never reaches it, so recovery is structurally incapable of firing on a modified file — the case where replacing the manifest would destroy the evidence.

The manifest is read back into the agent under an 8 MiB cap of its own; the 64 KiB cap that bounds every ordinary plane answer cannot carry one. The claim is the other answer with its own cap: the agent reports the most it reads (`claim_bytes`, 1 MiB from agent 1.45.0), because a long backup chain's jobs outgrow 64 KiB, and the plane holds each job it hands out to that (`AgentChannelEndpoint::claim_body_limit`, `dispatch_refusal`); a claim that reports none is held to 64 KiB. Each file is landed through a temporary file created with `O_EXCL` in the site root, with mode and ownership set on the descriptor rather than by path — the site tree is owned by the web user, so a root process writing there by name is a path a web-layer compromise can redirect.

A verifier is cached only while the manifest on disk is still the one it was parsed from, keyed on size, mtime, mode and inode. One agent build spans many core releases, so a parse held for the life of the process would have a routine upgrade reading as every file having been modified since release, and a manifest broken under a running agent staying invisible while the node reported itself healthy.

Scope is the core release. A plugin or theme carries its own manifest, and a node whose plugin manifest is bad still has a working `apply_update`, so an ordinary upgrade repairs it.

**The state is visible without opening a job.** A node reports `script_trust` on every poll, and a refusal that carries either wording is classified and stamped on the node as it arrives (`mgn_script_trust`, with when it was first seen, the reason verbatim, and the job type that refused). Such a node raises a critical incident (`plane:unmanageable`); its failing backups are a symptom, not a second problem. A node's own report wins over a stale refusal in both directions for the manifest. The report looks at the five deployment files and no other, so a refusal of any other script stays flagged until the job type that refused completes; an absent report — an older agent, a machine with no site whose bundle has not landed yet — is left alone and never reads as healthy. A machine with no site reports on the support bundle, the tree it actually runs scripts from, so it sets and clears the state the way a site node does.

**The deployment files an upgrade replaces first.** `utils/upgrade.php` copies five of its own files (`utils/upgrade.php`, `utils/update_database.php`, `includes/DatabaseUpdater.php`, `includes/DeploymentHelper.php`, `includes/PackageSignature.php`) over the live ones before anything else is checked, so a run that then stops short of a deploy leaves the old release with new deployment files in it. They no longer match the installed manifest, the agent refuses `upgrade.php` as modified, and every later `apply_update` is refused the same way. Three things keep a node out of that state. The upgrade itself puts the replaced files back, and empties staging, when it ends without the live `VERSION` having changed (`DeploymentHelper::restoreSelfUpdateFiles`). The agent, which lives outside the upgrade's process group, keeps a copy of each of the five that matches the installed manifest before every `apply_update` (`/etc/joinery-agent/release-files/`, tagged with the release) and settles afterwards, and on its manifest-check clock, whatever happened to the run: a file that no longer matches while the `VERSION` is unchanged is written back from the kept copy, never over a running upgrade (the upgrade lock is checked) and only with bytes whose sha256 is the one the key-verified manifest lists for that path. And the `restore_release_file` word does the same on demand for a node already in the state: its one parameter names one of the five files, the bytes come from the kept copy or, failing that, from this management node (artifact kind `release_file`, read out of the published core archive of the installed version by `ReleaseManifestSource::read_file`), they are checked against the manifest before a byte is written, every directory is opened relative to the one before it without following links, the file's mode and owner are kept, and the file it replaces is saved under `release-files/replaced/`. It refuses when the file already matches, when the manifest itself is unusable, and when no source has a verifying copy. The node asks this management node for the file **by the sha256 its manifest lists** (the `release_file` request's `sha256`; `ReleaseManifestSource::read_file_by_hash` searches every published core archive, the node's `VERSION` only a hint of where to look first), because the `VERSION` and the manifest can disagree: a deploy that fails its tier and rolls back puts the old code and `VERSION` back under the new release's manifest, and a file served for the `VERSION`'s release is then exactly the one the node refuses. `repair_release_files` is the same for every differing file in one parameterless word, and the node runs it itself: recipe **`release_files`** checks the five files every ten minutes (`upgrade_preflight`'s `manifest` and `files` facts; an unusable manifest is unknown, the healer's case, never repaired) and repairs after two failing checks, so a node in this state is upgradeable again within about twenty minutes with no one's hand on it.

**The poll names the files.** A node whose manifest is good but whose five deployment files differ reports `script_trust` as `untrusted_file`, and `script_trust_files` lists the ones that differ (`mgn_script_trust_files`). An empty list is the node saying it looked and every file matches, which is what clears the state once a file has been put back; an agent that does not report the list cannot clear it. While an upgrade holds the site's upgrade lock the poll gives neither, so the stored state stands: `upgrade.php` replaces itself minutes before the manifest changes, and a file differs on the way through. The agent asks the kernel's lock table (`/proc/locks`), never the lock itself, because `upgrade.php` refuses to start when it cannot take the lock at once; `upgrade_preflight`'s lock check and the start-up recovery of the deployment files ask the same way. A refusal and the poll's list are two findings held side by side (the refusal in `mgn_script_trust_reason` and `mgn_script_trust_job_type`, the list in `mgn_script_trust_files`), the worse one setting the state, and each clears only itself: a job completing releases its refusal and leaves the files the poll still names, and the poll's empty list releases the files and a refusal of one of them, never a refusal of another script. The node page and the `plane:unmanageable` incident list the files, with **Put them all back** (`repair_release_files`, one job for every differing file) on a node whose agent reports it and **Restore signed copy** beside each on a node whose agent reports `restore_release_file`. A site that runs from source code is offered neither: its files may differ from the last release, and its agent leaves them alone.

**The publishing site's own changes are not tampering.** The site that signs releases runs from the tree it signs, and its live manifest is rewritten only when it publishes, so a script committed or edited in between is refused until the next publish (the publisher and the host report run from the signed copy the agent keeps, below). When a file refusal, or a poll naming differing deployment files, arrives for this management node's own record, this site is a git checkout that re-signs its own tree on publish (`TreeManifestPublisher::signsItsOwnTree()`), and the refused file is either identical to its last commit or one the web server cannot write, nor any folder from it up to the site root (`NodeMonitorHealth::beyond_this_process()`), the state is `unpublished_file` instead (`NodeMonitorHealth::changed_here_after_publish()`, and `file_changed_here_after_publish()` for each file the poll names, every one of which must pass). Agent results are handled by the web server, so the second test asks whether the web user could have made the change, which is the compromise the file check exists to catch; the agent still refuses to run the file. It shows on the node page as a warning and raises no incident, and clears the same way after the publish: the job type completing, the poll's empty list. Any other node, a tree the web user can write (every node a release installs), a process that can write the file, or a site that cannot sign its own tree keeps `untrusted_file`.

The support bundle closes that. A publish builds `public_html/agent_dist/support_bundle.tar.gz`: a small tree carrying the scripts those machines' primitives invoke, at site-root-relative paths, with its own `RELEASE_MANIFEST` and `.sig` signed by the release key. A siteless machine fetches it over the same artifact endpoint, verifies the signature against its baked-in key, checks every listed file's hash **and** that the tree holds nothing the manifest does not list, then unpacks it root-owned to `/opt/joinery-agent/tree`. A bundle that fails its signature or file check is not fetched again until the management node offers different bytes. Bytes that arrive under another hash than the one offered, as a fetch across a publish's swap does, are fetched again on the next check. `install.sh docker` also installs the release's own bundle from `agent_dist/` with `joinery-agent bundle install FILE --statement=RELEASE_STATEMENT` (agent 1.75.0), which holds the file to the same checks and the public log and then runs the converge a fetched bundle runs, so a Docker host that never joins a management node has its host timer too. On a joined machine the binary and the bundle are its management node's release: a bundle on offer replaces the one installed whenever their bytes differ, as the self-update replaces the binary, but never with an older release's. The self-update refuses a binary whose version is lower than the running one (agent 1.137.0), and on a machine that checks the public log a bundle whose release statement names a lower release than the one recorded beside the installed bundle; a signed old release may still carry a hole a later one fixed. Script primitives resolve against that tree when there is no site root; a machine with a site root uses the site root, and a machine with neither refuses as it always has.

**A machine whose agent never joined keeps itself current.** The ScrollDaddy DNS servers and a Docker host installed with no management node run the agent unjoined: it takes no jobs and makes no connection, and is there to check the package fix channel's signature and to install the support bundle, whose host converger runs the hourly security check and takes our package fixes ahead of Ubuntu. Nothing would hand such a machine a new agent or bundle, so the host converger installs a daily timer there (`unjoined_refresh.sh`, section 10d1 of `host_housekeeping.sh`, only where `/etc/joinery-agent/node_identity.json` is absent). Each run asks the upgrade server (getjoinery.com by default) which release is current from the `x-joinery-version` header of `/utils/latest_release`, which names the release that address hands out, and when it is another than the one recorded in `/var/lib/joinery-agent/dist/RELEASE`, downloads that release's archive by name (at most 1 GB), takes four named files of its `agent_dist` (the manifest, this machine's agent binary, the support bundle, the release statement) into `/var/lib/joinery-agent/dist` by rename, installs its bundle with `joinery-agent bundle install`, and records the release last, so an install that failed is tried again the next day. The agent's service file is not among the four: the agent's checks do not cover it, and the agent writes the unit its own checked binary carries. `AGENT_DIST_DIR` in `/etc/joinery-agent/joinery-agent.env` points the agent's self-update at that folder, so the agent checks and swaps its own binary within a minute. The script fetches only, and the release number it is told only decides whether to fetch; the agent refuses what is not signed and logged, and an older release. When the machine joins, the converger removes the timer and the `AGENT_DIST_DIR` line and restarts the agent: a local folder would otherwise win over the management node for good. The mail relay never runs it: its code changes only with a relay update, which carries the owners' trust step.

A DNS server's own two programs come the same way without a management node: the bundle carries `install_dns_server.sh`, a `HOST_PLUGIN_INSTALLERS` entry of the machine-mode runner that keeps the timer `joinery-dns-update.timer` on a machine with `/etc/scrolldaddy/scrolldaddy.env` and does nothing anywhere else, and `dns_server_update.sh`, which fetches the signed `dns_filtering` package, checks it with `joinery-agent verify-package` and swaps the programs ([DNS servers](../../dns_filtering/docs/dns_servers.md)).

**Live proofs of agent words.** A changed agent word can be run once on a real machine before the release ships it, and the run recorded (`AgentLiveProofs`, `agent_live_proofs.json`); `record_live_proof.php list` names the changed words with no recorded run. A publish is not held on it. The live-tier test `agent_live_proofs_live` runs them (`AgentLiveProofRun`). It builds the agent from the source being prepared and the support bundle from this tree with the release's own publishers, in a scratch site whose only release key is one made for the run, so the binary differs from a release's only in the key baked into it and nothing the fleet trusts signs anything. It makes a throwaway server in the test cloud account (`test_server.php`), installs the agent (`install_agent.sh --siteless`) and the bundle over SSH, joins it to this management node, approves the join as the fingerprint the machine printed, only when it came from the server's own address (the address this plane saw it arrive from, never what the machine reports) under the run's label, and marks the node a test build (`mgn_agent_test_build`). This plane offers such a node none of its own agents or bundles (`AgentChannelEndpoint::OWN_BUILD_KINDS`, answered as a plane with none has), which it would refuse, each refusal an incident. Each word is queued as a job and judged (completed with an answer to read; for `install_security_updates`, an outcome that installed or found nothing to install), and a passing word is recorded with the build's agent version. The node, its join requests, the server, its DNS and the run's key are then removed, whatever happened; each run builds in a fresh scratch site, so a killed run's key is never reused. Only the words in `AgentLiveProofRun::RECIPES` can be proven on a bare machine. The words a site runs (`SITE_RECIPES`: `upgrade_preflight`, `apply_update`, `site_log`) are proven by the live test `agent_live_proofs_site_live`: the agent is built trusting the run's key and the real release keys; a candidate core archive is built from this tree as a publish stages it (`build_candidate`: publish's exclusions, which a safe test pins to publish_upgrade.php's own, the licenses, the config template, install_tools and sysadmin_tools, the run's agent in `agent_dist`, the next version, no release statement), signed with the run's key and checked against it; the newest published release is installed on a throwaway server as the provisioning flow installs a bare-metal site; the run's agent replaces the release's, its dist pinned to its own so it never updates back; and `upgrade_preflight`, `apply_update` onto the candidate (served from the server to itself, the run's key added to that site's trusted keys and the log requirement lifted there alone) and `upgrade_preflight` again run through it, judged by `StagedRolloutRunner`'s own `preflight_verdict` and `gate`, then `site_log` reads the upgraded site's access log. The installed `upgrade.php` self-updates to the candidate's and re-runs it, as every node's upgrade does. A changed word in neither list (`publish_upgrade`, which only the publishing box runs) is proven by hand with `record_live_proof.php`.

The bundle carries the host installers and nothing that reads a site, so a site question never goes to a machine in machine posture: the status processor asks a node for its recovery key only where `ManagedNode::hosts_site()` says there is a site to ask about, the same test the recovery-key page applies before calling a node not applicable. A site primitive that reaches such a machine anyway is refused as a posture, in words the trust classifier leaves alone ("this machine has no site, and its support bundle does not carry ..."), never as a file that fails its release.

The bundle's contents are a deliberate list in `SupportBundlePublisher`, not a directory sweep — every entry is a script some primitive names, and adding one is a visible decision. The Docker host is its consumer: `decommission_site` runs the bundled `remove_account.sh`, `host_report` reads the machine with `host_report.sh`, and `host_converge` runs the bundled host runner (`_plugin_installers_start.sh --machine`) over the two host installers, `host_housekeeping.sh` and `install_host_converger.sh`, with `_tree_trust.sh` beside them and the Cloudflare range list at its site-root-relative path. That is how a machine with no site converges its own fail2ban and installs its own host timer; the site installers (agent, parser jail, vhost, permissions, secrets) are deliberately not in the list, since a site installer on a machine with no site has nothing to install. A script that sources another needs that sibling in the list at the same relative path, and so does every file the functions it calls there use beside them: `setup_ssl.sh` sources `install.sh`, whose certificate retry is armed by `arm_ssl_retry.sh`, so both ship. The safe test `agent_machine_scripts_bundled` follows each bundled script's calls into `install.sh` and fails on a file the bundle leaves out. Binaries the scripts invoke ship under `bin/` with one file per architecture (`bin/<tool>-linux-amd64`, `bin/<tool>-linux-arm64`) and the script selecting on `uname -m`: one bundle carries both, so no machine can end up holding one built for the wrong architecture.

**An edited publisher publishes from the button.** The agent runs `publish_upgrade.php` only when its bytes match the signed manifest, and the publisher is what signs the next one. So the agent keeps a copy of the publisher whenever the file on disk verifies (before a publish, as one ends, and on its ten-minute settle tick), in `/var/lib/joinery-agent/signed-copies/` (root only), and the `publish_upgrade` word, on a source checkout whose publisher has been edited, runs that copy, re-checked against the manifest's hash, with `includes/` linked to the live tree (agent 1.143.0+, `signed_copy.go`). The release it builds carries the edited publisher, which runs from the next publish. So a publish is the last release's publisher with this tree's classes and scripts: a change to something the publisher calls keeps the form the last release's publisher uses, until a release has carried the new one (`last_publisher_test` reads that publisher against the tree). A publish that stops part way leaves the files it had written changed in the checkout; the box's `follow_main.sh` puts them back before its next pull (`ReleaseCommit::putBackLeftovers()`). The agent does the same before it runs a publish (agent 1.156.10+, `publish_leftovers.go`): it runs `git` as the account that owns the checkout, never as root, and only when `VERSION`, the install SQL and the files the publishers of built programs write are all that differs from the last commit; a raised plugin or theme version is left to `follow_main.sh`. The job's output begins with what was put back, or with why the checkout was left as it is, and a put-back that leaves the checkout still changed refuses the publish (`tests/unit/agent_publish_only_files_test.php` holds the agent's list of those files to `ReleaseCommit::publishWrite()`). The job's output says when the copy ran. A box with no kept copy yet still refuses the edited file; the Upgrades page sends to a shell only for an agent older than 1.143.0.

**The host report keeps answering between a commit and the publish.** The publishing box follows the main branch, so a commit to `host_report.sh` is on its disk before the publish that signs it. The agent keeps signed copies of the report too, with the four files it reads from its own tree (`_site_engine.sh`, `_kernel_settings.sh`, `_site_run_spec.sh`, `joinery_data_root.sh`), as a small tree in `signed-copies/trees/<site folder>/`, and runs those when any of the five has been edited since it was signed (agent 1.156.2+). All five are re-checked against the manifest on every run, and one that fails refuses them all. The job's result carries `ran_signed_copy`; its output is the report alone. Copies are taken as a publish ends and on the settle tick, on a source checkout only.

The list runs from the publishing box, so `SupportBundlePublisher.php` is a held path (`ReleaseCommit::heldPath()`, with `publish_upgrade.php`, `ReleaseCommit.php` and every other `*Publisher` class): while it has an uncommitted change, the publish refuses. The scripts themselves come from the commit. A bundle that cannot be rebuilt (a listed script missing from the commit) carries the previous one forward with a warning; a release that would ship no bundle at all is refused, a republish too.

Its version is the hash of its own manifest body, so a publish that changes no bundled script leaves the bundle byte-identical and no machine downloads anything. The plane also advertises the tarball's sha256, which an agent uses only to skip a transfer it already has — what makes the tree runnable is the signature inside it.

Each machine reports the bundle version it holds on every claim, stored as `mgn_agent_bundle_version`. On a machine nobody logs into, that column is the evidence the bundle arrived.

### Enrolling one

There is no admin page on these machines, so the ceremony is the same one reached from the command line:

```bash
joinery-agent join --management-node=https://plane.example.com [--name=NAME] [--no-wait]
joinery-agent status
joinery-agent leave
```

`join` generates the keypair, sends only the public half, and prints the fingerprint to compare against the pending request on the plane — the same comparison, and the same approval, as a node enrolling from its own admin page. The address begins with `https://`: what a management node answers runs as root on the machine, so the connection has to prove who is speaking. `http://` is accepted only for `localhost` or a private IP address, a test network's; the site's own page holds its address to the same rule. `--name` is what the plane's pending list shows for this machine (default: the hostname, which on a fresh VPS is usually `localhost`). Without `--no-wait` the command waits up to five minutes for the approval; with it, the command returns once the ask is lodged. Either way the running agent finishes the join itself: it watches the staged keypair, and when the plane approves — minutes or hours later — it stores the credential and starts polling without a restart or anyone at the terminal. `install.sh docker --management-node=URL --node-name=NAME` is how a plane-built host asks. `leave` deletes the credential; the running agent sees it gone within seconds and restarts without it, so a `join` after a `leave` is finished the same way.

**A host agent is born at the Docker install and nowhere else.** `install.sh docker` places it (`install_agent.sh --siteless --dist-dir=<tree>/public_html/agent_dist`, the one caller of `--siteless` in the tree, pinned by `installer_contract_test`) after the host's housekeeping, and with `--management-node=URL [--node-name=NAME]` asks to join in the same run; approval on the plane links the host record to the new node. Nothing later installs one: no upgrade, container start, plugin installer or plane job reaches a host that has no agent, and once installed the agent keeps itself current from the plane. A host built before the Docker install placed agents gets one the same way, by running `install.sh docker --management-node=URL --node-name=NAME` once from a current release tree copied onto it; that run's already-installed branch does the housekeeping and the agent install and nothing else. `--siteless` is explicit and never inferred — a missing site config keeps meaning "not my machine, exit 0" for everything else.

### The Docker host as a node

A shared Docker host is a plain ManagedNode in machine posture — paired, addressed and versioned like any node, with no web root and no container name. `install.sh docker` installs the host's own siteless agent as part of the install and, given `--management-node=URL` (and `--node-name=NAME` for the pending list), lodges its join; the machine that runs our Docker is managed by its own agent, which is the only path to certificate renewal or site removal once SSH is gone. The placement record (`mgh_managed_hosts`) stays what it is: which containers live where. One nullable link joins the two worlds: `mgh_mgn_managed_node_id` on the host record names the host's own paired node. Approving the host agent's join sets it, and so does each host report the machine sends (`ManagedHost::link_host_node`, from this plane's own records: the placement record the machine is itself placed in, when it has no host node; otherwise, for a machine that is no record's agent yet, the first record for its address, unless that one has a live host node already, which is never re-pointed), and the host's edit page sets it by hand. That is the routing chain for host-scope work — a container victim's `mgn_mgh_managed_host_id` finds the host record, the host record names the host's node, and the job is addressed there. Sibling containers on a host are found by `mgn_mgh_managed_host_id` and nothing else; `ManagedHost::ensure_for_node()` mints or links the placement record the moment a node needs a container port, so the FK is never absent where it matters. The writers that see every kind of node — the add/edit form and join approval — go through `ManagedHost::place_node()`, which mints a record only for a node that names a container and otherwise just links a record that already exists at the address (a host's own agent landing on the record its containers point at). A bare machine gets no placement record: it is only a node. A site agent running inside a container says so, on its join and on every claim (`container`, agent 1.70.0 and later); the plane then names the container for the site folder in the node's web root and places the node on its Docker host's record (`ManagedNode::adopt_reported_container()`), so a site that joins a management node is grouped under its host the same as one that node created. A node already named and placed is left alone; one named before placement existed and never placed is placed then, on the record for its own address. A machine with no site never says it.

A host record can be deleted (soft) from its edit page — last, deliberately: the delete refuses while any container site still names it as placement, and while its own agent node record is live.

### Removing a container site (decommission)

Removing one site from a shared Docker host is host-scope work — the container, its own `{site}_<name>` volumes (the fifteen install.sh creates, by exact name, so a sibling site named `{site}_<word>` keeps its own), the reverse-proxy vhost and the web root all live outside the container — so it runs as the **`decommission_site` destructive primitive on the host's own agent**. The wire carries exactly one parameter, the site's *name* (`^[a-z0-9_-]{1,50}$`); every path is composed on the host from compiled-in patterns, and the plane cannot express one.

**The site being destroyed approves its own removal.** The host agent locates the victim through two host-owned files — the vhost names the container's published web port, and the config volume's host-side path (`/var/lib/docker/volumes/{site}_config/_data/`) carries its database credential — then connects over the container's published loopback database port (web port + 1000) and stages an approval into the *victim's* settings table, sealed to the *victim's* proven backup recovery key. The victim's own Backups page renders it (`ApprovalChallengePanel`, decommission scope: this site will be destroyed, permanently), with the site's own record of its last completed offsite upload as the load-bearing fact. The ceremony has its own settings rows, HKDF context and plaintext tag (`decommission_approval_*`, `joinery-decommission-approval:`), so a decommission answer and a restore answer can never satisfy each other. The plane is not in the path: the primitive declares no parameter an answer could travel through. The victim's credential is held in memory for the life of the connection, never at rest; everything read from the victim is treated as untrusted display data.

Only after the answer verifies does the host run the bundled, self-verifying `remove_account.sh`, whose output carries its own verdict (`DECOMMISSION_VERIFIED` / `DECOMMISSION_FAILED_VERIFY`). Before it deletes the vhost, the script reads the certificates the vhost names (each `/etc/letsencrypt/live/<name>/` and `/etc/ssl/joinery/<domain>`); once the vhost, the site's certbot-made `<site>-le-ssl.conf` and the vhost's backups are gone, it removes each through its sibling `remove_site_certificate.sh`, which keeps any certificate anything else on the machine still uses or serves, so certbot stops renewing a domain that has left the host. A certificate it could not remove is a warning in the output, not a failed verdict. It removes only a container install.sh made: one running the site's own image (`joinery-<site>`, any tag) with every mount one of the site's own named volumes. Anything else (another image, a bind mount, another site's volume) is refused before anything is removed; a container made by hand is removed by hand. The script touches nothing of another site on the machine: it checks the name's shape, stops or removes a container only of exactly that name (Docker would otherwise fall back to a container ID starting with it), removes the site's volumes by exact name (plus `<site>_postgres_pg<major>`, the old database a rebase keeps, its `pre-rebase` images and `/root/rebase/<site>`), and treats `<site>_test` as a bare-metal site's test twin and `<site>-le-ssl.conf` as its certbot vhost only when no site of that name exists; a `<site>_test` with a vhost of its own is the twin only when that vhost serves `test.<the site's domain>`. On bare metal it holds the host converger's lock for the whole removal and, before it deletes the tree, runs each plugin's declared host remover (`host_remover` in `plugin.json`, every plugin on disk, through the host runner's `--remove-site` mode under that lock) so what a plugin put on the machine for the site (a Postfix lookup role and its maps, DKIM keys, a gateway entry) goes with it, naming a plugin that left machine state behind in its verdict; it drops the site's databases with the password from the site's own config (never a prompt), removes the host converger when it ran for the site, and checks the databases gone before it says `DECOMMISSION_VERIFIED`. Behind a container's proxy (its container found, or its vhost a `ProxyPass` to 127.0.0.1, as on a re-run after the container went) it drops no host database and takes no test twin. Docker installed but not answering, or not on the script's PATH while its socket or service is there, refuses before anything is removed, and stopping mid-run fails the verdict. Only plain files are cleared as marks, so a quiet bare-metal site's `held/` folder (`_site_state.sh`) is left alone. `build_decommission_node` refuses a container that another live site row on the same host, or on no recorded host, names (compared without case or spaces), since a row's container name is editable. Dispatch marks the victim quiet (`mgn_agent_quiet_time`) so its agent dying with the container reads as a deliberate silence.

**The old machine of a switch-over is removed on the host's proof instead.** After a switch-over the domain points at the new server, so the old container's Backups page cannot be reached to approve anything. For a row in state `retired`, `build_decommission_node` sends `decommission_moved_site` to the host instead, with the same one parameter and the same script. Two things have to hold there, and the host asks both again just before the teardown.

*The host has held it stopped for 14 days.* A switch-over leaves the old container held stopped on its host (`hold_container`, recorded in `/etc/joinery/sites/{site}/held`, whose time is the hold's start). The host counts from the later of that time and the moment the engine says the container last stopped, so a container started in between starts the count again. It refuses a container that is running, a date ahead of its clock, and a container whose last start the engine dates after its last stop: that run ended with the machine's power, and when is not known. This management node can hold any site container but cannot backdate a hold, so what it can bring about alone is a site that stands stopped, in view, for two weeks before anything of it is removed. The host's answer to `moved_site_check` says since when it holds the container (`held_since`, kept on that job's result): `MovedSiteCheck::hold_refusal()` refuses the press before then and names the day (`JobCommandBuilder::MOVED_SITE_MIN_DAYS`), and so does the line beside the site. That takes a host agent from 1.156.19 (`JobCommandBuilder::MOVED_SITE_HELD_MIN_AGENT_VERSION`).

*The domain left it.* `moved_site_check` asks this of a container that still runs as well, so the page can say where the domain goes before it is stopped. There the host writes a one-time token into the container's `public_html/sm-ssl-probe.txt` with `docker cp`, which runs nothing inside the container. It checks that the container serves the token on its own port. Then it fetches each name its own vhost proxies to the container (the `ServerName` and any `ServerAlias`) over https, with the certificate checked, no redirect followed and a fresh query string. The token coming back refuses: the domain still reaches this site. No answer, a certificate error or a 5xx refuses too, because unreachable is not moved. So does an answer without Joinery's `X-Joinery` header, which `serve.php` sets on every answer it routes (the probe view's 404 included): a CDN edge's challenge page or its cached copy of a live site, or a parking page, is not another Joinery server. An answer below 500 with the header means another Joinery server holds the name; an edge passes the header through on a real answer, so a site that moved behind a CDN still proves. An alias that does not resolve at all passes; the `ServerName` must answer. The token file is emptied either way. A container held stopped can serve no token. For that one, and so for every removal, the host instead asks each name the same way and needs an answer below 500 with Joinery's header, and none of the name's addresses may be one of the host's own (compared as addresses, IPv4 and IPv6): nothing on the host but its own proxy can answer for those names, and that proxy answers 503 for a stopped container or a suspended site. The hold is no evidence the site moved, since this management node can hold any site container; it only says the container cannot answer. The address rule reads the host's interfaces, so on a host whose public address its provider NATs to it, the header and the proxy's 503 carry the proof alone. A copy onto the same host never passes it (its names resolve to the host), and its old container is removed with the site's own approval. The proof runs on the host, never here, so this management node alone still cannot destroy a site: it only chooses the word. Because the host's proof passes for any other server answering (a parking page included), `build_decommission_node` also requires this management node's own proof that the domain reaches the site's **new** server, from the last ten minutes (`MovedSiteCheck::new_server_refusal`). That proof can refuse a removal but never allow one the host's proof refuses. The victim needs the routing-probe route (`ProvisionPendingSsl::PROBE_MIN_CORE_VERSION`) rather than the approval panel.

**A held Starter site is removed on the host's own hold.** A sold Starter site whose payment failed is held stopped at the end of its grace (`hold_container`), and its backups are pruned at the end of its keep-period. The prune marks it ready to remove (`htr_remove_ready_time`; a site never backed up here has no storage space and ends its keep-period with nothing to empty) and raises `hosted.removal_ready` once. Its node page then says **Ready to remove**, and Permanently Delete Site, at level 10 only, sends `decommission_held_site` (agent 1.123.0) to the host, with the same one parameter and the same script. The host refuses unless its own hold on the container (`/etc/joinery/sites/{site}/held`, whose time is the hold's start: a second stop keeps it) is at least 55 days old and not dated ahead, and the engine says the container is not running; it checks both again just before the teardown. This management node can hold any container but cannot backdate a hold, so it still cannot destroy a site on its own. The stopped site renders no approval, so no core release is required of it. The node page and `hosted.removal_ready` name the day the host accepts it (`JobCommandBuilder::held_removal_accepted_date()`), which comes after the prune only when the backup storage days exceed the grace days by less than 55. When the host's answer verifies the site gone, `HostedHeldRemoval::finish()` cancels its hosting subscription if no one has (a failed payment leaves it past_due or unpaid, so a buyer who fixes their card later would be charged), on the order's own side, test or live; closes its SMTP2GO subaccount; and closes its open suspension, so Unsuspend is refused. A step that fails is named in the job's notes for a person; the node's soft delete then removes the provision and its trial, parks a domain bought for it, frees its place on the host, and lets the relay reconcile release its slot. A payment that arrives before the removal clears the mark (`HostedTrialSignals`), and bringing the site back is a manual step.

**The page shows where the old machine's domain goes.** Beside the site on the overview of a `retired` container row, `MovedSiteCheck` shows two answers together. The host's: the domain left this container, still reaches it, could not be told, or the container is gone. It is the same proof, run as `moved_site_check` (agent 1.56.0), which reports its verdict instead of refusing and removes nothing; `process_moved_site_check` folds it onto the row's `mgn_moved_check_state`, `mgn_moved_check_detail` and `mgn_moved_check_time`. This management node's: whether the domain reaches the new server (the row named by `mgn_copy_of_node_id`). A `moved_site_reach` job places a one-time token on the new server through its agent (`ssl_probe_place`); `process_moved_site_reach` fetches `https://<domain>/sm-ssl-probe.txt` (certificate checked, no redirect, fresh query string), records `reached`, `elsewhere`, `unsure` or `failed` on `mgn_moved_reach_state`, `mgn_moved_reach_detail` and `mgn_moved_reach_time`, and files `moved_site_reach_clear` to empty the file. The site reads **Moved** only when the domain left the container and the token came back; left-but-not-reaching reads amber with what the domain answered. The page shows the stored answer at once. When it is older than ten minutes, the page asks again through the `moved_site_check` API action and polls until the host answers; **Check again** asks at once. A host check refuses while a removal is open on the host, because both write the same probe file. A verified removal records the container gone (`absent`), which is never asked again. A DNS lookup cannot answer this: a proxied domain resolves to the proxy for the old server and the new one alike.

`build_decommission_node` routes or refuses, each refusal naming the operator's next step: a relay goes through the relay flow; a **bare-metal node is a whole machine** — delete the instance at the provider, then delete the node record; an unpaired host says "pair the host's agent"; a victim below the core release that carries the approval panel (`DECOMMISSION_PANEL_MIN_CORE_VERSION`) says upgrade it first; a victim with pending or running jobs says finish or cancel them. There is no unattended path to destroying a site — a victim that cannot render its own approval does not take this path.

## Incidents

An **incident** is one condition on one node that needs a person, from the moment it starts until it is over. Every incident carries two answers, kept apart:

- **Is the condition still there?** Its source says: *happening now* or *cleared* (`inc_status`, `open` or `closed`). Nothing a person does changes it. A source is the node's agent (a recipe that gave up opens a case, see *The case* under the agent channel, and the node closes it when its check passes) or this management node's own detectors (below).
- **What is being done about it?** A person says: **new**, **snoozed** until a time, **resolved** or **ignored** (`inc_triage`). A new incident starts new, and **Reopen** sets it back to new. A snooze that has ended reads as new again (derived on read: a page view never writes). Ignore covers that incident only; the next time the condition happens is a new incident.

**A fix awaiting its proof.** Resolved while the condition is still happening is someone saying it is fixed before the source has seen it clear (`IncidentRecord::awaiting_proof()`). It reads as *Resolved, waiting for it to clear* and is off the needs-you list. When the condition clears it is simply resolved. If it is still happening a day after it was resolved (`IncidentReconciler::PROOF_WINDOW`), the reconciler sets it back to new, writes *Still happening 24 hours after it was resolved* on its timeline and tells the superadmins again. A fix whose proof takes longer than a day is a snooze instead. A fix to code that only a future event can prove (the incident already over) is not an incident's business: it is a live check on the release.

An incident **needs you** when it is new, or snoozed and its time has come (`IncidentRecord::NEEDS_YOU_SQL`, one definition). Needs you holds only what is still happening: an incident that clears while it is new or snoozed is resolved on the next pass, by no person, with *It cleared before anyone looked, so nothing needs doing* on its timeline (`IncidentReconciler::settle_cleared()`, which covers an agent case the node closed too). The open signal already told the superadmins; if the condition comes back within the hour the incident reopens as new. Severity is **critical** (visitors or data at risk now) or **warning**; an agent case is a warning.

**Where a person sees it.** One line at the top of every admin page says how many incidents need you and how many are still happening. It is core's Tracking line ([Tracking](../../../docs/tracking.md)): `IncidentTracking::count()` gives it the incident sentence, shown beside whatever else waits on the site. Red when a critical one that needs you is still happening, amber when any incident needs you, absent when nothing does; it names no nodes, so it stays one line. Incidents that need you are also rows of the **Needs You** inbox. The **Incidents** menu entry carries the same count (`AdminMenuCounts`), and the node page has an Incidents card and the same count for that node.

**The pages.** The Incidents page has a view per triage (Needs you, the default, then New, Snoozed, Tracked, Waiting for proof, Resolved, Ignored, All, each with its count; every incident is in exactly one of New, Snoozed, Tracked, Waiting for proof, Resolved and Ignored), filters by node, type and still happening, and a dropdown to set several selected incidents at once. An incident's page shows its state, its **timeline** oldest first, its **evidence** (an agent case's reason, the failing checks since, what the node tried and its host at the time), the triage buttons, a snooze (4 hours, 1 day, 3 days, 1 week) and a note box.

**Following an incident to done.** `IncidentTracking` registers incidents with core's Tracking as the source `server_manager.incident`, so an incident's page offers a button for each place the site follows work (a card, where Boards is on). A followed incident's triage is **Tracked**: it is off the needs-you list, shows where it is followed, takes no triage choice (`IncidentTriage::set()` refuses, a bulk choice skips it), and its page offers **Unlink**, which makes it new. Finishing it where it is followed resolves it, by no person; still happening, it then waits for its proof like any resolve. A tracked incident that clears is resolved by `settle_cleared()` and keeps its link. One that comes back within the hour while still followed is tracked again, and a line is added where it is followed in place of the reopen signal. A release that names it adds a timeline line and leaves the triage: the node has the fix only once it upgrades.

**A release tells the cards it shipped.** Every logged release carries its signed statement in the tree, and the statement's `published_at` is the moment its publish fixed the commits it was built from (`publish_upgrade.php` takes it before `publish_require_committed()`, which refuses a checkout the public remote is ahead of): every commit public by then is in the release. The hourly **Tell Released Cards** task (`ReleasedCards::deliver()`) reads the release the site runs (`ReleaseProvenance::running()`), on any site: one that published it, passed it on or only installed it. When its version is newer than the last one told (`server_manager_release_told_version`), it calls core's `Tracking::release_finished()` with the version and `published_at`. The tracker answers which things it held finished by then, and each hears `Tracking::released()`: the card moves to its board's Released list and whatever it follows hears the version: a followed incident gets a timeline line, a followed fault is resolved as fixed in that version. A release records no card and no commit names one; where the card sits is the record. The first release a site sees is only remembered, and a site that skips releases tells the version it lands on. The publishing box's clock and the board's site's clock are compared, so both keep time by NTP. The tracker told is the setting `server_manager_release_tracker` (`boards.card`; empty tells nobody). Tests: `released_cards`.

**The record.** Incidents live in `inc_incident_records` (`IncidentRecord`): the source's columns, plus `inc_title` (the plane's own words, `IncidentTitles`), `inc_severity`, `inc_triage`, `inc_triage_time`, `inc_triage_usr_user_id`, `inc_snooze_until` and `inc_detail` (what a source other than the agent saw). What happened is in `ine_incident_events` (`IncidentEvent`): `opened`, `cleared`, `reopened` (from the source), `triage` and `note` (from a person, with who; a `triage` with no person is the reconciler's: `unproven` in its data sends an unproven fix back to new, `settled` resolves an incident that cleared before anyone looked), and `analysis`. An event records a change, never a tick: an agent case's repeated failing checks stay folded on the incident.

**This management node's own sources.** Besides the agent's cases, conditions this management node detects itself become incidents. Each is a class in `includes/incident_sources/` that implements `IncidentSource` (being in the folder is what makes it a source), named `plane:<name>`, that answers from what is already stored on the node's row and never probes. A source answers a title, a severity and its evidence; one whose condition is made of separate things (each fix a fork lacks) also answers their names as `parts`. The sources:

| Source | Holds when | Severity |
|---|---|---|
| `plane:site_down` | uptime monitoring stored `down`: two failing probes in a row, the second two minutes after the first whatever the node's interval (`RunNodeUptimeChecks::CONFIRM_SECONDS`). For its first 15 minutes down the site is probed every pass (`DOWN_RECHECK_SECONDS`), so the incident clears within a minute of the site answering. Evidence: the site, the check, when it went down, what the check saw. Not while the data root the site lives on (its own machine's, or for a site container its host's) was stopped by hand: that is `plane:data_root_stopped` | critical |
| `plane:data_root_locked` | uptime monitoring stored `locked`: the machine answers 503 with `X-Joinery-Locked`, its encrypted data root waiting for its key; evidence: when, and where to unlock it (this node's page where this management node holds its key, else the machine's own page). Not while the data root was stopped by hand | critical |
| `plane:data_root_stopped` | the machine's latest host report, under six hours old, says its data root was stopped by hand (`data_root_stopped`, `joinery_data_root.sh stop`); evidence: when, the services stopped with it, and how to start it. On the machine only; its sites and site containers raise no `site_down` or `data_root_locked` meanwhile (`IncidentSourceDataRootStopped::stopped_for()`). A site that stops answering, or reads as locked, after its machine's last report has the machine asked for one every two minutes, for ten minutes at most (`report_wanted()`, `HOLD_SECONDS`, the uptime task's short window), and those two alarms wait for it as long, but only while the machine's agent is checking in (`agent_answering()`: a check-in within two minutes, `AGENT_HEARD_SECONDS`). A stop by hand leaves the agent running, so a machine that is silent as well as down raises them at once | warning |
| `plane:two_layers` | a machine's data sits under two layers of encryption: its data root is encrypted by us and its provider's own disk encryption is on (`DataRootLayers`, from its host report and the provider's layer recorded on its provision). Not on a management node, which never copies itself and keeps both until it is replaced (`DataRootLayers::may_keep_provider_layer()`), nor a container (its layers are its host's); its fix is a copy onto a new server born with one layer | warning |
| `plane:security_fix_pending` | a security fix has waited past its time on a machine, by its hourly check (`host_report`'s `security_pending`, each fix with when it was first seen): a critical one (PHP, Apache, OpenSSL, PostgreSQL; not the kernel, whose reboot is a person's choice) still waiting at the next hourly look (40 minutes or more after it was first seen; the timer spreads over 15), which the check's at-once install should have taken (critical); any other a day after, which the nightly updates should have taken (warning); each wait measured to the machine's last look (`checked_at`), not to when the plane reads the report; or no check passed in three hours while the hourly check is on (warning); or the package lists have not all been refreshed for three hours (warning): the check then reads old lists, and a newer fix does not show. One failed refresh is no incident. The one about the check is not raised on the publishing site while its report is held until the next publish (`mgn_script_trust` is `unpublished_file`) and the held report showed a pass within three hours of when it was made (`held_report()`): the report stopped, not the check. Evidence: the fixes and since when, and the at-once install's last outcome | critical / warning |
| `plane:old_code_serving` | a node still serves code an update replaced: a php-fpm on a replaced binary (`check_status`'s `php`) ten minutes after its package was installed, or `needrestart` naming PHP-FPM, Apache, PostgreSQL or Postfix ten minutes after the automatic updates last ran | critical |
| `plane:reboot_not_back` | a machine this plane asked to reboot (the Reboot When Quiet task or the **Reboot** button) has not come back: its `reboot_machine` job completed ten minutes ago and no host report since carries a new boot id. Says whether the reboot was automatic and why. While one is open the task reboots nothing else. Clears when a report shows the machine running again | critical |
| `plane:copy_holds_updates` | a site has had a copy for three days or more (`IncidentSourceCopyHoldsUpdates::WAIT_DAYS`), in any state: dormant, stopped, or switched over and not kept. A site with a copy takes no release (a rollout waits for it or passes it over, and an update by hand is refused), so one left unfinished falls behind every release. Evidence: the copy's state, when it started, the release the site runs and whether a newer one is published. Clears when the switch-over is kept or the copy is discarded | warning |
| `plane:docker_series` | the node's last host report says Docker has a newer release series out than the one the host runs (`security_pending.docker_series`, from the hourly `security_check.sh`). A Docker host's automatic updates take Docker's fixes every night, with `live-restore` on so the sites' containers keep running while Docker restarts (their published ports pause for a few seconds), but only within the installed series (`/etc/apt/preferences.d/joinery-docker-series.pref`, written by host housekeeping), since Docker keeps its containers across a restart only between versions of one series. Names both series and the move: in a quiet hour, the sites stopped, the newest version installed, the sites started; host housekeeping then pins the new series. containerd and runc are not pinned. Clears when a report shows no newer series | warning |
| `plane:fork_security` | a site runs a local fork, in use, that lacks a security fix its original has. The site works this out hourly and records it with its plugin checks (`plugin_checks.fork_security`, see the Plugin Developer Guide); the source reads the record off the node's row through `ForkSecurity::normalize()` and works nothing out about packages. A warning: the mark does not say how serious a fix is. The evidence names each fork, its copy's version and each fix with its line and since when, then what the report left out, when it was reported, the site's upgrade source where the node said one (the site compares with its own source, which is not always this management node), and what ends it. Each fix is a part. Not raised on this management node's own node, whose forks the site's own Needs You tells, nor for a site that does not say (one whose Joinery records no such section). Clears when the site reports none, saying so, or stops saying, with words that do not say fixed |
| `plane:dns_server` | a DNS server's last answer (`/health`, read by the uptime check into the node's row, `NodeHealthProbe::last_said()`) says an update was put back or a package refused, at once, and once more when the update was put back a second time, after which it is not tried again; an update has waited, not been ready, or found nobody to ask for three days; its updater has not looked for three days; it blocks from a list not downloaded for three days; or a site it filters for has not answered it for an hour. Each is a part of the one incident. An update put back names load as a possible cause beside the program. Nothing for a held server, nor for one that waits because the other server put the package back (that one's incident says it). The node's **Service** box shows the programs it runs and its last look | warning; critical when a program was put back and the old one does not serve either |
| `plane:recovery_key_changed` | a site's backup recovery key is not the one root recorded for it on its machine, or root's record cannot be read, in two status checks at least 30 minutes apart (`check_status`'s `recovery_key`; since when: `recovery_key_wrong_since` in the stored status). Every restore and copy approval is sealed to root's record, so none can be approved meanwhile. Evidence: both fingerprints, since when, and what to do whether or not somebody here changed it. Clears when a check says they agree | warning; critical when the record cannot be read |
| `plane:parser_jail` | the node's last host report says a run through the parser jail was refused (`host_report`'s `parser_jail`: one harmless run, `joinery-jail --timeout=5 -- /usr/bin/id -u`, wherever the launcher is installed: a site's own machine, and inside a site container, where the site's own agent takes the report; a site container host's own report says `none`, since it never runs a command in a site's container). Where the launcher refuses, every upload is saved but the work on it fails (image sizes, the file-type check, a document's text, PDFs) while pages still load. Names the launcher's own reason, and where that is the kernel's Landlock version, names the kernel the jail needs (Linux 6.12 or later, which Ubuntu 26.04 ships): a machine that boots its own kernel is upgraded to Ubuntu 26.04; one that already runs Ubuntu 26.04 is a container on another machine's kernel (a site container on its host, an LXC guest), and that host is what is upgraded. Then the sizes of images uploaded meanwhile are made. Clears when a report says a run went through | critical |
| `plane:connection_table` | the machine's connection table, as its last host report reads it, is 80% full or more, or the kernel logged "table full, dropping packet" in the last day. A full table drops every new connection in and out while CPU and memory look normal. The host converger grows the table every minute once it is 90% full, up to a size its memory allows, and an idle open connection is forgotten after 6 hours. Also a warning when the report shows the machine not holding those settings (an idle connection kept longer than 6 hours, or loose pickup off); a report from a machine's first 10 minutes after a boot is not judged for them, since a boot resets the table and the converger's next tick holds it again. Clears when a report shows it below 80% with no drop in the last day and its settings held | critical from 95% full, else warning |
| `plane:fix_ahead_of_ubuntu` | this node only, and only where the automatic runner issues the package fix channel (a site that mirrors or takes it passes on what that box builds): our own build of a security fix Ubuntu has not shipped on 26.04 failed, or its rollout did. The fixes are the critical and high ones the **Watch Upstream Security Fixes** task finds (Ubuntu's tracker, rated by the project's own advisory, NVD, and Ubuntu past triage; see *Package fixes ahead of Ubuntu* in `docs/deploy_and_upgrade.md`); the outcome is the automatic package fix runner's record. Raised when a fix's build stopped for a person (one that could only be built without a fix the servers' build has is such a stop: the Fleet Security page asks which it is to be); when its build was pulled back from the test servers and no build of the package is offered since; when the runner found it already in the upstream release Ubuntu's build is on while a machine that reported in the last day read Ubuntu's newer build and kept an older build of ours for that package; or when a fix is not tried and the runner has finished no run in twelve hours (`IncidentSourceFixAheadOfUbuntu::STALLED_SECONDS`). A fix found, being built, built and on its way out, waiting for upstream's release, or not rated yet raises nothing: the runner's email tells of it, once (`package_fix.news`), and the Fleet Security page shows where it is. Evidence, in plain words: what it is, one line per package with its counts, what failed for each fix, and each CVE with its rating and who gave it, upstream's fixed releases and Ubuntu's status. Each failed fix is one of its parts, so one that fails later puts an ignored or snoozed incident back to New. Quiet: it emails nobody. Also a warning when Ubuntu's tracker for a package, or a project's own advisories, went unread for six hours. Clears when the build is on its way again, Ubuntu's tracker shows each released, the package fix channel carries it, or every machine has handed the older build back | critical / warning |
| `plane:fix_list_malformed` | this node only, and only where the automatic runner issues the package fix channel: the stored list of security holes to build fixes for held an entry with a package name or CVE number of no shape the **Watch Upstream Security Fixes** task writes, so something else wrote to the site's settings. The runner works only on packages of ours (the watched ones, those in the release's `fixes/ACTIVE`, and those its own record holds a build of) and passes every other entry over; it records such an entry in its own record, which the source reads. Clears a day after the last one | critical |
| `plane:package_fix_ubuntu_newer` | this node only, and only where the recipes are kept (never on a site that passes its upstream's fixes on): Ubuntu has shipped a newer build of a source a package fix of ours covers. Says to retire the recipe (every CVE it carries is in Ubuntu's build: the tracker shows each released, or machines read the build, handed the fix back, and none holds) or rebuild it on Ubuntu's build (some are missing, by the tracker with no machine handed back, or by a machine that read Ubuntu's changelog and source). A build the automatic runner made that is to be retired raises nothing: the runner retires it once every machine reporting it has handed it back. The detail says what happened, whether a server is exposed, and what to do | warning |
| `plane:never_do` | the never-do check's alarm holds something on the machine (see **The never-do check**): a setuid-root program no package installed, a packaged setuid or setgid program whose bytes changed, an extra uid-0 account, or a library no package installed in `/etc/ld.so.preload`, seen in two checks in a row. Its review list raises nothing. Clears only when a person presses **Mark safe** | critical |
| `plane:agent_left_unasked` | a machine's agent ended its link to this management node from its own side (`joinery-agent leave`, signed by the machine's key) and no move or handover asked from here preceded it. The goodbye says where the agent is going (`moved_to`: the management node a finished move joined, empty for a plain leave). `AgentChannelEndpoint::recordLeave()` marks the node at the goodbye (`mgn_agent_left_unasked`) unless a `move_to_plane` job completed since the agent was paired and the goodbye names that job's address; a move job completes when the join is filed and the agent stays until the other side decides, so the job alone does not make a later leave that move. An agent older than 1.154.0 says nothing and is judged by the job alone. It clears only when a person presses **It was me** on the incident page (`agent_left_accept`, level 10, recorded with their name in the incident's history and in the error log as `[AGENT_LEFT_ACCEPTED]`), when the agent joins again, or when the node is removed; Resolve alone does not clear it, and neither does disabling the node, which the reconciler still asks about this one source while the mark stands. Each goodbye is its own incident, and it is asked about a node whose agent has left. On a server its owner added to their account (`JoinedServers::is_owner_added()`) it is a warning that names the Disconnect button on the server's own Management Node page as the likely cause, the answer is **Its owner disconnected it**. A customer or owner stopping our management of their server from their own account (`InstanceTransferFinish::let_go_node()`) answers for a goodbye on any machine | critical; warning on a server its owner added |
| `plane:cloud_account_key` | the key of the cloud account an encrypted machine is in, which this management node reads the machine's activity log with before it opens it, does not work, has never been checked, or expires within a week; raised on each machine it covers | critical; warning when it only expires within a week |
| `plane:backup_failed` | the last backup this management node ran of the node failed | critical |
| `plane:backups_stopped` | backups from here are not happening (the Fleet Backups task paused or off here, no verified recovery key after a node's first two days, never, not landing, overdue) | critical |
| `plane:backup_unverified` | a backup was taken but is not proven whole (suspiciously small, incomplete in storage, verification failed, stale or never done) | warning |
| `plane:customer_backups` | this node only: a customer of backup storage has had no run finish here, or no run it reported verified, for longer than the backup schedule its site reports allows (`IncidentSourceCustomerBackups`, the rule a site's Backups page applies to itself; a site that has not said its schedule is judged as daily), or pays for it and has had no run at all for three days, nine on a weekly schedule (`JoineryServices::paidWithoutBackup()`; not a site that says it has no recovery key, whose owner is reminded, or keeps its backups elsewhere); one incident names every such customer | warning |
| `plane:unseal_daemon` | the node's unseal daemon is not holding its vault keys as it should, from the one-word `unseal_daemon` field the agent reports on every poll (agent 1.112.0+, `mgn_agent_unseal_daemon`, `IncidentSourceUnsealDaemon`): `held` (the sentinel's hold is on and no Private vault opens there) is critical; `down` (not running, with no start or stop in the last minute or three crashes in the last ten), `previous` (running the previous build because this release's did not stay up) and `unlocked` (running without locked memory) are warnings. `absent` (the installer has not reached the node; its vault keeps keys in the pool), `running` and `restarting` hold nothing open | warning; critical when held |
| `plane:agent_not_admitted` | a site this plane built whose agent was never let in: its install ended fifteen minutes ago and no agent has paired. The buyer's page says Ready, but nothing reaches the site (`IncidentSourceAgentNotAdmitted`) | when the site's agent pairs |
| `plane:buyer_mail_failed` | an email about a site failed for good, within fourteen days (`IncidentSourceBuyerMailFailed`): a buyer notice (`HostingBuyerNotices`, send-once on the outbox) that failed for good and is not sent yet, though its next pass revives it and newer emails go (the outbox row keeps `equ_given_up_time` until it is sent); otherwise the newest other email about the site, or to its buyer naming the site (the ready email) | when that notice is sent, or withdrawn because its state passed; for another email, when a later one is sent |
| `plane:site_no_relay_slot` | a built site whose plan brings a relay slot, handed the fleet's settings, has no active slot twenty minutes after its install; the detail says whether every shard is full (`IncidentSourceSiteNoRelaySlot`) | when the site has its slot |
| `plane:site_build_failed` | one or more ordered sites are stopped on a failed build (`cvp_status` failed, still on the board). Raised on this management node's own node, since a failed build often has no node; the detail names each site with the reason it stopped on (`IncidentSourceSiteBuildFailed`) | when each was retried or removed |
| `plane:failed_units` | the latest host report names failed systemd units | warning |
| `plane:mail_gateway` | a site on the node has mail apps on and the latest host report's `mail_gateway` shows the gateway not running, not greeting on 993 or 465 for that site, restarted three or more times and up under an hour, or a site's certificate under 14 days; a gateway unit systemd has given up on is `plane:failed_units`' alone | critical when mail programs cannot connect or a certificate is under seven days; warning otherwise |
| `plane:site_code_unverified` | the latest host report shows a site whose `code_check` failed: its code is not what was shipped (each package named in plain words: a file changed, added or missing, not built by Joinery, signed by a key the host does not trust, not in the public log, or a release manifest of another release than the code — `wrong_release`, which a container recreated from an image built on an older release shows, and which an upgrade realigns); or, on a host whose `host_restrictions` refuse unsigned code (or cannot be read), a running site whose check is missing, unreadable or more than two days old. One incident per node, naming every site. It reports only: nothing is turned off (specs/host_restrictions.md D8) | critical for a failed check; warning for a site whose only failure is `wrong_release`, and for a site not checked |
| `plane:certificate` | the served certificate has a problem (`mgn_cert_problem`, see *Certificate monitoring*) | warning; critical under seven days |
| `plane:ssl_not_issued` | a node this plane is getting its certificate (`mgn_ssl_state` pending) finished its newest certificate attempt on something only a person can change: a file to put on the node, an edge set to Full (strict), a broken Apache config, no retry timer (`SslProvisionOutcome::needs_operator()`, read through `ProvisionPendingSsl::waiting_on_someone()`, `IncidentSourceSslNotIssued`). A domain still at Cloudflare is a wait on its owner, not this | warning |
| `plane:agent_silent` | a paired agent has not checked in for two hours, and its owner did not switch it off | critical |
| `plane:unmanageable` | the agent cannot verify the scripts it would run as root (`mgn_script_trust`) | critical |
| `plane:agent_update_refused` | the agent refused the agent update on offer (`mgn_agent_update_state`): not in the public log (`unlogged`), failed its checksum or signature (`verify_failed`), or did not start or keep running here (`version_rejected`); or the agent has not managed to take an update for a day (`fetch_failed` or `update_pending`, since `mgn_agent_update_since`); it clears when the agent accepts a later release, or is up to date | critical; warning for a version that did not run here and for the day without an update |
| `plane:monitoring_broken` | uptime monitoring cannot conclude (misconfigured or stale; `NodeMonitorHealth::evaluate()`). A site built on its buyer's own domain that waits for their address record (no certificate yet, the name not pointing at it) is pending, not broken | warning |
| `plane:machine_transfer` | the cloud machine the node speaks for has passed its month's transfer allowance, sent more than three times its daily share in a day, or is on pace past one and a half times its allowance (see *Each machine's transfer*) | critical once the allowance is passed; warning otherwise |
| `plane:release_log` | this node only, where it publishes releases: the next release cannot be logged on Sigstore's public log — a future log whose key nodes do not hold yet (not published by Sigstore, not pinned in `release_keys/log/`, or pinned and not yet shipped by a logged release), or any other reason a publish would be refused (from the **Watch Release Log** task; see *A release is a commit* in `docs/deploy_and_upgrade.md`) | warning; critical inside 30 days of the changeover, and for any other refusal |
| `plane:release_log_blind` | this node only, where it publishes releases: the release-log watch cannot conclude (Sigstore unreachable or unreadable, no conclusion for three days, task missing or off) | warning; critical after two weeks |
| `plane:agent_bundle_refused` | a siteless machine's agent refused the support bundle on offer (`mgn_agent_bundle_state`): its release statement in the public log does not record it (`unlogged`), or it failed its signature or file check (`verify_failed`); it clears when the agent installs a later bundle | critical |
| `plane:release_log_entry` | this node only, where it publishes releases: the public log holds an entry under one of our release statement keys that the release ledger does not account for, or a log key a logged release installed is not the one Sigstore's trusted root lists for that log (from the **Tail Release Log** task; see *Reading the log for entries under our key* in `docs/deploy_and_upgrade.md`) | critical |
| `plane:release_log_tail_blind` | this node only, where it publishes releases: a log nodes trust has not been read up to date for a day, installed log keys not checked against Sigstore's trusted root for three days, or the Tail Release Log task is missing or off | warning; critical after a week |

The three backup sources are three views of one backup judgement (`IncidentBackupVerdict` over `NodeMonitorHealth::fleet_backup_health()`), so the incidents and the node's Backups tab cannot disagree. A failing recipe check is not a source: it is the step before a case, and the node page's Agent box shows it. The **Reconcile Incidents** task (`IncidentReconciler`, every tick, one advisory lock) asks every source about every operational, enabled node: a condition that starts opens an incident, or reopens the newest of its source if that cleared within the hour (new again unless it was ignored); one still holding has its title, severity and evidence refreshed with no event, unless it rose from warning to critical; one that is gone clears with an event. An active incident on a node that is removed, disabled or in an install state (a site held stopped among them) is cleared, saying the node is no longer watched, and nothing opens on such a node. Disabling a node is a person saying this plane no longer looks after it; several sources read columns that froze when its agent went, so watching it would reopen the same incidents every tick. A node whose agent moved away (`ManagedNode::agent_moved_away()`) is asked only the sources whose answer needs no fresh report from its agent (`IncidentSourceWithoutAgent`): what is measured from outside (site down, certificate, data root locked, the uptime check's own health), this management node's own records and conditions (the release log sources, a buyer's email, a machine transfer, a cloud account's key, a relay slot, a failed site build, the package fix sources, test cloud cleanup, customer backups), and `plane:never_do`, which only a person clears: a goodbye is signed by the machine's own key, so it must never clear that alarm. What its agent reported stopped the day it left, so an incident of any other source there is cleared, saying its agent moved. `tests/incident_reconciler_test.php` lists the sources that still apply. Deleting a node permanently deletes its incidents with their timelines, and waits for a running pass (it takes the same lock), so a pass never opens an incident on a node being deleted under it; each full pass also deletes any incident whose node row is gone, as a node deleted outside its model leaves behind.

**Telling people.** An incident that opens or reopens, an open warning that becomes critical, or a fix sent back to new for want of proof, dispatches one signal, never one per tick: `incident.opened` for a warning, `incident.opened_critical` for a critical one, addressed to every superadmin. Notify puts it on each one's bell; email is on by default for critical and off for warning, and each superadmin can change either on the notification preferences page. An incident already called critical within the day is not called critical again when it falls back to a warning and rises, so one that moves back and forth sends one notice, not one per pass. An ignored incident that reopens or becomes critical tells nobody.

**Something new in an open incident.** One incident a node and source can stay open for months, and what a person decided about it was decided about what it held then. The incident keeps the parts its people were told of (`inc_parts`), and a part in a verdict that it does not hold is news (`IncidentReconciler::grew()`): a timeline line naming it; a note on the card where the incident is followed; otherwise the superadmins are told, and an incident someone ignored, snoozed or resolved goes back to New first. A part is news once: the incident keeps a part that went away, and never drops one the verdict still names. An incident that comes back within the hour with a new part is told once, as coming back, unless it was ignored. A source that gives no parts is refreshed in silence as above.

**A node's alerts.** Whether a node's incidents tell anyone is the node's **Alerts** setting in Connection Settings (`mgn_alerts`, `ManagedNode::sends_alerts()`): **Automatic** (empty) is off for a box hosted in our test cloud account and on for every other node; **On** and **Off** say so for that node alone. A node whose alerts are off still opens, refreshes and clears its incidents, which wait in the inbox and count in the header line as any other; it dispatches no signal, so nobody gets a bell, an email or a push. Test cloud boxes are made and removed by the dozen, and nearly every one starts with a condition nobody means to fix (no verified recovery key), so they are quiet unless someone turns a box's alerts on to watch it.

**Analysis.** Where the Joinery AI plugin is active, an incident's page has **Analyze**: a model reads the incident (title, timeline, the source's evidence) and the node's facts (release, agent version and recipes, uptime, host report, recent jobs) and says what it thinks is wrong. Pressing it records an `analysis` event marked running and starts a CLI worker (`cli/analyze_incident.php`, `IncidentAnalyst::run`); the page shows it running and refreshes until it is done. The model may ask the node for evidence with one tool, `observe`, from a fixed menu of the agent's read-only words (`host_report`, `disk_usage`, `unit_journal`, `site_log`, `check_status`), at most three requests within ten minutes. Each is an ordinary job built by `JobCommandBuilder` with its own checks (the owner's log-access switch, the compiled unit and log lists), redacted on the node. Anything else is refused and recorded. It answers with `conclude`: the likely cause in plain words, how sure it is (low, medium, high), the evidence it used, and one next step from a closed list (restart a service, run a backup, read a log, run a status check, a person needs to look), stored on the event and shown escaped. It never acts. The model comes from joinery_ai's resolver (purpose `incident_analysis`, the site's selection policy, local first, tools required, the person's private-content consent as the trust floor), under joinery_ai's monthly token ceiling, and its cost-bearing tokens count toward that ceiling (`IncidentAnalyst::usage_since`, registered with `CostGuard`). Node text reaches the model inside joinery_ai's untrusted envelope. An analysis whose worker died stops counting as running after fifteen minutes.

**Writes.** Every triage change and note goes through `IncidentTriage`: the pages post to themselves with the admin CSRF token, at 8, and the `incident_triage` API action (`/api/v1`, 8, not callable by the AI agent) takes the same `do` values (`resolved`, `ignored`, `new`, `snooze_4`, `snooze_24`, `snooze_72`, `snooze_168`) and notes. Setting the triage an incident already has records nothing. Everything a node or a note said is escaped where it is shown (`IncidentViews`), and nothing it said becomes a link.

### Each machine's transfer

A cloud provider adds every machine's outbound allowance to one account pool, so the pool alone hides one machine running far past its own share. **Watch Machine Transfer** (daily, `MachineTransferWatch`) reads every account this management node holds a credential for (`HeldCloudAccounts::drivers()`: each of ours, and each connected customer account through `ProvisionCustomerCloud::account_driver()`), lists its machines (`CloudMachineTransfer::listInstances()`), and matches them to nodes by address: the node's host (resolved when it is a name), its server's host where it is a site on a shared one, and the addresses its agent reported at its newest approved join (a host name behind a proxy resolves to the proxy). A node is on one machine: where its addresses match more than one (a site that moved keeps the old machine's address on an old join), a match by host beats a match by a join's report, and of equals the newest machine wins. A connected account whose token cannot be refreshed is reported in the run's message and never marked for re-granting by this read. For each machine a node runs on it reads the provider's figure (`getInstanceTransfer()`; on Linode `GET linode/instances/{id}/transfer`, which needs only `linodes:read_only`) into one `MachineTransfer` row (`mtr_machine_transfers`): this month's bytes, the allowance (prorated for a machine created during the month), the overage, and the read before, whose difference is a day's rate. Every node on the machine points at the row (`mgn_mtr_machine_transfer_id`); a failed listing unlinks nothing. A machine no node runs on is not read. On the first two days of a month, a figure no lower than last month's last reading is taken as the provider's month not yet started again and is not recorded.

The provider's figure counts about the payload, and Linode leaves out traffic to another machine in the same data center over IPv6, in both directions.

One node speaks for each machine (`mtr_mgn_managed_node_id`): the server's own node where it has one, else the lowest-numbered site. `plane:machine_transfer` opens on that node only, naming the other nodes on the machine, so a server of twelve sites is one incident. Its conditions (`MachineTransferWatch::conditions()`), worst first:

| Condition | Holds when | Severity |
|---|---|---|
| allowance passed | this month's figure is past the allowance | critical |
| a day far above its share | over a window of at least 20 hours since the read before, more than three times the machine's daily share (the allowance over the month's days, or the days since it was created) and at least 1 GB | warning |
| on pace | at least three days into the month, the month projected from the figure so far is past one and a half times the allowance | warning |

A reading more than three days old, or from another month, raises nothing. The incident clears when the next day's rate is ordinary or the month turns. The node's Overview shows the machine's month as a Health gauge against its allowance, with when it was read and any read error.


## Reverse DNS

A node whose server this management node created has a **Reverse DNS** box on its Overview tab: what each of its addresses answers now, and **Set Reverse DNS**, which names them through the cloud account the server is in (`NodeReverseDns::set()`, action `set_reverse_dns`). A provider takes only a name that points at the address, so the hostname's A record must give the IPv4 and its AAAA the IPv6; this is checked first, and the refusal names the record to create. A server with an IPv6 chooses what to name: both addresses (the IPv6 left as it is when the name has no AAAA giving it), the IPv4 alone, or the IPv6 alone (`ADDRESSES_BOTH`, `ADDRESSES_IPV4`, `ADDRESSES_IPV6`). The one address named alone must take. After an IP swap, the IPv6 alone is how the site's name goes on the copy's IPv6 while the moved IPv4 keeps the name it brought.

## Adopting a cloud server

Reverse DNS and an IP-swap switch-over reach a node's server only through its provision record (`cvp_customer_cloud_provisions`), and creating a server is what writes one. A node that joined from another management node runs on a server this one did not create, so it has none. **Adopt cloud server** on its Overview tab (`CloudServerAdoption`, action `adopt_cloud_server`) records that server.

The panel appears in place of Reverse DNS on a node with no provision holding an instance, unless it is a container site: a shared server belongs to the server's own node. Nor on the node of a Docker host this management node made for a site: its server is on record with that site's provision while the site is live, and the host's reverse DNS, its data root's escrow (Tier 2) and its provider encryption layer read that record (`HeldCloudAccounts::host_server_record()`: the site's live provision with an instance at the host's address, not a bare-metal install). Hiding the site moves the record to the host's node. The panel names the machine the daily transfer watch matched, when it has one. On confirm, adoption asks the providers again:

- It lists the servers on every account this management node holds (`HeldCloudAccounts::drivers()`: each of ours and each connected account).
- It matches the node by address, by the same rule as *Each machine's transfer*. A match by the node's own host beats one by its join's report.
- Exactly one server at the strongest match is adopted. None, or more than one (each is named), adopts nothing. So does a server different from the one the panel showed, or a server another node's provision already records.

Adoption writes an admin-origin provision in install mode `adopted`, status `done`:

- the instance id, its IPv4 and IPv6, and its region;
- hosting mode `operator` with the account of ours it was found in, or `customer` with the connected account;
- that account's provider (`cvp_provider`), whose driver the IP swap and reverse DNS then use. An account whose provider has no driver here adopts nothing;
- the link to the node.

Nothing is installed and nothing on the server changes. An adopted server is never one somebody bought, so it is never billed, trialled or handed to a customer. Removing the node removes its provision with it.

A later join from the adopted server's address is checked with the provider like any join from a server this management node created.

## Fleet security

`/admin/server_manager/fleet_security` answers one question first: does anything need a person? `FleetSecurityView::summary()` gathers each row's issues by what they ask. The box at the top is green unless a person is needed (red) or a machine cannot be judged (amber), and says one line per fact that applies:

- How many machines have their security fixes installed, counted against the machines that can be judged. A restart still owed or a minor update due tonight is not a missing fix.
- **Needs you:** old code serving the sites, a critical fix not installed, a package fix of ours refused or not downloaded, a run left half done or stuck. Opening the machine and **Install security updates now** fixes most.
- **A fix needs a person:** a fix Ubuntu has not shipped whose automatic build could not be made (the runner's record, on the box that issues the channel). When it could be made only without a fix the servers' build already has, the row names both holes and has **Build it without the fix for CVE-...**; nothing is built until someone presses it.
- **Cannot be judged right now:** a check for fixes not passing, a host not known, a changelog not read. Usually settles within the hour.
- The machines that restart by themselves to finish installed updates (a reboot owed, background services on replaced code), with why each is still waiting folded beneath (Reboot When Quiet, below). Nothing serving the sites is among them (that is *needs you*).
- **Restart when convenient:** a machine set to never reboot by itself, or one a reboot would be refused on, with why.
- Where minor updates and a kernel fix install tonight.
- A fix in a release the project has not put out; built automatically once it is out.
- Nodes with no agent are named as not watched from here.

Below it, *Security fixes Ubuntu has not shipped yet* lists each package with a plain status (on the test servers, on every server, waiting for upstream's release, a person is needed, with why), its fixes folded; then every machine and site with a word (needs you, cannot be judged, reboot owed, finishes tonight, not seen, up to date), its issues in short words and the full reasons folded under *detail*; then **Install security updates everywhere**, offered only while some machine has updates waiting (otherwise a line says nothing is waiting), and the last time someone pressed it folded (the nightly updates are not runs of it).

Each row and its verdict (`FleetSecurityView`), red rows first:

- A machine's row comes from its host report: its operating system, the security fixes its hourly check found waiting (`security_pending`), how long its package lists have not all been refreshed when that is over two hours (amber: a newer fix may be missing from the row), what still runs replaced code (`services_needing_restart`), when automatic updates last ran, a reboot owed, and each package fix of ours ahead of Ubuntu (`package_fixes`) in words: our build installed or waiting to install, handed back to Ubuntu's build, held because Ubuntu's build lacks a CVE, Ubuntu's build already newer, or refused by apt. A machine on an Ubuntu release our fixes are not built for (`package_fixes.other_release`; every fix is built for 26.04) takes none, and the row says so in amber. One that was offered a newer package fix channel that did not verify (`package_fixes.channel_refused`, an agent older than the release keys) is red.
- A site container's row comes from its own status check (its PHP, and whether its php-fpm runs the binary installed) and from its host's report.
- Every node's own status check also names the packages a package run left half done (`dpkg_unfinished`), which nothing else reports, since a site container has no hourly check of its own. Its operating system is its host's base image, so the fixes it waits for are the ones the host's base check found (`site_refresh`).
- **Red:** old code is serving (a php-fpm on a replaced binary, or PHP-FPM, Apache, PostgreSQL or Postfix among what needrestart names, as the `plane:old_code_serving` incident counts it), or a critical fix waits (PHP, Apache, OpenSSL, PostgreSQL, or any package fix of ours), or one was left half done, or apt refused a package fix of ours.
- **Amber:** other fixes wait for the next run, a kernel fix waits for the night and then a person's reboot, a reboot has been owed over a day, no check has passed in two hours, any other service runs replaced code that only a reboot moves (the rule Reboot When Quiet acts on, below), or a package run was left half done (**Install security updates now** finishes it). Packages half done under a run that still holds its lock are its work in hand, for two hours; past that the run is shown as perhaps stuck.
- **Grey:** nothing has been reported to judge by; a node with no agent (the relay, the DNS servers) says it has none.

**Install security updates everywhere** (`FleetSecurityRunner`, a tracked `FleetSecurityRun` in `fsr_fleet_security_runs`, moved by the `AdvanceFleetSecurityRuns` task and by loading the page):

- Each machine runs its own `install_security_updates`, one at a time.
- Then each container host whose nightly refresh is on replaces its site containers once, as its **Refresh now** (`refresh_site_containers`): a fresh base when a fix waits, then each site due, down about 12 s each. The step names the containers it covers, and waits for a host report whose run began after the host was asked and has ended, asking for a report every five minutes. A run already under way when asked is waited out, and the host asked again. A run that replaced what was due, or found nothing due, passes, noting a site passed over or held; a failed check for fixes, a base that did not build, and a run that stopped on holds halt it, as does a host report ten minutes after the asking that shows none under way and none recorded since (the run ended without recording what it did, or never began), and one not seen to end within its own bounds.
- A site container whose host does not replace its containers runs its own `install_security_updates` after its host. One whose host is replacing its containers after all is left out, or skipped while its install is open: its new container carries the fix.
- A node whose updater failed stops the run, naming it. One with nothing to install, or with another package run in the way, is recorded and passed.
- A node switched off, or whose agent lacks the word, is left out by name.
- Stop takes effect between nodes.

**Reboot When Quiet** (`RebootWhenQuietRunner`, the `RebootWhenQuiet` task every cron run): a machine that owes a reboot, for an hour or more, is rebooted at the first moment nobody is busy on it.

- A machine owes a reboot (`RebootWhenQuietRunner::owed_since()`) from the earlier of two times: when its host report's `reboot_required` was set, and when a service only a reboot moves was first seen on replaced code (`services_owing_reboot()`). That is any service in `services_needing_restart` but what serves the sites (PHP-FPM, Apache, PostgreSQL, Postfix, which their updates reload) and but networkd-dispatcher and unattended-upgrades, which the hourly `security_check.sh` restarts itself; those two owe one only once listed two hours. dbus is the usual one. When each service was first seen is the management node's own record: each host report it stores carries `services_needing_restart.first_seen`, kept from the report it replaces for a service still listed (`JobResultProcessor::host_report_restart_first_seen()`).
- Fleet Security, the Overview and the task read a reboot owed by this one rule, so no page says a machine owes a reboot that the task would not take.

- Each machine, and every site container it hosts, is asked `quiet_check` at most every ten minutes; when every answer is quiet and under five minutes old, the machine gets the same `reboot_machine` job the **Reboot** button makes, its parameters marked `automatic: reboot_when_quiet`. A machine `reboot_machine` would refuse (`JobCommandBuilder::reboot_refusal()`), or whose agent is not checking in, is left alone (`RebootWhenQuietRunner::refusal()`): a job for a silent agent waits, and runs whenever the agent comes back. An ask or a reboot the task queued that no agent took is cancelled (`withdraw_untaken()`) once the agent is silent or a day has passed; a reboot a person pressed stays.
- One machine at a time across the plane: nothing starts while a reboot is awaited, for ten minutes after one came back, or while a `plane:reboot_not_back` incident is open.
- A machine never quiet reboots in the nightly window, 04:00-05:00 UTC, once it has owed a reboot a day; so does one whose agent cannot answer `quiet_check`, or that hosts a site whose agent cannot or is not checking in.
- The management node's own machine goes last: only when no other machine owes a reboot, only when quiet, never by the window.
- Each machine's switch, on its Overview beside **Reboot** (`mgn_auto_reboot`, level 10): **When quiet** (the default), **Nightly window only** (rebooted in the window whenever it owes one, never asked), **Never**. The Overview says why a machine that owes a reboot is waiting (`RebootWhenQuietRunner::waiting_words()`), and marks a reboot the task made as automatic. Fleet Security lists machines owing a reboot as rebooting by themselves, and those set to never or refused as ones to reboot by hand.

## The never-do check

Some things have no legitimate source on a machine Joinery runs. Every five minutes the uptime pass asks each machine whose agent offers it (agent 1.106.0+) for the `never_do_check` **observe primitive**. **No parameters.** The agent runs `maintenance_scripts/sysadmin_tools/never_do_check.sh` as root, verified against the signed release. It reports what it finds as it stands, and an inventory the management node compares.

What it finds:

- setuid and setgid programs no package installed, sorted into setuid-root ones, the rest (setgid, or setuid to an account other than root), and those inside a directory that holds a whole root filesystem of its own (a copied image, a build tree: an `etc/passwd` with a root line, a `usr/bin` and a shell; never a top-level directory or `/usr/local`); and packaged ones whose bytes changed since. A program at a packaged path with no recorded checksum counts as no package's. Each is a path and the first 16 hex of its sha256 (the path alone when it cannot be read). The container engines' storage and the site engine's build tree are never walked; storage an engine's own configuration names is skipped only outside the system's own trees (`/usr`, `/etc`, the top-level directories), and those configuration files are in the startup list. The parser jail's launcher counts as ours only while its bytes match the prebuilt jail binary a signed site tree on the machine ships.
- accounts other than root with uid 0
- a kernel tainted by a forced, out-of-tree or unsigned module
- programs running from `/tmp`, `/var/tmp`, `/dev/shm` or from memory, or an interpreter running a script from one of those
- root programs whose file is gone
- each library in `/etc/ld.so.preload`, with `$LIB` and `$PLATFORM` expanded, as one a package installed with its bytes intact, one that is not, or a name that is not there. An entry carrying any other `$` token counts as not packaged, since it cannot be checked.

The inventory:

- the SSH keys in every account's `authorized_keys`, as fingerprints
- the accounts that can log in
- the sudoers files
- the unit and cron files no package installed, each as a path and a hash, with enabled-unit links as their target, and the container engines' configuration files, packaged or not
- the listening TCP ports, with the program that holds each. A port in the kernel's ephemeral range reads `eph`.
- the inode and size of the login logs: `wtmp`, `btmp`, `lastlog` and `auth.log`

Nothing travels but paths, fingerprints, hashes, uids, ports and sizes: no key comment, no file content, no command line.

**The machine keeps no memory of its lists. The management node does**, in `mgn_never_do` (`NeverDoCheck`), so an attacker who owns the machine cannot rewrite what it used to be. It sorts each report two ways.

**The alarm** holds only what nothing Joinery, Ubuntu's own packages or a normal operator does can put on a machine (`NeverDoCheck::ALARM_KINDS`):

- a setuid-root program no package installed
- a packaged setuid or setgid program whose bytes no longer match its package
- an account other than root with uid 0
- a library no package installed in `/etc/ld.so.preload`

No job excuses an alarm item. It is held when two checks in a row (about five minutes apart) report it: a package upgrade replaces a file and its checksum list in separate steps, and a check landing between them sees one without the other. A run whose setuid walk ran out of time does not count as a check that missed it. The alarm's lists keep up to 200 items on the machine; a list cut there counts as a run that could not see everything, and the Security box says so. A held file whose content changes takes its current hash. What is held stays held until a person marks it safe, even when a later report no longer shows it: an attacker who removes what they added does not remove the record of it. While anything is held, the `plane:never_do` incident is open (critical).

**Mark safe** (superadmin, behind a confirm) is for something you made yourself, such as a setuid program you built. Each item is remembered by path and content hash, so the same file stays quiet in every later check and a change to its content alarms again. Mark safe clears the incident; what was marked is written to the error log with the person's id. Anything held after that opens a new incident and alerts, even within the hour and even if the cleared one was set to Ignored: the source is an `IncidentSourceEveryOccurrenceNew`, which the reconciler never reopens.

**Changes to review** is everything else the check sees, each of which can happen in ordinary operation, and it raises no incident and no alert:

- other setuid or setgid programs no package installed, and setuid programs inside a copied root filesystem (one row per program, taking its current hash)
- a tainted kernel (a DKMS driver from apt)
- a program in a scratch directory (an installer) and a root program whose file is gone (a package removed while its service runs), unless a machine-changing job's window covers them
- a packaged library in `/etc/ld.so.preload`, or a name there that is not on the machine
- a login log that kept its inode and got shorter (an operator emptying `btmp`)
- every inventory change: the first complete report is the baseline, and a later item not in it is listed unless this management node's own job history explains it, by a machine-changing job (an upgrade, an installer, a site placement, a restart; `NeverDoCheck::EXPLAINING_TYPES`) running on the node, or on a container site the node hosts (a host runs the check from a site tree on it), or finished within the last 30 minutes, in which case it is taken into the baseline. A changed file reads as a new item. A run that could not read everything (not root) neither lists nor teaches. A list the script cut keeps what it could not show.

**Clear** (superadmin, behind a confirm) empties the list and makes the machine's last report what is expected; a finding that stays, such as a taint, is not listed again until it goes and comes back, whether or not a job's window covers it in between. What was cleared is written to the error log with the person's id.

The node page's **Security** box, under **Security sentinel**, shows the alarm with its Mark safe and Changes to review with its Clear, each item with when it was first seen, and what the machine is expected to have. The incident's own page carries the alarm and its Mark safe, since resolving the incident does not clear it. Each job keeps only counts, and its output is dropped. Its completed runs are left out of job lists (the node page's Recent jobs, its Jobs tab, the Jobs page and the dashboard) unless **never do check** is picked as the type; a failed run still shows.

A machine on a release whose script predates format 2 (`"format":2` in the object) reports setuid items as paths alone, with setgid programs among them, and `/etc/ld.so.preload` as one string. Those alarm as items of the first two kinds and the last; everything else goes on the review list. A path marked safe from such a report takes the content hash the machine first reports after it upgrades.

What this does not see: a program that runs and exits between two checks and leaves nothing behind; an attacker who stays inside PHP; and a root attacker who stops the agent. The last shows as the agent going silent, not as a finding. The full design, with live exec auditing, is `specs/node_unexplained_root.md`.

## Machines

`/admin/server_manager/machines` lists every machine we pay for (`MachineInventory`), from three sources:

- **Managed:** each node that is not a site in a container, in whatever install state (a dormant copy and a retired source are machines we pay for, and the row names the state), with its operating system from its own host report. A node with no agent (the relay and the DNS servers, watched from here and never given one) reports nothing, so a note written on it (`fhm_instance_ref` `node:N`, from its row's **Write down**) says what it runs.
- **Not managed:** each server in our own cloud accounts this management node holds a key for that no node runs on (`MachineInventory::lists_account()`: not the test account, whose servers are thrown away nightly, and not a customer's Connect grant). A server is matched to a node by its addresses, as the transfer watch matches them. It shows its IPv4, or its IPv6 where it has none, and the release a note on it says it runs, or else the release of the image it was made from.
- **Written down:** each machine written down by hand (`FleetHandMachine`, `fhm_fleet_hand_machines`, at `/admin/server_manager/machine_edit`). That is a machine in an account no key here reads, or a note on a listed server that is not managed on purpose: what it is for, whose it is, what it serves, its release and a retire-by date. Saving it confirms it as true now, and **Confirm** does that alone.

The verdicts:

- **Red:** an Ubuntu release past standard support (`MachineInventory::UBUNTU_SUPPORT_ENDS`, which holds the first day of the earliest end Canonical's pages give), or a retire-by date passed.
- **Amber:** a server no node manages and nothing written down explains; a node with no agent and nothing written saying what it runs; a machine written down and not confirmed for 90 days; a written-down machine that serves nothing written and has no retire-by date; a retired source, kept for the way back; or a node whose install failed.

An account that cannot be read is named at the top, since its servers are missing until it can be.

## Applying a release to one node

A node installs the release this management node **offers**: the newest published row, the one its `?serve-upgrade` answers with (`DeploymentHelper::servedVersion()`). Applying a release here and publishing it from here are separate steps, so the offered release can be older than the one this management node runs. The node's Updates tab compares the node with the offered release, and when this management node runs a newer one than it offers, it says so and names the publish owed. The apply job's result is judged against the release offered when the node started the job (`JobResultProcessor::apply_target()`, `servedVersion()` given that moment), since that is the one it fetched; a release published while the job ran is not held against it. A node whose upgrade source offered the version it already runs reinstalls it; its transcript ends "Reinstall Complete", and a job that expected a newer release says that release is not published where the node upgrades from.

## Staged rollout

A staged rollout (the Upgrades page, `/admin/server_manager/publish_upgrade`) applies the release this management node serves across chosen nodes, **one node at a time, in each node's Deploy order**, and moves on only when a node's structured apply result (the `apply` in its `apply_update` job's result) says: the job completed, the deploy tier passed, the release's version is reported, and nothing rolled back. The first node that misses any of the four **halts** the rollout, which names the node and the reason; the nodes after it are never started. Give the node you would least mind breaking the lowest **Deploy order** on its settings form (`mgn_rollout_order`); a node with none comes after every numbered one, in the order the node list has them. A node set to upgrade from another site than this management node is offered the version it already runs and reinstalls it; nothing failed on it, so its apply job stays completed with a note naming that site and the fix (**Take releases from here** on the node's Updates tab, or the site's own settings page), and the rollout marks the node **skipped** and carries on (`StagedRolloutRunner::skip_reason()`).

A rollout is a tracked record (`StagedRollout`, table `srl_staged_rollouts`): its steps, each with its node, its stage, its machine, its apply job and a verdict (`pending`, `running`, `passed`, `failed`, `skipped`), survive a reload. A rollout runs in **stages**: a stage starts only when every node of the one before has passed, and within a stage the nodes go at once, **one at a time on each machine** (`FleetBackupPolicy::machine_key`: container sites on one Docker host are one machine), because an upgrade's syntax sweep, unpacking and tests load the machine it runs on. A rollout started on this page gives every node a stage of its own, so it goes one node at a time; Deploy to all managed nodes uses two (below). `StagedRolloutRunner::advance()` moves the rollout as far as it can go: it judges the steps under way, starts a waiting step on each machine that has none running, and when every step has passed or been skipped starts the next stage in the same pass. It runs as soon as a node reports a job of the rollout (`StagedRolloutRunner::job_finished()`, called by the agent channel's result endpoint). The **Advance Staged Rollouts** scheduled task calls it every tick and the page on load, for what no report brings: a wait that is over, or a node that never answered. The first miss stops anything further from starting; the applies already under way are still judged, the page says the rollout is halting meanwhile, and it ends halted, naming the first node that missed. **Stop** ends it at once: an apply already running finishes on its node, and nothing further is queued. One rollout runs at a time. A node whose site has a copy being made, switching over, or switched and not yet kept waits, its step saying why (`StagedRolloutRunner::copy_hold()`): the copy must run its site's release, and a way back still open returns the old server to its data. A site with a dormant or stopped copy is passed over, its step skipped with the reason (`copy_skip()`): a copy can stay dormant for days, and a release reaching its site would leave it fit only to be discarded. An update asked for by hand is refused the same way while the site has a copy (`JobCommandBuilder::build_apply_update()`), and the Updates tab says so in place of its button; the site is updated once the switch-over is kept or the copy is discarded. A node is refused up front when it hosts no site, has been removed, or does not report `apply_update` (the standard *needs a newer agent* state); a node below the version floor is offered, since `apply_update` is what raises it. A node whose `upgrade.php` sends no structured result halts the rollout: an apply that cannot be judged is not a pass.

**Readiness before each apply.** When a node's agent reports `upgrade_preflight`, the rollout asks it whether an upgrade would stop before it started, and queues the node's apply only after a good answer. The word checks the signed manifest, the five deployment files, the `VERSION`, the upgrade lock, room to stage a release, and that the active theme is on disk, and answers pass or fail with a short reason for each. A failing check halts the rollout at that node with the check's reason and nothing changed on it; a check that does not finish in fifteen minutes halts it too. A node whose agent has not checked in for two hours (the `plane:agent_silent` limit), and not since before the rollout started, is skipped with that reason and the rollout carries on (`StagedRolloutRunner::silent_skip()`): its silence says nothing about the release. Three are never passed over: a node that comes before the release has passed on any other, a management node, and a node that fell silent after the rollout started. A node whose agent does not report the word is applied directly. A node that refuses its apply because its upgrade script no longer matches the signed release halts the rollout with a reason naming the file and saying another release will not repair it.

**Pages to check.** A rollout may name up to five pages (`StagedRolloutRunner::MAX_PROBE_PAGES`), one a line on the form, each a path with its viewer before it (`admin /admin/admin_users`; anonymous otherwise), kept on the rollout (`srl_probe_pages`). A node that cannot render a page (`page_probe`) is refused up front. Each node renders them as `page_probe` jobs before its apply is queued (`probes_before`) and again once the apply passes its gate (`probes_after`); a round that does not finish in fifteen minutes halts the rollout. `StagedRolloutRunner::probe_verdict()` halts at the node when a page got worse with the apply: it answers an error status (400 or more, or none) it did not answer before, raises more PHP errors than it did, or fails to load an asset it loaded; and when a page's check after the apply did not run. A page with no check before is held to being clean after.

**Release notes.** A publish carries at most 4000 bytes of notes (`JobCommandBuilder::PUBLISH_NOTES_MAX_BYTES`, the agent's bound on `publish_upgrade`'s `notes`); a dash or a curly quote counts as three. Longer notes are refused when the form is submitted, saying by how much, before any job is made, and a drafted set is cut to fit at a whole line.

**A publish under way** heads the Rollouts box on the Upgrades page (`ApplyAndPublish::publishUnderWay()`): its version, whether it is queued or running and since when, its job, and the nodes it upgrades afterwards. The rollout itself has a record, and a table in the box, only once the release is published.

**A rollout with the publish.** Every publish form carries, under Auto-notes, the nodes the release can be rolled out to, unticked, in rollout order: **Select all** and a box for each node (`deploy_node_{id}`), or, past 20 nodes (`StagedRolloutRunner::NODE_BOXES_MAX`), the one box **Publish to all nodes** (`deploy_all`). With none ticked the release is published and nothing is upgraded. The ticked nodes are upgraded once the publish completes, one at a time in Deploy order, and the first upgrade that fails stops the rest (`posted_nodes()`, `plan_stages()`). **Roll out {version} without publishing**, on the same form, or on its own where the release is already published and there is nothing to publish, starts that rollout for the release already published (`start_plan()`). The choice is recorded on the publish job (`deploy_all`, and `deploy_stages`: `all` or the node ids, in its parameters, never sent to the node); the **Advance Staged Rollouts** task, and loading the publish job's page, start the rollout (`StagedRolloutRunner::start_pending_deploy_all()` / `deploy_all_for_publish()`). The rollout can cover every node that hosts a site, except this management node itself, which is the release's source (`StagedRolloutRunner::deploy_all_plan()`). A disabled node, or one the rollout would refuse, is left out and named under the boxes and on the job page. The ticked nodes are recorded by id, so a node left out when the boxes were shown does not join later; and if a ticked node can no longer take a rollout when it is to start, the rollout is refused by that node's name and nothing is started, so the nodes after it are never upgraded untried. What became of the deploy is written back onto the publish job (`deploy_all_outcome`: `started` with the rollout's id, or `refused` with the reason), and the job page shows it. A publish that fails deploys nothing. If another rollout is running, the deploy waits for it to finish. A completed publish whose rollout has not started within 24 hours (`DEPLOY_ALL_WINDOW_HOURS`) is never started. A publish whose version is not the newest published release is refused, because it is not what a node's apply would pull.

**A management node in a rollout passes the release on.** The step of a node that is itself a management node does not pass on its apply alone (`StagedRolloutRunner::pass_on()`). The node is asked to republish the release it now runs and roll it out to its own nodes (`request_publish`, `deploy: all`), and then where that rollout stands (`rollout_status`), every two minutes until it ends. The step passes when the node says `completed`, with its counts shown (`12 upgraded, 2 skipped, 1 left out`): a node skipped there does not hold the next node, a node that failed there does. It fails, halting this rollout, when the node says `halted`, refuses the ask (the step says why, in the node's reason word), republishes an older release than the rollout's, or for 30 minutes has given no readable answer or said it has no rollout of the release, counted from when it last said one was asked for or under way. A rollout waiting to start or running there is waited for without limit: the node ends its own. While it waits the step holds no machine, and a halt or a **Stop** here does not wait for it: the step is closed as *its own rollout carries on there*, and that rollout is stopped on the node itself. The node's agent replaces itself from the release it just took, so the step waits up to 15 minutes for the two words to appear. So ticking a management node upgrades it and every node it serves, and the nodes after it in the order start only when all of that went well.

What the node does is its own: `request_publish` runs `plugins/server_manager/includes/request_publish.php` as the web user, which files the same `publish_upgrade` root request the node's Upgrades page files, with the notes the release came with, and records the rollout ask (`RolloutReport::request()`). It refuses on a site that writes its own releases, one that does not run what it received, and one no other management node manages, answering a reason word (`writes_own_releases`, `nothing_to_publish`, `not_managed`, `no_notes`, `other`); the sentence stays on the node. Asked again for a release, an ask still waiting or running stands if it covers the stages asked; one that is over is replaced, so a retry runs and a first-stage ask never answers for all. A publish request already waiting is used, not doubled. `rollout_status` runs `rollout_status.php`, which answers a status from five words (`none`, `pending`, `running`, `completed`, `halted`), four counts and a reason from five words (`RolloutReport::answer()`); no node name and no free text leaves the node, and the manager holds the answer to those lists again when it reads it (`RolloutReport::from_output()`). A management node with no node of its own answers `completed`.

## Site copy

A node's **Copy** tab puts its whole site on another server and keeps it there, **dormant** and current (`specs/site_copy.md`): the database, the files, custom themes and plugins, the sealed secrets (which open there, because the copy takes the source's `secret_box_key`), the certificate and the DKIM keys. It is made from the backup chain this management node takes of the site, so every copy is also a real restore of those backups. The source does not change. The copy serves no visitors, sends nothing and runs no scheduled task (the quiet state, *The quiet state* in [Deploy and Upgrade](../../../docs/deploy_and_upgrade.md)); switching over to it is a separate action.

**What copies where.** Any site copies to any of four kinds of place, and its address follows it by whichever way works there:

| Source ↓ / Target → | Linode, made here | Hetzner, made here | Brought server | Container on an engine host |
|---|---|---|---|---|
| Own server, alive | proxy; IP swap (same account and region); DNS; by hand | proxy; Hetzner IP swap (same project and location); DNS; by hand | proxy; DNS; by hand | proxy; DNS; by hand |
| Container, alive | proxy; DNS; by hand | proxy; DNS; by hand | proxy; DNS; by hand | proxy; DNS; by hand |
| Another management node, alive | refused: copied from its backups only | same | same | same |
| Dead site (any kind), from backups | proxy; IP swap if both are at Linode here; DNS; by hand | proxy; Hetzner IP swap if both are at Hetzner here; DNS; by hand | proxy; DNS; by hand | proxy; DNS; by hand |

The management node that runs the copy never copies itself, the domain never changes, and a site on a server of its own is the only site there. `site_copy_matrix_test.php` pins this table to the code. `site_copy_live_test.php` (tier `live`, run by name after copy code changes) copies one site for real the way most copies go: a source at the oldest release this management node serves that a copy accepts, behind the Cloudflare test zone, onto a Linode made here in the test account, then the way back at ready, then the switch-over by the proxy, kept (`SiteCopyLiveRun`).

**Alive or dead is the source's** (`SiteCopy` `scp_from`, whatever the target). A **running site** (`source`) is frozen at the switch-over and copied one last time, so nothing written before the switch is lost. A site whose server is **dead**, or will not come back (`backups`, the tab's "From its backups"), is asked nothing and never frozen: what was written after its newest backup is lost, and the tab shows that backup's age.

**Preflight** (`SiteCopyRunner::source_refusals()`, read-only). A node can be copied when it is a site in the standard layout (`/var/www/html/<site>/public_html`) with an https site address, is a working site, runs release `JobCommandBuilder::COPY_INSTALL_MIN_VERSION` (0.8.497) or newer (the copy installs the source's own release, whose `install.sh` must take every option the copy's install passes: `--outbound-set-by` and an encrypted data root's options onto a new server, `--release-tree-only` onto a host; that release also carries the backup broker a copy run backs the source up through), is backed up by this management node (a site that backs up only to a bucket of its own cannot be copied), has a manager-profile chain of any age (its size sizes the new server), and has no copy already. A **running** one's agent must have been heard from within two hours (`ALIVE_WITHIN_SECONDS`), since it is frozen through it; it must hold a proven backup recovery key, and report `backup_run`, `copy_export` and `site_census` when its copy is made by export (anything but onto a host). Another management node is refused as a running site and copies from its backups. A **container** site's host must ship `site_quiet_host` and `hold_container`: it freezes the site from outside and holds the old container stopped once the copy has the site. A **dead** site's agent key must be on record, since the copy is installed as its copy. A site on a server of its own is refused while that machine serves anything else (`machine_wide_refusals()`): a site container its host report lists, a site its report names (`sites`), or another node on its address; its own test twin (`<site>_test`) does not count. A running one whose last host report does not list its sites (none yet, or older than 1.32) is asked for a status check first; a dead one's last report is all there is. The freeze, the power-off and an address swap act on the whole machine. The tab lists every reason that fails, under each of the two kinds.

**From its backups** (`source_refusals(…, SiteCopy::FROM_BACKUPS)`) asks nothing of the source's agent: not its words, not its reported recovery-key state, only its row, its layout, its release, its agent's key and this management node's backups of it, at any age (`newest_chain($source, null)`).

**Every way the address could move is shown before the copy is made** (`SiteCopyMethods::for_target()`, read-only): for each account a new server could be made in (at the region shown), for a brought server and for a host, the ways that can work and why the others cannot. The proxy where the domain's DNS is at a host that proxies (Cloudflare); an IP swap only between two servers made here at a provider that swaps addresses, in one account and one region, never a shared host's; the site's DNS records where the domain's host has a driver here (`DnsDriverRegistry`); and by hand always. An existing copy's ways are the same answer, with the swap judged from the two servers on record (`SiteCopyRunner::switch_methods()`).

**The new server**, one of two ways:

- **Create it for me.** The tab records an admin-origin `CustomerCloudProvision` in install mode `copy` (`cvp_source_node_id`, `cvp_release` = the source's release), in the cloud account chosen (any of ours, Linode or Hetzner, the default preselected, or a customer's connected one; `HeldCloudAccounts::targets()`), in the region and size chosen: each provider has its own pair of fields, shown for the account chosen, its sizes the plans its driver says the region shown sells (`CloudInstanceTypes::instanceTypes($region)`), the source's own plan chosen where it is at the same provider and the region still sells it, else the smallest with the source's memory. A plan the region chosen does not sell is refused before anything is made, naming the plans it does, as is a region that sells none. Its **encryption** is decided, never ticked (`SiteCopyRunner::copy_encryption()`), and said in one line on the form: in one of our accounts, encrypted by us, sealed to this management node's recovery key, with the provider's own disk encryption off; in its owner's account with the site's recovery key proven (its public half reported by the site and kept on its node, `mgn_backup_recovery_public_key`), encrypted by us, sealed to that key (`cvp_recovery_public_key`), the provider's off; in its owner's account without one, the provider's own, and the form says to prove a key first. One layer, never two: a region where the provider's own encryption cannot be turned off (a distributed region) is refused before anything is made. Nothing of ours while `data_root_encryption_offered` is off (the default, and the setting on every machine: our encryption is untested), and the copy is born under the provider's own disk encryption. The provisioning pipeline creates the instance with the site's first boot in mode `copy` (see [Customer-Cloud Fulfillment](#customer-cloud-fulfillment)); the node row it makes is named `<source> (copy)`, records `mgn_copy_of_node_id`, and a finished install leaves it in state `copy` (`SiteRolloutPayload::complete()`), never working. The copy's agent then asks to join; the tab approves it after the provider confirms the instance runs at the join's address.
- **I'll bring a server.** The tab shows the commands to run as root on any fresh Ubuntu server (`SiteCopyRunner::owner_command()`): fetch the source's exact release from the release stream (`utils/latest_release?version=`, below), install the prerequisites, then `install.sh site --bare-metal <site> … <domain> --enable-agent --management-node=… --dormant --copy-of=<id> --copy-of-key=<source agent key>`. The owner reads the new server's fingerprint with `joinery-agent status` and approves the matching join request on the tab (it lists pending requests from an agent named after the source's site); approving makes the copy's row in state `copy`.

**Onto a host, as a container** (`SiteCopyRunner::start_on_host()`, specs/site_container_engine.md D9). A site is copied into a container on a host whose sites run on the site container engine, from the running site or from its backups. Its runs always take the chain's key from the owner's recovery key (`SiteCopy::runs_from_backups()`); a running site is still frozen and copied once more at the switch-over. The tab's **Copy onto a host** box lists every host with why it cannot take the copy (`host_refusals()`), and names once, together, the hosts with no agent of their own: its agent must have been heard from within `SiteCopyRunner::ALIVE_WITHIN_SECONDS` (it installs the copy and holds it quiet), it must report `site_engine` `podman` (`host_report` 1.26), its agent must ship `site_install`, `site_quiet_host`, `provision_certificate` and `discard_copy`, it must not be the site's own host or hold a site or container of that name, the site's release must carry `maintenance_scripts/sysadmin_tools/site_quiet_host.sh` in a signed manifest this management node holds (`release_carries()`). This management node holds the archive of each release it publishes and of each it upgrades to (`upgrade.php` keeps the one it applied, signed as received, pruned by the same retention: the upgrade, which runs as root and loads core's code only, starts `utils/keep_applied_archive.php` as the web user with the archive on its standard input, and that calls `UpgradeRetention::keep_applied_stream()` and `prune_kept()`); with no archive of the site's release the box says so (`holds_release()`), and a running site must ship the words of a freeze and back up. The copy's row is made at once (`mgn_container_name`, the host link, a port of its own there from `next_container_port()`), and the host's agent installs it (`site_install`, the job in `scp_install_job_id`): it fetches the site's release from this management node (artifact kind `release_archive`), verifies it before anything in it runs (the signature, every file both ways with only the config template unlisted, the version, and the public log where the agent holds its keys), and runs `install.sh site --docker … --dormant --release-tree-only`, which builds the copy from that tree alone, with no core archive, theme, plugin or bundle fetched, and starts it quiet from its first process. The copy's restore brings the site's own code, themes and plugins. Until then the copy's pages, its key page among them, resolve through core's own views (`PathHelper::getActiveThemeDirectory()` answers no theme when the theme's folder is missing). The port the install took and the key it printed for the copy's agent (`SITE_AGENT_KEY`, `scp_expected_site_key`) are recorded, and the copy's join is approved when it comes from the host's address carrying that key (the owner can still approve one from the host by hand). Its run is a copy from backups; the look and key pages are reached at the site's name, pointed at the host by one hosts-file line, since a shared host answers by name only.

**Root SSH keys.** A copy is keyless with root login off unless the operator carries the source's keys. When the source's host report lists root SSH keys (`root_ssh`, from `host_report.sh`), the Create-it-for-me form shows each key's fingerprint and offers a tick to carry them. A key with options (`command=`, `from=`, `restrict`) is shown but never carried. The ticked keys are stored on the provision (`cvp_root_ssh_keys`) and the server's first boot installs them on the copy's root account, which then signs in by key only (`PermitRootLogin prohibit-password`); the start is refused if the source's keys changed since the form was drawn. The install form offers "Keep root SSH login" with a box for public keys on the same terms. With no keys, root login is off.

Either way the copy installs the source's own release, because `vendor/` is never in a backup: its dependencies must be the ones the source's code was built for. A copy that has a newer release on its site is stale (`SiteCopyRunner::stale_release()`): a dormant copy's tab says so as soon as the site's release on record moves, **Copy again** and **Switch over** refuse before anything moves, and the tab says to discard it and copy again. While a copy is being made, is switching over, or has switched and is not yet kept, the site's update waits in a staged rollout (below), so a copy never goes stale under its own run.

**A copy run** starts by itself once the copy's agent has reported its words, and again at each **Copy again**. One agent job at a time, each judged before the next is queued:

1. `host_report` on the copy, then a fit check from both machines' host reports: memory at least the source's, and free disk for the chain staged, the files unpacked and the database loaded twice over, plus 2 GiB (`SiteCopyRunner::disk_needed()`, an estimate from the chain's sizes). Where the server has a data root, the room is its free space and what the root disk can still give it (`SiteCopyRunner::copy_room()`).
2. `backup_run` on the source, at its own chain policy, so the copy is of the site as it is now, at the release the copy installed; the run copies the chain this backup is in (an increment of the newest chain, or a new one where the policy began one). A source busy with another backup or a verification has not failed: the step says so and asks again five minutes later (`BUSY_ASK_AGAIN_SECONDS`), for as long as a backup may take, and the final backup of a switch-over does the same;
3. `copy_export` on the source, which waits for its owner's approval on the source's own Backups page (the tab links there and shows the copy's key fingerprint to compare);
4. `copy_import`, 5. `copy_stage`, 6. `copy_restore` on the copy;
7. `site_census` on the source, 8. on the copy, and `SiteCensus::compare(…, false)`: informational, because the source is live and rows it wrote since its backup are expected to differ. A difference that cannot be explained that way (a sealed secret the copy cannot open, a canary that opens on one side only) stops the run.

**A copy run from backups** asks nothing of the source: `host_report`, `copy_look` (the copy's look path, so the owner can reach its page), `copy_take_key`, `copy_stage`, `copy_restore` and `site_census`, all on the copy. `copy_take_key` carries the chain, its manifest's hash and newest run, and the chain's data key as sealed to the owner's backup recovery key (the recovery recipient of the manifest's envelope, read from backup storage by `SiteCopyRunner::key_request()`; a chain sealed to another recovery key than the site last reported is named instead), and a link to the manifest signed for as long as the job may wait to be claimed. The copy reads the manifest at its provider itself and holds all of that to it, so none of it rests on this management node's word: the bytes must hash to the manifest named, the manifest must be that chain's and seal the very key named to the very recovery key, and its newest run may not be later than the moment the provider stored it. The provider's date (its `Last-Modified`, which no request can set or backdate) is believed only from a provider's own storage host (Backblaze B2, Amazon S3, Cloudflare R2, Wasabi, DigitalOcean Spaces, Linode, Hetzner); elsewhere the page says the date could not be checked. A chain made up by a management node after the site's server died shows a date after it died; the date does not show who made a chain stored while the site still ran, and the copy reads the chain it is sent rather than finding the newest itself. The copy shows that backup on its own **/copy-key** page, which the tab links at the copy's own address through its key look path (`<look path>/key`: the look cookie, then the key page, on a copy whose release is at least `JobCommandBuilder::COPY_KEY_LOOK_MIN_VERSION`; an older copy gets the look link and the key page as two links); the owner pastes the recovery key there, their browser works out the one value that opens that sealed key, and the copy opens it and writes the chain key and the vouch, as an import would. The recovery key is typed only on the copy's own page and never reaches this management node, which carries only the sealed key. The census is judged alone (`SiteCensus::check()`): the canary must open, no sealed secret may be dead, and the sampled offloaded files must answer.

The first step that does not do its part (a failed or refused job, an export declined or not approved in time, a step past its time budget) stops the run, names the step and why, and starts nothing after it. A run that passes leaves the copy **dormant, current as of** that chain's newest run, with the comparison and, from `copy_import`'s result, the **look link**: the path that sets the copy's look cookie, so the owner can open the copy privately before anything switches. A copy on a server of its own is opened at its address, with one certificate warning (its certificate is for the site's name); one hosts-file line opens it at the site's name, which a passkey sign-in needs. A copy on a shared host answers by name only, so the hosts-file line is its one way.

**Discard** removes the copy's row from the dashboard, ends the record, and cancels the step it was on: a source waiting for its owner to approve the export sees the job withdrawn within half a minute and takes the request off its Backups page (agent 1.52.0+). The server itself is not deleted (the platform deletes a cloud instance only on the test account: *Test-account cleanup*, *Discard test site*); the confirmation names it for the owner to delete at the provider, and any escrow key this management node holds for its encrypted data root is retired (`DataRootEscrowSync::let_go()`). A server being created or installed at that moment is left to finish first. A copy onto a host is removed from it by its host's agent (`discard_copy`, the job in `scp_switch`'s `discard_job_id`), which refuses unless the host records the site as a dormant copy and the copy's own state file still says `quiet copy`; one whose install is still running is refused until it ends.

The copy is a tracked record, `SiteCopy` (table `scp_site_copies`), moved by `SiteCopyRunner::advance()` from the **Advance Site Copies** scheduled task every tick and when a node posts a copy step's result, under an advisory lock: a step that passes queues the next in the same call. The tab only reads, and reloads itself while a copy is moving.

**Switching over** makes the copy the site, from a dormant copy that is current, on the Copy tab (`SiteCopyRunner`, specs/site_copy.md steps 7–10). The tab offers each way the address can move (`SiteCopyRunner::switch_methods()`), with why one is not available:

- **Through the proxy** (`proxied_origin`): the proxied records in front of the site (Cloudflare's orange cloud) point at the copy, and no resolver cache is involved: visitors follow as the proxy's own machines take up the change, the last of them within about two minutes, and until then see the maintenance page the old server still shows. The way is offered only where the domain's DNS is at a host that proxies and the site's name does not answer with its own server's address: a name that does is not behind the proxy, and the tab says so before a copy is made and before a press (`SiteCopyMethods::proxy_refusals()`). The first press takes a DNS token for the site's zone in the form and builds the driver from it (`ProxiedOriginMove::driver_class_for()`, from the domain's NS records). The token is then held, sealed, in the copy's record (`SiteCopy::hold_dns_credential()`) for the presses after it, and erased when the switch-over is kept or gone back from, or after 72 hours ([DNS Management](../../../docs/dns_management.md)).
- **By IP swap** (`ip_swap`, `IpSwapMove`): the two servers swap their public IPv4 addresses at their provider, so every record, allow-list and reverse DNS naming the site's address stays true. Both servers must have been created by this management node, at the same provider, one whose driver swaps addresses (`CloudAddressSwap`: Linode, and Hetzner's primary IPs), on one account and in one region; a provider that moves an address only between stopped servers (`CloudSwapWhileStopped`: Hetzner) has the copy powered off before the swap too, and on again after, each address move waited on until the provider says it succeeded; the provider credential is the one that created them (the account of ours they are in, or the connected account's grant, which needs `ips:read_write` and `firewall:read_only`). Two servers in different accounts of ours never swap. IPv6 addresses do not move.
- **By the site's DNS records** (`dns`, `DnsRecordMove`): every unproxied A and AAAA record in the zone naming one of the source's addresses (`ProxiedOriginMove::machine_addresses()`: for a site in a container, its Docker host's addresses too, which is where its IPv6 is known) changes to the copy's address of its family, with a DNS token for the zone typed at the first press and held, sealed, until the switch-over is kept or gone back from, at any DNS host this management node has a driver for.
- **By the owner's own DNS change** (`manual`), for every copy: the owner changes the records at their DNS host, when the tab says to, and this management node watches them settle as it does its own change.

**What still names the old address.** A move by DNS, by hand or through the proxy gives the site the copy's address, and anything else naming the old server's address keeps naming it (`SiteCopyAddressFacts`). The tab lists, under each of those ways before anything is frozen, and in the switch-over as it started (`scp_switch`'s `address_facts`): each `ip4:` and `ip6:` entry of the site's SPF record that covers one of the old server's addresses, read from public DNS (`PublicResolvers`, TXT), for the owner to change at the DNS host; the copy's reverse DNS, which this management node sets on a server it made once the move settles, and which otherwise is the owner's at the copy's provider (a container's is its host's; through the proxy none can name the site); and a line for allow-lists and firewalls elsewhere, which this page cannot see. An IP swap moves the address itself and lists none of these.

A copy onto a host is never swapped: its host's address is every one of its sites'.

**A running site is frozen** for its final copy, whatever the target (`freeze_steps()`): `site_quiet on` (its maintenance page up, its scheduled tasks held), a container source then held quiet from outside by its own host (`site_quiet_host on`, switchover), a final `backup_run`, the site's vouch, the copy's stage and restore, and both censuses, which must match exactly. The hosts are recorded in `scp_switch`'s `hosts`, and a container source's old container in its `hold`, before the rows swap. The start of a copy onto a host is `take_node_id`, `site_quiet off` on the copy, `site_quiet_host off` on the copy's host, and `provision_certificate` filed on the host that issues for a container (`certificate_issuer_for()`). A copy whose certificate did not travel (a run from backups, or a container source, whose certificate is its host's; `copy_carries_certificate()`) is issued one once its name reaches it: through the old server's forward where there is one, before the address moves, else once its name points at it. A container source's old container is held stopped last (`hold_container stop`), or, while a DNS move forwards visitors through it, once the move settles.

1. **Switch over** (`begin_switch()`). `switch_refusals()` first (read-only): the copy dormant and current, both agents reporting the switch-over's words (`SiteCopyRunner::SWITCH_SOURCE_WORDS`, `SWITCH_COPY_WORDS`; a copy from backups asks the source for none), the same release, the copy's look path known, and the source's newest backup still in the chain the copy holds the key for. Then the chosen way is checked, read-only, and anything that stops it is named with nothing frozen. **By IP swap**, `IpSwapMove::plan()` asks the provider: one public IPv4 on each server, Network Helper on for both (read from the configuration profiles, or the interface settings on the newer interface generation), every provider firewall of the source also on the copy, and no AAAA record of the site naming the source's IPv6; and, from this management node's own records (`IpSwapMove::record_refusals()`), a copy whose data root is encrypted must have an escrow holder, named in its last host report or this management node holding an enrolled key for the identity that report names (`IpSwapMove::opens_by_itself()`), since the swap restarts it. It records each machine's instance, address and reverse DNS, and the site's name. **Through the proxy**, with the token, `ProxiedOriginMove::plan()` reads the zone: every A and AAAA record naming one of the source's addresses (its host, its provision's addresses, and the addresses its agent reported at join, compared as addresses) must be proxied, the site's own name must point only at the source, and the copy must have an address of each record's family. Anything else stops here, naming the record, and nothing is frozen. The tab also says that a firewall letting only the proxy in is not visible from here.
2. **The final copy** (`freezing`). The source's row goes to `switching`, so no automation touches it, and one job at a time: `site_quiet on` on the source (the maintenance page, no scheduled tasks, no mail out), one more `backup_run` (a chain run on the longest interval, `FINAL_RUN_FULL_INTERVAL_DAYS`, so it extends the chain rather than starting one by age), `copy_vouch` on the source, `copy_take_vouch`, `copy_stage` and `copy_restore` on the copy, and both censuses, compared exactly: any difference stops the switch-over before anything moves. The final copy carries no secret and asks no approval: the copy already holds the chain key, certificate and DKIM keys from the last export its owner approved, and a frozen site's owner cannot reach its Backups page anyway. A final backup that started a new chain stops here: the copy holds no key for it, so the owner goes back and copies again.
   A dead source has nothing to freeze and no final copy: its server is powered off first when this management node created it, at any provider with a driver (a local `power_off` step), and the copy is `ready`. A container source shares its server, so the switch-over records its container and its host's node (`SiteCopyRunner::old_container_hold()`, the switch record's `hold`) and stops it later; `switch_refusals()` asks the host's agent for `hold_container`. Any other old server is the owner's to turn off, and the press says so. Every press that cannot be taken back asks in the system modal.

   **By the site's DNS records**, with the token, `DnsRecordMove::plan()` reads the zone; a record naming the site's server in a family the copy has no address of stops the switch, named. For a running site, the copy's address its proof asks at is recorded (`probe_at`), and the address it forwards to with the old machine's address of the same family (its host's, for a container; IPv4 where both have one, else IPv6) (`forward_to`, `forward_from`), and so is its server's power, when this management node created it; a site forwards only to an address its owner agreed to when they approved the copy's export (`copy_export`'s `forward_to`), so it cannot after an export that named none or another address, one older than `JobCommandBuilder::FORWARD_APPROVED_DAYS` (90), or with an agent older than `FORWARD_APPROVED_MIN_AGENT_VERSION`; nor can a container copied onto a host from its backups, whose owner approved no export, or two machines with no address family in common. Then the switch goes ahead without it and visitors whose DNS still names the old server see its maintenance page; the tab says so, and why, before the press (`SiteCopyRunner::no_forward()`), and **Copy again** has the address approved. Last, once nothing else can refuse and before anything is frozen, every planned record's TTL goes to 60 seconds (`lower_ttl()`), each record's old TTL kept in the plan (`ttl_lowered`) with the TTL the DNS host holds afterwards, read back (`ttl_held`): a host may keep a longer one (Linode keeps 120), and the tab says the one it holds.
3. **Move the address** (`ready`, then `move_address()`). **By IP swap**, as local steps this management node does itself: the source's server off, the swap (`POST networking/ips/assign`, both addresses at once), each address's reverse DNS checked and put back if the provider dropped it, this management node's records following the machines (each provision's address, each row's host), the copy restarted so Network Helper writes its new address, and the copy's look path asked at the site's name (`ProxiedOriginMove::prove()`) for up to five minutes. A step that fails before the copy takes the node undoes the swap (`undoing`: the addresses swapped back, the copy restarted on its own, the source powered on, still frozen), and the copy is `ready` again with the reason on the tab. IPv6 addresses never move. Once the copy has started as the site, its IPv6 answers the site's name in reverse DNS when the site's AAAA gives it (`IpSwapMove::name_copy_ipv6()`; the owner points the AAAA there before switching), and the tab shows what happened (`rdns_note`), or, when no AAAA gives it, says to point the AAAA there and keep the switch-over; the moved IPv4 keeps the reverse DNS it brought. When the addresses swap back (an undo, or the way back), an AAAA record of the site still naming the copy's IPv6 is named on the tab, with the source's IPv6 to point it at. A copy from backups has no certificate (none could travel from a dead server), so its proof asks without checking one (the look secret is the proof), and its start ends with `provision_certificate` on the node once the name points at it, then, for a container source, `hold_container stop` on the host: the old container stopped and kept stopped until it is removed. It is last, so the site, which already runs on the copy, never waits on it. A host that answers and does not stop it halts the start, naming it, and **Try starting the copy again** repeats the start. A host that does not answer (its agent not heard from within `SiteCopyRunner::ALIVE_WITHIN_SECONDS`, or the job not taken up within the step's wait) is not waited for: the step is `owed`, the switch-over ends and can be kept, and the stop stays queued on that host, which runs it if it answers again. The switch record's `hold_owed` says why, and the Copy tab says so, after the switch-over is kept too, until the stop has run (`owed_hold_ran()`, from the job's result or the task tick, which finds such copies by `scp_switch`'s `hold_owed` key). Once the host has seen the old container gone (Permanently Delete Site, or its moved-site check reading `absent`), the task tick cancels a stop still queued, so a site installed there later under the same name is never the one stopped. Going back cancels it too, and starts the old container when its host had already taken the stop up (`old_container_restarts()`). **Through the proxy** (with the token), the records are planned afresh and each is pointed at the copy (`ProxiedOriginMove::move()`, the address alone, so the proxy and the TTL stay; a failed write puts back the ones already written). Then, as a local step, `ProxiedOriginMove::prove()` asks `https://<domain><look path>` through the proxy for up to five minutes, with a fresh query string each time: only the copy answers it, with a 303 that sets its look cookie. Unproven, the records move back with the held token (`fail_local()`) and the site stays frozen, ready to try again or go back; where that write fails, the tab says the address still points at the copy and that going back puts it back.
   **By the site's DNS records, or by hand**, the copy is first asked its look path at its own address under the site's name (`ProxiedOriginMove::prove()` with the name pinned to the copy's address), so nothing moves toward a copy that does not answer. Then the start (`dns_start_steps()`): the copy takes the node and starts; the machine answering the copy (its own, or its host for a container) believes the old server's forwarded addresses (`trust_forwarder trust`, for `forwarder_trust_hours()`); the old server, now the retired row, forwards every visitor whose resolver still names it to the copy, over https, any other http request but the ACME challenge sent to https first (`site_quiet forward`, and for a container `site_quiet_host forward` on its host first); then a copy whose certificate did not travel is issued one.
   **The copy starts first** (`scp_switch`'s `start_first`, decided when the switch-over begins by `can_start_first()`) wherever the old server forwards, so the site's address moves only to a server that already answers for it with its certificate. The certificate issuer follows the forward like any visitor. The copy's machine asks for a certificate only when a one-use file fetched through the site's name comes back from it (`install.sh`'s `name_reaches_here`); the old server passes that file on over http, as it does the ACME challenge, and tells the copy the visitor is on https, so a copy that already holds its certificate answers it too. A certificate job that issued none stops the start with the address where it was. Then the records change: with the token, as the start's last step (the local step `dns_move`: `DnsRecordMove::move()` with the held token; a failed write puts back the ones already written), after `DnsRecordMove::check()` has read them once before the copy starts; by hand, the tab lists the records to change once the copy has started. Until then the address stands at `source`, and `SiteCopy::visitors_forwarded()` says the site is not frozen: the old server passes its visitors on. A start that stopped is tried again from the tab; where the records are still to change by DNS, with the token.
   **The records change first**, before the copy starts, where the old server forwards nobody (a dead site, an address its owner has not agreed to, an agent older than the forward, no address family in common), where a copy that needs a certificate has a source older than `JobCommandBuilder::FORWARD_REACH_MIN_VERSION` (its forward does not pass the one-use file), where this management node can hold no token (it has no secret key), and by hand where public DNS names no record of the site's server to wait for: with the token at the press, or by the owner before it. A certificate that did not travel is issued after the move, and visitors who reach the copy before it is meet its placeholder.
4. **The copy starts** (`starting`). `take_node_id` on the copy, answered with the row swap; then `site_quiet off` on the node, which is now the copy's machine. The node is `switched`: it keeps its id, slug and history on the new machine, and the old machine's row is `retired`.

**The move's watch.** A switch by DNS or by hand that forwards, or that powers the old server off, is watched (`scp_switch`'s `watch`): every tick, `advance_watch()` asks three public resolvers over DNS-over-HTTPS (Cloudflare, Google, Quad9; `PublicResolvers`) for each moved name and type. Where the owner changes the records after the copy has started, the watch waits for them (`awaits_records`) however long that takes: the move begins, and its times count, when any resolver first names the copy, or none that answers names the old server any more (`DnsRecordMove::begun()`), and until then the old server is never let go. Mail does not follow the forward: the old server tells every sender to try again later, and they give up after a few days, so the tab asks for the change at once, with every other name that leads to the old server; the copy's machine believes its forwarded addresses for `FORWARDER_TRUST_HOURS_BY_HAND`, a week. The move has **settled** when every resolver names the copy's address and none the old, and one old TTL has passed since the change (two days at most, `DnsRecordMove::MAX_WAIT`); two days after the change it has settled whatever the resolvers say (`by_time`), so a resolver that cannot be asked never keeps the old server forwarding. The tab says what it waits on. On settling, a copy whose server this management node made answers the site's name in reverse DNS at its IPv4, and at its IPv6 when the site's AAAA moved to it (`NodeReverseDns`, each address checked against the record the resolvers gave for it; not before: a provider takes only a name that resolves to the address), and the tab shows what happened (`rdns_note`). Then the old server is let go (`settling`, `settle_steps()`): the copy's machine stops believing it (`trust_forwarder untrust`, since its address goes back to its provider's pool when the server is deleted), and the old server stops forwarding: powered off when this management node created it, a container source's old container held stopped, and any other old server quiet again (`site_quiet on`), its maintenance page in place of the forward. A settle that stops (an agent that does not answer, a provider that refuses) offers **Try letting go of the old server again** (`retry_settle()`, every settle step again) or Keep as it is. Every machine also drops any forwarder past its end on each housekeeping run (`trust_forwarder.sh expire`), so a trust a settle never took back ends after its hours anyway. Keep is refused while the move is watched.

Local steps (`SiteCopyRunner::LOCAL_STEPS`: powering a server, the swap, the probe, a change of the records, the row swap back) take no agent job. A press that lays them out starts `utils/advance_site_copy.php`, a short worker that advances the copy every few seconds while its current step is a local one, so a machine's restart is followed in seconds rather than at the next task tick.

**The way back** (`go_back()`), offered from the freeze until the switch-over is kept, for every switch of a running site. When the address moved, it moves back first (through the proxy with the token, a record someone has since pointed elsewhere being left alone and named; by IP swap, the addresses swapped back, the copy restarted; by the site's DNS records with the token, any record found at the copy back and the old TTLs with them, whether or not the move was recorded; by hand, the owner changes them back: the tab names each record with the copy's address and the site's own before the press (`manual_records_back()`), and afterwards, on the copy's ended banner, each one DNS still names the copy for). Before the swap, the site only starts again (`site_quiet off`, its host lifting a container's freeze first), and the copy stays a dormant copy, current if its final copy finished. After the swap, the copy's machine is quieted while it is still the node (and held off the network by its host, for a copy onto a host), the rows swap back, the copy's machine stops believing the old server where it did, the old server is powered on where a swap or a settled move powered it off (or asked to), an old container held stopped starts again, and the site starts again where it was. The copy is then discarded, with any escrow key held here for it retired: its agent took the site's node id, so it can no longer reach this management node. A copy onto a host is held stopped on its host instead (`hold_container stop`), with what was written on it. Its row stays on the dashboard, retired and named for it (`<site> (copy's container)`), and the tab says so: Permanently Delete Site on that row removes it from its host on the host's proof that the domain has left it, as it removes an old container. Anything written on the copy since it started does not come back, and the button says so in the system modal before it posts. A dead source's copy goes back only before it takes the node, and leaves the old server as it was: after the swap there is no running site to go back to.

**Keep the switch-over** (`finish()`) closes the way back, once a DNS move has settled (or its settle stopped): the retired row leaves the dashboard, its escrow key held here is retired, and the tab names the old server for its owner to delete at its provider. A switch by the site's DNS records asks the token once more, and puts each record's old TTL back (`DnsRecordMove::restore_ttl()`). A switch by IP swap whose copy's IPv6 is not yet named in reverse DNS asks again (`name_copy_ipv6()`), for an AAAA the owner pointed at the copy after the switch; still unnamed, the tab says to name that address alone with **Set Reverse DNS** (see [Reverse DNS](#reverse-dns)), so the moved IPv4 keeps its name. A container's old row is named instead, to be removed from its host with **Permanently Delete Site**, once its host has held it stopped for 14 days, which proves the domain left rather than asking the unreachable site to approve (see [Removing a container site](#removing-a-container-site-decommission)). After a discard or a kept switch-over, the tab keeps naming the server to delete for a week, with what going back noted (an AAAA record still naming the copy's IPv6). A kept switch-over names the old server Keep named, which the copy records, so removing the old row afterwards changes nothing. A kept switch-over's old container is named on the site's Copy tab for as long as its cleanup is unfinished (`SiteCopyRunner::cleanup_left()`): until it is removed, and then while its host still reports a certificate for its domain, with **Remove it from the host** beside it.

The row swap (`SiteCopySwap`) moves only the machine columns (`SiteCopySwap::MACHINE_COLUMNS`: the agent key and what its agent reports, the host, the SSH fields) the provision links and the escrow rows (`dre_mgn_managed_node_id`: a machine's unlock identity is on its own disk), leaving the site's own columns on the node. The other row is named for what it holds: the site's name with (copy), then (old container) or (old server) once it is retired, and (copy) again on the way back. It is made only while answering the copy's `take_node_id` result (`JobResultProcessor::complete_take_node_id()`, from `AgentChannelEndpoint::handle_result`), which answers `node_id_taken`, and the copy changes its identity only on that answer, so a swap the copy does not hear about cannot happen. The copy's run moves on after the swap, in the same request. The old machine is not told: it goes on signing as the node, with the key that is now the retired row's (and after going back, the copy's machine signs as the node with the copy's row's key). While the switch-over is live, a request that fails against the node it names and verifies against the key of that node's copy's row is that row's (`AgentChannelEndpoint::moved_machine()`; the body's `node_id` is compared with the id signed as, and a job handed out is addressed to that id, the only one the machine accepts a job for), so the old machine still takes a DNS move's forward and, once it settles, its quiet, and the copy's machine its untrust on the way back. No other row or key is tried, and once the switch-over is kept or discarded nothing is.

## Job Types

| Job Type | Description | Destructive |
|----------|-------------|-------------|
| `install_report` | How the node's first-boot install went, as the `install_report` **observe primitive**: whether it finished, how its DNS and certificate steps ended, warnings and errors, and the tail of the install log (`/var/log/stackscript.log`, or cloud-init's), read off the marker lines the installer prints. Covers an install that reached the agent: one that died before the agent was installed, or a machine nobody has paired yet, has no agent to ask and its log is reachable only from the console | No |
| `host_report` | The machine, as the `host_report` **observe primitive** (the script and the four files it reads from its own tree are all verified against the signed manifest before it runs; one that fails refuses the report, by name): failed systemd units, the expected units and their state, fail2ban jails with ban counts, SSH auth failures in the last 24 hours (a count only, never a username or an address), sshd posture as `sshd -T` prints it (password and root login, key and keyboard-interactive login, tries per connection, ports, allowed users and groups, and refused users, where `*` means every account), disk, memory, swap, reboot-required, the modules its kernel never loads against the machine (`never_load`: which of the release's list are loaded anyway, which the machine's file does not refuse, an entry left off because a loaded driver is built on it with that driver's name, and how many the file refuses beyond the list; no other module is named, and no size or address), the kernel's boot id (`boot_id`, a new one each boot), the name the machine runs under (`hostname`, the kernel's: letters, digits, dots and hyphens, or `unknown`), what an older version of the platform left on the machine (`installed_leftovers`: a number for each name on a list compiled into the script, such as the sandboxed-plugin runner's services, program and user, the agent's old run switch, opendkim's key folder, the spam scanner's learning configs, the copies a data root move keeps as its fallback until the data root passes check after a reboot, and installed ImageMagick or GraphicsMagick packages; a pattern answers with how many match and never with a name, `unknown` where the look could not be made; the Overview's Services table shows a **Left from older versions** row only where something is still there, each with what removes it and when), the mail plugin's root helpers (`mail_helpers`: for `joinery-mail-listener`, `joinery-dkim-remove` and `joinery-dkim-add`, whether each is there, whether it is root's alone (it and its folder owned by root, not writable by group or other, not a link), and the version on its own `# Version:` line, kept only as N.N, else `unreadable`; a helper that is not root's alone is never opened; and whether each of the two sudoers files, the relay rule and the signing key rule, is there; `none` where the machine has neither; no line of a helper or a sudoers file is sent; the Overview's Services table shows it as **Mail helpers** and marks a helper that is not root's alone), the machine's own public addresses (`addresses`: `v4` and `v6`, at most 8 each, only those on the interface a default route leaves by; never a private, shared (100.64/10), link-local, temporary or deprecated address, and never one on a tunnel, VPN, bridge or container device (told by the device's name, which is a help only: the public test is what holds); a report that names any replaces the node's `mgn_addresses`), the unattended-upgrades last run, `parser_jail` (one harmless run through the parser jail where its launcher is installed: `ok`, `refused` with the launcher's last line, or `none` on a machine without it, such as a site container host, which never runs a command in a site's container; `plane:parser_jail` opens on a refusal), `php_sandbox` (whether the PHP service runs inside its fence: `fenced`, `not_fenced` with the machine's one-line reason, or `none` in a container or without PHP; the Overview tab shows it as "PHP fence" and it raises nothing), and `script_version`, the script's own version from its first Version line, which a node with no site shows on its Updates tab. `security_pending` (host_report 1.37): from the machine's hourly check (`security_check.sh`, a timer host housekeeping installs on every machine), when it checked and whether it passed, when the package lists were last fetched, and each package a security run would install (from a `-security` pocket or a repository `51joinery-platform-repos` names) with its installed and candidate versions and whether it is critical (PHP, Apache, OpenSSL, PostgreSQL, the kernel), and `docker_series` (host_report 1.55): `{installed, newest, first_seen}` where Docker has a newer release series out than the installed one, which automatic updates do not take, else null; or `none` where the check has not run; `services_needing_restart`: what still runs code an update replaced, from `needrestart` in list-only mode where it is installed, else each of the machine's own binaries `/proc` names `(deleted)` (`JobResultProcessor::host_report_security_pending`, `host_report_services_needing_restart`). On a host that declares a data root, `data_root_script`: `installed_version` (the copy a run's unit starts, `/usr/local/sbin/joinery-data-root`, or `none`), `release_version` (this release's `joinery_data_root.sh`), `mountpoint` (how the folder on the root disk that the data root is mounted over stands, as the host timer recorded it this boot: `locked`, `mode-only`, `holds-files`, `failed` or `unreachable`, `none` where it has not looked yet, `unknown` where the record is not one of those words; the timer looks once a boot and the word stands until the next boot, except `failed` and `unreachable`, which it tries again every minute), and `consumers`, each service the script names as living on the data root (its `CONSUMERS`) with `drop_in` (its `joinery-data-root.conf` drop-in is written) and `installed` (the unit exists here); `none` where the host declares no data root. `data_root_stopped`: a data root stopped by hand (`joinery_data_root.sh stop`), `{at, services}` from `/run/joinery/data-root.stopped`, null while it is not stopped. Where the mail apps gateway is installed, `mail_gateway`: its version, its unit's state, systemd's automatic restarts and how long it has been up, its open connections on 993 and 465, and for each site turned on its mail name, whether a TLS connection under that name reaches an IMAP and a submission greeting (`ok` or `no_answer`), and the days left on its certificate; `none` where it is not installed. On a Docker host the report lists up to 100 site containers (`HOST_REPORT_MAX_SITES`; a multi-tenant host takes 50), read by one `docker inspect` for all of them, and asks every running site at once whether it answers, so a host's report costs its slowest site. Each site container (its name is its `SITENAME`) carries `started_at`, `memory` (`used_bytes` — everything its cgroup holds but the inactive file cache — `peak_bytes`, `limit_bytes`, `oom_kills`), `cpu` (`usage_usec`, `limit_millicores`), `pids` (`current`, `limit`), `net_tx_bytes`, `disk_bytes` and `code_check`, read from the container's cgroup, its network namespace, and one `du -s` over every site's named volumes under the command timeout; a ceiling is a number or `none`. The counters run from `started_at`, so on intake `JobResultProcessor::host_report_container_rates()` compares each container with the report it replaces and stores `since_last` (`seconds`, `cpu_millicores`, `net_tx_bytes`); a container that restarted in between is measured from its start, and the first report, a counter that went backwards or an older node's report has none. `outbound_limits` is the machine's outbound connection limits (`outbound_limits.sh`, the host's `joinery-limits` unit): `state` (`on`, `off`, `refused` with a `reason` code such as `resolver_not_loopback`, `absent` where the machine has none, `none` inside a container, `unknown`; `on` with `reason` `nft_refused` means the last change was refused and the table before it is in force, which the Machine tile says in amber), `since` (when their drop counters began, which is the last boot) and `web_user_dropped`; while `on`, the figures in force: `figures` (the machine's `ceiling_mbit`, a number or `none`, `conn_rate`, `conn_burst`, `open_conns`, and `set_by`, `plane` where this management node set them), `web_ceiling_mbit` (the web server's user's ceiling, lowered where a bare-metal site asked for less) and `sites` (each limited site's four figures in force, after its own run spec and its own lower setting); each site container carries `outbound_dropped`, the packets its limits dropped since then, or `none` where it is not limited. The counters belong to the machine, not the container, so `since_last.outbound_dropped` (and `outbound_limits.dropped_since_last`) is the difference while `since` holds, the count itself when the counters began between the two reports, and absent otherwise. `code_check` is the site's own `config/code_check`, read from its config volume, which each converge writes on a host that refuses unsigned code (`site_housekeeping.sh`): `state` (`ok` or `failed`), `at`, and `failures` (each `kind` — `core`, `plugin`, `theme` or `check` — `name`, `verdict` and `file`). The report lists 20 failures in all, shared by its sites in order; a site that lists fewer than it has also carries `omitted` (how many it left out) and `wrong_release_only` (whether every one of its failures is a release mismatch), which the site code incident reads in place of the list; `none` where the site keeps no such file, `unknown` where its config volume was not found or the file is not in the form the site writes. `host_restrictions` is what the machine refuses its sites, from `/etc/joinery/host_restrictions/restrictions` (`{"unsigned_packages":"refuse"}`): `none` where it has no file, `unknown` where the file is there and cannot be read as written, which the sites read as every restriction on. Inside a container, `memory` is the site's own cgroup out of its limit, or out of the whole server where it has none. The node runs `maintenance_scripts/sysadmin_tools/host_report.sh` from its own tree, verified against the release manifest, with no argv and no stdin; every list and string is capped in the script, so its largest answer (a hundred sites at the longest name, every figure the largest number it can be, each failing its code check) fits the agent's report ceiling of 112 KiB (`ReportOutputBytes`, agent 1.140.0; other script words keep 64 KiB), a fact it cannot read is the string `unknown`, and the plane caps the object again on intake (`JobResultProcessor::sanitise_host_report`) before storing it in `mgn_last_host_report`. Its own word beside `check_status` (the site), stored in its own column; both are queued on the same cadence by the uptime pass | No |
| `site_log` | The last lines of one of the site's own log files, as the `site_log` **observe primitive**: `file` from a closed list compiled into the agent (`error`, `cron_scheduled_tasks`, `joinery_ai_worker`, `install_executor`, `follow_main`, `access`, resolving under the site's `logs/` directory; `host_converger`, resolving where `install_host_converger.sh` points the converger's unit: `/var/log/joinery/host_converger.<site>.log` on a host, `/var/lib/joinery/sites/<site>/host_converger.log` in a site container, and on a host with a data root, whose unit logs to the journal, no file at all but `journal: true`, read with `unit_journal joinery-host-converger`; `agent`, the agent's own log file `/var/log/joinery-agent.log`, which exists where the agent runs under a site container's keepalive and holds its starts, joins, self-updates, the keepalive's restarts, its stacks when it was aborted, and each job's number, word and outcome; for a job that failed or was refused it holds the error text, which can quote a parameter or a line of a command's error output, never a job's full parameters or its result; the file is not cleared on a move, so it can hold lines from under a previous management node; and on a host, where the agent is a systemd unit, `journal: true`, read with `unit_journal joinery-agent`; plus `postgresql`, which resolves to the newest `postgresql-*-main.log` in `/var/log/postgresql` — the one directory outside the site tree this word reaches, and the only place a node records a connection dying or a write being refused. An error line there can carry the statement that failed and the values bound to it, which is the same grade of exposure as the site's own error log: behind the same switch, redacted by the same redactor, capped the same way. ), `previous` to read the most recent rotation instead of the current file (never a compressed one), `lines` 1 to 200. The node tails the file byte-bounded, redacts it, and returns `{file, previous, present, size_bytes, modified_time, lines_returned, truncated, text}`; a file the site does not have is `present: false`, not an error. `follow_main` is the pull log `dev_tools/follow_main.sh` writes on a box that follows git main (each pull, each library install from `composer.lock`, each `update_database` that ran or FAILED); anywhere else it is `present: false` (agent 1.131.0+, offered per value through `SITE_LOG_VALUE_MIN_AGENT_VERSION`). `root_scripts` is `/var/lib/joinery/sites/<site>/unlisted_root_scripts.log`, the list `RootEntry` keeps of scripts root started that are not on its list of tools, a time and a path per line (agent 1.146.0+, offered per value the same way). The access log (agent 1.93.0+; the plane offers it per value, `SITE_LOG_ACCESS_MIN_AGENT_VERSION`) is never returned as written: the node parses each line (Apache's `combined`, or the site vhost's own format, which adds the request's duration in microseconds after the byte count) and rebuilds it as `[time] METHOD PATH STATUS BYTES DURATION_US`, dropping the client address, Referer, user agent and query string, turning any path segment outside letters, digits, `-`, `_`, `.` and 64 characters, or one of 20 or more characters with letters and at least two digits (a token's look), into `<cut>`, and cutting everything after `/s/` (a share link's token is its capability); a line that does not parse is counted in `unparsed_lines`, never carried. Refused on the node while the owner's `agent_log_access` switch is off. Primitive only; the plane mirrors the list in `JobCommandBuilder::SITE_LOG_FILES` so the picker offers what the node accepts | No |
| `site_log_count` | How many times each of a compiled list of problem markers appears in the site's error log and its scheduled-task log since a time, as the `site_log_count` **observe primitive**: `since` (unix seconds) is its only parameter. The markers are compiled into the agent and mirrored in `JobCommandBuilder::SITE_LOG_COUNT_MARKERS`: `serve.php` missing (`Failed opening required`), `Primary script unknown`, `Permission denied`, `PHP Fatal error`, a logged `CRITICAL` or `ERROR`, `Undefined column`, `TRANSACTION_LEFT_OPEN`, `[GET_WRITE]`, `[GET_MUTATION]`, mail sent unsigned (`dkim_unsigned`: MailboxDkimSigner's `leaving UNSIGNED`), a DNS read falling back to the system resolver (`authoritative_dns_fallback`: `AuthoritativeDns::FALLBACK_LOG_PREFIX`) and a DNS record write failing (`dns_reconciler_failed`: `DnsReconciler::FAILURE_LOG_PREFIX`). Two logs, because PHP writes to whichever its process has: a web request's line reaches `error.log`, and anything run from cron (a queued send, a scheduled publish) writes to the runner's stderr, which the site's cron entry appends to `cron_scheduled_tasks.log` as bare lines between the runner's own UTC-stamped ones; a bare line counts at the time of the stamped line before it. For each log the node reads the current file, then `.1`, then `.N.gz`, newest first, until it reaches a line at or before `since` (at most 15 files per log, 1 GiB in all), and returns per marker its count across both logs, first and last time and at most three redacted sample lines, with `covers_since` (both logs reached `since`; a site with no scheduled-task log has nothing there to miss), `covered_from`, `not_covered` naming the log that fell short and why, and `logs` with each log's own coverage. This is how a check after an upgrade asks whether something appeared since then: `site_log`'s last 200 lines stop short of the upgrade on a busy site, and this word says so instead of answering from part of the window. The Logs box offers it as **Count problem lines**; the job page shows the counts under a line saying whether they cover the window. Refused on the node while the owner's `agent_log_access` switch is off; its samples age out with the other log excerpts. Primitive only | No |
| `log_table_tail` | The newest rows of one of the site's own log tables, as the `log_table_tail` **observe primitive**: `table` from a closed list (`logins`, `requests`, `events`, `form_errors`, `webhooks`, `errors`), `rows` 1 to 200. The node runs a compiled query per table with a compiled column list — no SQL, table or column name crosses the wire, and the member's IP address, the submitted form, the webhook's raw payload and an error's stack trace are not in any list — orders by the table's time column, redacts every text value, and returns `{table, rows_returned, columns, rows, truncated}`, adding rows until 48 KiB. Two optional parameters (agent 1.113.0+; the plane sends them only to an agent that has them, `JobCommandBuilder::LOG_FILTER_AGENT`): `hours` 1 to 168 reads only that many hours back on any table, and `event`, on `events` only, narrows it to one compiled kind of event — `vault_windows` (the vault's `vault_window_opened` and `vault_window_closed` rows), or either alone. An event read may return 1 to 1000 rows in 160 KiB; without an event the ceiling stays 200. Both are echoed in the result. `errors` is the site's own error table (agent 1.127.0+, `JobCommandBuilder::LOG_ERRORS_AGENT`; an older agent is not offered it): when, level, code, the message cut to 500 characters on the node, the file and line it names and the page, never the stack trace or the description. An optional `kind`, on `errors` only, narrows it to one compiled condition — `script_policy` (what visitors' browsers said the strict script policy refused, the rows `CspReport` writes), `database` or `exceptions` — and is echoed in the result (`LOG_ERROR_KINDS`). The node page's **Script policy refusals (7 days)** button asks for the first. The same three kinds are counted over the last 24 hours in `check_status` as `errors_24h` (numbers only), shown on the node's Overview as **Errors (24 h)**. `check_status` also counts the site's scheduled tasks as `cron_health` (agent 1.150.1+): how many are switched on, failed on their last run, have never run, or have lost their code, as four numbers and never a task's name or message, shown on the Overview as **Site tasks**, in amber when one failed or lost its code. `outbox` (agent 1.139.0+, `LOG_WINDOW_AGENT`) is the site's outgoing mail: when, which template, to which domain, never an address, subject or body, never members' own mail. `mailbox_outcomes` and `mailbox_reports` (agent 1.141.0+, `LOG_MAILBOX_AGENT`; refused in words on a site without the mailbox log) read the mailbox's transaction log without a line about any member's message: the first counts messages per hour, receiving domain and outcome; the second lists the delivery reports filed (when, the reporter's domain, the receiving domain, the filing note cut to 300 characters with addresses masked). The node page's **Vault windows (24 h)** button runs the vault read, and the job page pairs each close with its open and counts them (`VaultWindowHistory`, reading the notes with `VaultAudit::parseNote()`): where each key was held (the unseal daemon or the PHP pool, a pool window the daemon's silence sent there marked), how it opened, why and when it ended, and how many opens the daemon served for it ([Sealed Vault § The audit log](../../../docs/sealed_vault.md#the-audit-log)). Refused on the node while `agent_log_access` is off. Primitive only; mirrored in `JobCommandBuilder::LOG_TABLES` and `LOG_EVENTS` | No `table: installs` (agent 1.149.4, `LOG_INSTALLS_AGENT`) is the site's own install history, `rin_release_installs`: each update it ran, the version it came from and went to, its outcome (`installed`, `rolled_back`, `refused`, `stopped`) and the reason cut to 500 characters in the query and redacted as every row is. The commit and release-log columns are not selected. A site whose release keeps no history is refused in words. |
| `unit_journal` | Why one unit is in the state it is in, as the `unit_journal` **observe primitive**: `unit` from a closed list compiled into the agent (the four expected units bar sshd; the agent itself; the housekeeping units `man-db`, `unattended-upgrades`, `logrotate`, `apt-daily`, `apt-daily-upgrade`, `fstrim`, `e2scrub_all`; the mail apps gateway, `joinery-mail-gateway`; the host converger, `joinery-host-converger`; and the platform's own timed services, `joinery-security-check`, `joinery-package-fix-auto`, `joinery-site-refresh` and `joinery-limits`, from agent 1.156.4: `UNIT_JOURNAL_UNIT_MIN_AGENT`), `lines` 1 to 200. The node runs `maintenance_scripts/sysadmin_tools/unit_journal.sh` from its own tree, verified against the release manifest, and returns `{unit, load_state, active_state, sub_state, result, exit_status, last_run_unix, lines_requested, lines_returned, journal}` — `result` and `exit_status` are usually the whole answer. The script re-validates the unit against its own copy of the list, and the agent masks the journal, as every script word's output, before it leaves the machine (`primitives/mask.go`). sshd is deliberately not on the list: that journal is who connected and from where, which `host_report` counts and refuses to quote. Refused on the node while the owner's `agent_log_access` switch is off. Primitive only; mirrored in `JobCommandBuilder::UNIT_JOURNAL_UNITS` | No From agent 1.149.4 it also takes a window, as two integers and never a time: `ago_minutes` (0 to 10080, where the window ends, counted back from now) and `window_minutes` (1 to 60); the node computes both ends in seconds and answers the first `lines` lines of the window with `window` (`start_unix`, `end_unix`, `lines`: how many the whole window holds). `count` names one of three markers compiled into the script (`not_run`, `installer_failed`, `exit_70`; `UNIT_JOURNAL_COUNT_MARKERS`) and answers one number over a window of up to 10080 minutes, with no line. `build_unit_journal` refuses an older agent by name (`UNIT_JOURNAL_WINDOW_MIN_AGENT_VERSION`), and a node whose release predates the window answers the newest lines to any question, which `process_unit_journal` records as `window_not_applied` and does not show as the window's lines. |
| `site_converger` | Whether one of a machine's site containers has a running host converger, as the `site_converger` **observe primitive** (agent 1.98.0, machine): `site` (a container on that machine whose `SITENAME` is its name) and `lines`. Returns the converger's last run and outcome, whether its stamp is there, the site's code check, whether the container carries the converger's cron entry and has cron running, and the last lines of its converger log, read from the site's own volumes and its running root's `/etc/cron.d`. A link or a bind mount is never read. Behind the named site's own log-access switch, which the machine reads from that site's database (agent 1.102.0); the machine's switch is not consulted. The node redacts the log before it leaves. Offered on the Diagnostics tab, in the Site containers box, as **Read site converger**. |
| `reset_failed_unit` | Clear systemd's failed record for one unit, as the `reset_failed_unit` **operate primitive** (agent 1.41.0+): `unit` from the same closed list as `unit_journal`, or one of cloud-init's five stage services (`cloud-init-local`, `cloud-init-network`, `cloud-init-main`, `cloud-config`, `cloud-final`; `CLEAR_ONLY_UNITS`, agent 1.150.7+), which a server the platform made can show failed after a power cycle. Those five are cleared and never read: a cloud-init journal can hold a generated password and the authorised keys, so the node page offers Clear for them and no Why?, and its confirmation says that clearing does not run the server's first setup again and when such a record is expected. The node runs `maintenance_scripts/sysadmin_tools/reset_failed_unit.sh`, verified against the release manifest, which re-validates the unit against its own copy of the list, runs `systemctl reset-failed <unit>.service` — never without a unit, which would clear every unit on the machine — and returns `{unit, before, reset, after}`, each state being `{active_state, sub_state, result}`. It clears a record and changes nothing running: a unit that is still broken fails again on its next start, and the next host report names it again. No log-access switch: it reads nothing. Deliberately not part of `host_converge`, because clearing a failure is a choice, not housekeeping. Primitive only | No |
| `install_security_updates` | Install now the updates the machine's own automatic-update policy allows, as the `install_security_updates` **operate primitive** (agent 1.87.0+): the packages its nightly unattended-upgrades run would take (Ubuntu's security pocket, and the outside PHP and PostgreSQL repositories `host_housekeeping.sh` names), never a general upgrade, never a package or option from the wire, and never a reboot. **No parameters**. The node runs `maintenance_scripts/sysadmin_tools/install_security_updates.sh`, verified against the release manifest, which waits up to ten minutes for another package run, converges the release's package fixes ahead of Ubuntu outside a container (`install_package_fixes.sh converge`, as the hourly check does, so a fix whose download failed is fetched and pinned first), refreshes the package lists, runs `unattended-upgrade`, and returns `{outcome, reason, apt_update, upgrade_exit, upgraded, upgraded_count, truncated, reboot_required, services_needing_restart, repaired, reloaded, still_on_old_code}`: `outcome` one of `installed`, `nothing_to_install`, `failed`, `busy`, `unavailable`; `upgraded` each package that changed as `{package, from, to}` (`from` empty for a new one), at most 200; `services_needing_restart` from `needrestart` in list-only mode, or `unknown` without it. A package's own scripts restart the service they replace where systemd runs it; afterwards every php-fpm master still running a binary an update replaced (`/proc/PID/exe` `(deleted)`, as in a site container, which has no systemd) is reloaded with USR2, which re-executes it without dropping a request: `reloaded` and `still_on_old_code` name the binaries. A package run left half done (`dpkg --audit`) is finished first with `apt-get -f install`, which names no package (`repaired`). A run that installed anything queues a `host_report`, so the Machine card shows a pending reboot. A machine word: the support bundle carries the script. In a site container, what it installs lasts until the container is recreated on a fresh image. Offered as **Install security updates now** beside when security updates last ran, and on a site container in its **PHP** card | No |
| `refresh_site_containers` | Start a container host's nightly replacement of its site containers now, as the `refresh_site_containers` **operate primitive** (agent 1.88.0+). **No parameters**: which sites are due is the host's own reading. The node runs `maintenance_scripts/install_tools/site_refresh.sh start`, verified against the release manifest, which starts `joinery-site-refresh.service` (the service the nightly timer starts, so the run keeps its own bounds, lock and log) and returns one line: started, already under way, or refused where the timer is not installed or is off. The run checks the base, builds it fresh when Ubuntu has a security fix for it, then replaces each due site one at a time (`installation.md`, *When Ubuntu ships a fix*). A run started queues a `host_report`, whose `site_refresh.running` shows it under way; what it replaced is in the next report. A machine word: the support bundle carries the script. Offered as **Refresh now** beside the site containers' OS line | No |
| `largest_files` | This site's biggest files, as the `largest_files` **observe primitive** (agent 1.100.0): no parameters. Returns the twenty-five files of a megabyte or more in the site tree and the site's data-root folder (`/srv/joinery/sites/<site>`, walked from its own top), biggest first, each with which tree it is under, its path, size and day, and the count and bytes of every file walked. `config/` is never walked and no file is opened; `find -xdev` under nice and ionice. Behind the owner's log switch (`assert_log_access`), because a file name can say what somebody stored, and redacted on the node. Diagnostics, The machine: **Biggest files**, offered where log access is on; the job page lists them. Not a machine word: a host with no site has none to walk. |
| `relay_status` | This site's view of its mail relay, as the `relay_status` **observe primitive** (agent 1.101.0+), from the Mailbox plugin's `RelayStatusReport::status()`: the version the relay last reported and how it stands against the one this site ships, whether it seals for browsers and to post-quantum keys, its last health answer (state, reason, failure class, mail queue depth, sole tenant, when), the last Test Relay Health and its leak-test message, the map's push count and time and the last map check (when, success, skipped or error, and a fixed reason code such as `unchanged`, `rejected` or `unreachable`, recorded by `RelayMapSync::push` on every attempt), the last pull, the last pull that emptied the relay, held mail and any pickup alarm, the transport key's kind (X-Wing, malformed or none) and generation, and mail stored in the last hour and day. `{"mailbox":"inactive"}` where the plugin is off; `relay: none` with the mail counts where no relay is enabled. **No parameters**; `maintenance_scripts/sysadmin_tools/relay_status.php`. Never an address, a name, a key or the relay's free text; the relay itself is not asked, and the map is not rebuilt (building it can mint a transport key) | No |
| `disk_usage` | Where the disk went, as the `disk_usage` **observe primitive**: the filesystem's used, total and available bytes, the site tree's biggest directories to depth two (twenty at most, biggest first, paths relative to the tree), and one total each for a compiled list of machine directories (`/var/log`, `/var/lib/postgresql`, `/var/cache`, `/var/backups`, `/var/lib/docker`, `/var/lib/containers`, `/var/lib/joinery`, `/var/lib/joinery-jail`, the two build folders `/var/lib/joinery-package-fixes-build` and `/var/lib/joinery-site-engine-build`, `/var/lib/snapd`, `/var/lib/apt`, `/var/lib/dpkg`, `/var/lib/rspamd`, then the rest of the main disk by its top folders: `/usr`, `/boot`, `/var/lib`, `/var/www`, `/var/spool`, `/var/tmp`, `/root`, `/home`, `/opt`, `/srv`, `/snap`). `var_lib_other_bytes` is what `/var/lib` holds outside every folder named there, as one figure: no folder under `/var/lib` is read for names, since software the owner installed keeps one there too. On a host with a data root, `data_root` carries its figures and tree and `image`: the space a file-backed data root's file (`/srv/joinery.img`, and no other path) holds on the main disk, which is what `/srv` counts, beside what is used inside it; `none` for any other backing. **No parameters** — the tree comes from the script's own location and the machine list is compiled in — and **sizes only**: a directory name and a byte count, never a file name, a count, a time or an owner. `du -x` so a walk never leaves the filesystem, under `nice` and `ionice` because walking a large tree on a small box costs the machine something; a walk that could not read everything reports `partial: true` rather than a total that is quietly too small. No log-access switch: it reads no log and no content | No |
| `listening_sockets` | What the machine listens on, as the `listening_sockets` **observe primitive** (agent 1.76.0+): each TCP socket that listens and UDP socket that is bound, with its protocol, family (`ipv4`, `ipv6`, or `any` for `*`), address, port, the program that holds it and the systemd unit its cgroup names. **No parameters**, at most 100 rows (`truncated` says when there were more), never a connection, a remote address, a pid or a command line. `maintenance_scripts/sysadmin_tools/listening_sockets.sh`, verified against the release manifest; inside a site container it answers for the container's own network. The job page lists them; `JobResultProcessor::sanitise_listening_sockets()` keeps only rows whose address is an address and whose port is a port | No |
| `never_do_check` | The never-do list, as the `never_do_check` **observe primitive** (agent 1.106.0+), asked of every machine every five minutes. **No parameters.** `maintenance_scripts/sysadmin_tools/never_do_check.sh` reports findings (setuid and setgid programs no package installed or changed, extra uid-0 accounts, kernel taint, programs in scratch directories or memory, root programs whose file is gone, ld.so.preload libraries packaged or not) and an inventory (SSH key fingerprints, login accounts, sudoers, unpackaged unit and cron files, listening TCP ports, login-log inode and size). The result is folded into the node by `NeverDoCheck` and the job keeps counts only; see **The never-do check** |
| `net_health` | Whether the machine is dropping packets or connections, as the `net_health` **observe primitive** (agent 1.93.0+). **No parameters.** `maintenance_scripts/sysadmin_tools/net_health.sh` reads the kernel's counters twice, ten seconds apart, and reports each as its total since boot and its change over the interval: accept-queue overflows and drops, SYN-queue drops, backlog drops, retransmission timeouts and aborts, segments sent again, failed attempts and resets, packets the kernel dropped for want of CPU time (`softnet_stat`), and packets the default-route interfaces dropped or missed; a counter the kernel lacks is left out, never 0. Also the connection table (`nf_conntrack_count` of `_max`, or `absent`), the connections on ports 80 and 443 by TCP state, and each web listener's queue against its limit. Counts only: never a remote address, another port or a process. Host only: inside a site container it refuses (`refused: container`, exit 2), because a container's network is not where its edge connects, and the plane refuses a container site's node before asking. `JobResultProcessor::sanitise_net_health()` keeps the named counters and adds a verdict line (*No packets or connections dropped in the last 10 s*, or what is dropping); the job page shows it above the counters | No |
| `web_workers` | Whether the web tier is out of workers, as the `web_workers` **observe primitive** (agent 1.93.0+). **No parameters**: its one argument is the site's own domain, which the agent reads from the site's config (`ExecEnv.SiteDomain`), never from the wire. `maintenance_scripts/sysadmin_tools/web_workers.sh` asks two status pages the site vhost answers to local callers only (`default_virtualhost.conf` 2.10), over https and then http, with the site's name pinned to 127.0.0.1: Apache's `/server-status?auto` (busy, idle, slots, the scoreboard by state) and PHP-FPM's `/fpm-status?json` from its own status listener (`pm.status_listen = /run/php/joinery-fpm-status.sock`, written by host housekeeping): active, idle, the listen queue (requests waiting for a worker), the most waiting, how often the ceiling was reached, and `slow_requests`, how many requests ran past the pool's slow-request time since PHP started. It adds the pool's configured ceiling (`pm.max_children` from the active PHP version's pool files), its kill timeout (`request_terminate_timeout` in seconds, 0 where none is set; the verdict names one under 300 s, since it can cut off an AI model call partway), its slow-request time (`slowlog_seconds`, from `request_slowlog_timeout`; 0 where none is set, in which case the pool counts no slow request and the job page says so; the slow log itself is never opened) and how often PHP-FPM's log says the ceiling was hit in the last day. `requests_24h` counts the last day's requests from the durations in the site's own access log (`logs/access.log` and its first rotation, found from the script's own place): `total`, `untimed` (lines with no duration) and `over_1s`, `over_10s`, `over_30s`, which nest. From a line it reads the time stamp and the duration and keeps nothing else; no line leaves the node. A duration runs until the last byte is sent, so it is every request, a large download to a slow visitor included. The log is the web user's and its lines hold visitors' words, so only a regular file in a real folder is opened, under a timeout, the newest 64 MiB of each at most (`capped` says the count may be of part of the day: nothing read was older than a day, and a file was cut or an older rotation is there); the site can forge its own counts, so it is a diagnostic and never the base of an alarm or a bill. `unknown` when it could not be counted. `apache_modules` names the modules Apache loads on the machine (from `apache2ctl -M`, names only, on a machine with no site too), and the job page says whether the HTTP/2 module is among them. Never `?full`, which lists each worker's request; only named numbers pass. On a machine with no site, apache and fpm are `not_reported`; a status page that does not answer is `unknown`. Asked wherever the site's PHP runs: a container site's own node for its container | No |
| `quiet_check` | Whether anyone is busy on the machine right now, as the `quiet_check` **observe primitive** (agent 1.133.0+). **No parameters**: its one argument is the site root, which the agent reads from its own config; the 15-minute window is fixed in `maintenance_scripts/sysadmin_tools/quiet_check.sh`. Busy, each named: someone logged in (`who`), a site session carrying a signed-in user changed in the window, a POST, PUT, PATCH or DELETE from a browser in the site's access log (never an agent's `/api/v1/agent/` call), dpkg or apt running, the installers' or data root lock held, a scheduled task run still going after two minutes (the task that asks runs in one), a backup, container replacement, update run or data root run among the processes, a database query running over 5 seconds (counted by the agent over its own database connection from 1.134.0; an older agent's script asks psql as postgres, which the local password rule refuses, so it reads unknown), an authenticated mail submission. Browser page views are counted (`visits`) and never busy. A signal that applies and cannot be read is `unknown` and busy; one that does not apply is `not_reported`. Counts only. The Reboot When Quiet task asks it; `JobResultProcessor::sanitise_quiet_check()` keeps the answer | No |
| `request_publish` | Have a management node republish the release it runs and roll it out to its own nodes, as the `request_publish` **operate primitive** (agent 1.151.0+). One parameter, `deploy`: `none`, `first` or `all`. No version, notes or node list travels. Queued by a rollout for a node that is itself a management node (see *Staged rollout*) | Primitive only | No |
| `rollout_status` | Where a management node's own rollout of a release stands, as the `rollout_status` **observe primitive** (agent 1.151.0+). One parameter, `version`. Answers a status word, four counts and a reason word | Primitive only | No |
| `site_validations` | The site's settings checks, as the `site_validations` **observe primitive** (agent 1.150.2+), run as the web user. **No parameters.** `maintenance_scripts/sysadmin_tools/site_validations.php` runs every check the site's Run All Validations buttons run (`SiteValidations`: each Stripe key and webhook endpoint, live and test, the signing secrets, each PayPal credential, the mail services and the From domain's records, Composer, and on a node that sells hosting whether an order can be fulfilled) and prints one `VALIDATIONS=` line: per check an id, a status (`pass`, `warn`, `fail`, `skip`), a reason word and detail words, each from the site release's own declared lists (a row with anything else leaves as `fail` / `error`); never a key, account id, domain or message. The script discards everything else the site prints or logs. Not configured is `skip`; a network fault is `unreachable`. Each provider call is a read with the site's own keys, so `ObserveWordAsk` asks it of a node at most once in ten minutes: a second ask, the Diagnostics tab's **Validations** button included, gets the last job. Here each word is held to its shape only (`SiteValidationsResult`), and the job page shows the checks failures first, each with the settings page that owns it. Not offered to the support desk. |
| `site_state_report` | What every site state directory on the machine holds, as the `site_state_report` **observe primitive** (agent 1.86.0+), **no parameters**: each directory under `/etc/joinery/sites` (a bare-metal site's own, a container's own inside it, and on a host the host's side of each container site) with every record in it to three levels, by name, kind, size, mode, whether root owns it and when it last changed, at most 100 sites and 64 records each (`truncated` says when it cut the answer short). It reads the first line of the plain records alone (`state`, `copy_of`, `forward`, and a host's `quiet` and `idblock`), and prints it only when it is at most 64 bytes of letters, digits, spaces and `._:-`; the look secret, run spec, source key, vouched runs and history are named and sized, never read, and a link is reported as one, never followed. On a machine with a site it also gives the agent's own reading of it (`reading`: live, a dormant copy of which node, or frozen for a switch-over), the one that decides which words run. A record a clearing should have removed (a kept copy's `copy_of`) shows here. Offered under **Machine** on Overview as **Site state records**; the job page lists each site's records. `JobCommandBuilder::build_site_state_report()` | No |
| `container_inventory` | Every container on a machine, as the `container_inventory` **observe primitive** (agent 1.76.0+): its name, `install_sh` (install.sh made it: its name is a plain site name and its `SITENAME` is its name, the rule removing, holding and restarting a site keep), its image, state, mounts (each its type and, for a volume, the volume's name; a bind's source is never read) and `run_spec` (whether `/etc/joinery/sites/{name}/run_spec` exists). For a site install.sh made it also gives `packages`, the installed version of each source a package fix can cover in the site base (php8.5, openssl, apache2, postgresql-18; null where not installed, `unknown` while it is not running), read from the container's dpkg status through `/proc/PID/root` with nothing run inside it, and `base_fixes`, its image's `joinery.package_fixes` label; the job page's Packages column marks our builds. **No parameters**; one `ps` and one `inspect` on the engine this host's sites run on (`install_tools/_site_engine.sh`: the site container engine, Podman, where it is installed, else Docker; named in `engine`), whose template filters the environment to `SITENAME` inside the engine. Podman's `localhost/NAME` image is reported as `NAME`, as install.sh gave it. A name that is not a plain word is listed reduced and never inspected. `containers` is `none` without the engine and `unknown` when it does not answer; the list is held under its own byte budget (`truncated`). Its own word rather than keys in `host_report`, whose hundred sites already fill most of the report's ceiling. The job page marks each container install.sh did not make: nothing on this management node touches it | No |
| `reboot_machine` | Reboot the machine, as the `reboot_machine` **operate primitive** (agent 1.76.0+): **no parameters**; `maintenance_scripts/sysadmin_tools/reboot_machine.sh` schedules `systemctl reboot` twenty seconds out on a transient systemd timer (`joinery-reboot-machine`), so the job reports first, and reports a reboot already scheduled rather than adding one. It refuses, with a code and a sentence and nothing scheduled, in a site container (`container`), with no systemd (`no_systemd`), while an encryption, its undo or a re-key of the data root runs (`data_root_run`), on an encrypted data root that names no escrow holder (`no_escrow`: the boot would wait for its recovery key), while dpkg or apt runs (`packages`), and while the host's installers or the data root script hold their lock past thirty seconds (`installers`). This management node refuses the first, third and fourth itself before queuing (`JobCommandBuilder::reboot_refusal()`). The result keeps `boot_id_before`; until a host report carries a different boot id the uptime pass asks for one every `RunNodeUptimeChecks::REBOOT_REFRESH_SECONDS` (two minutes), and that report records `came_back_at` on the job (`JobResultProcessor::reboot_seen()`). It loses no data, so it is operate, not destructive | No |

| `mailbox_status` | The site's mailbox, as the `mailbox_status` **observe primitive**, run as the web user. **With no domain:** whether members' spam corrections reach the spam filter, counts only, from the Mailbox plugin's `SpamLearning::status()` (rows marked spam or not spam in the last seven days, split into taught, waiting for the keyless pass, waiting for their owner's window, and never taught because they were polled over IMAP; the corpus's token count, its newest token and the spam and good messages it has learned from; whether filing and learning are on), and the site's hosted mail domains, each enabled or not and protected or not. **With `domain`,** one of those: its Setup rows from the read-only check engine (id, status, severity, label, and which kinds of fix Setup offers for the row: `fix` holds words from `action`, `command`, `dns_record`, `link`, `text`, or `none`, and `fix_action` a button's compiled name; the job page shows them in a third column; never a command's text, a record's value or a link), what that engine did not ask, its send-protection flags, its DNS read on the node beside the zone's own nameservers, and how its mail left (`MailSendOutcome`); see the Mailbox plugin's *The read-only check engine*. A domain the site does not host is refused before any lookup. An agent that still reports `spam_learning_status`, the word this one widened, is sent that for the no-domain answer. `{"mailbox":"inactive"}` where the plugin is off. `maintenance_scripts/sysadmin_tools/mailbox_status.php`. Each domain in the no-domain answer carries arrival counts over the Accounts badge's own address list (`mailbox_setup_hint_addresses()`), its mailboxes only: `catch_all` (it takes mail for addresses with no mailbox, which is not counted), `unmatched` (what mail for an address nobody created gets, one word from `InboundEmailDomain::unmatched_policy()`: `store`, `forward`, `forward_unconfirmed`, `refuse` or `drop`; never the catch-all address), `mailboxes` (enabled), `mailboxes_never_received`, `received_7d`, `last_received_time` (to the minute), `arrivals` (`read`, or `unreadable` with the three counts null, never a zero) and `capped` (only the first 1,000 mailboxes asked about); the job page reads them as "no mail has reached N of M mailboxes". In a domain answer each nameserver row (`AuthoritativeDns::probe()`) carries `reason` (null on a clean answer, else `no_reply`, `not_response`, `truncated`, `not_authoritative`, `error_code`, `malformed` or `cname`) and `ms`, the wall time of that one query; every nameserver that gave `no_reply` is not asked again for the domain's later names, however many the zone has, and its rows there repeat it with `ms` null and `skipped_after` naming the record it fell silent on. The first six silent servers each get one empty TCP connection to port 53 (`tcp_53`: `open`, `closed` (refused at once), `unreachable` (this machine has no route to it, as for every IPv6 address on a machine with no IPv6), `timeout`, or `skipped` for a loopback, private, link-local, shared or unique-local address, IPv4 or IPv6), so TCP open with UDP silent reads as this machine's UDP to port 53 being dropped. The job page words each as "nothing came back in 2000 ms (TCP 53 open)", "failed at once (3 ms)" or "this machine has no route to it". Never a subject, a sender, an address, a row id or a key | No |
| `kernel_module` | Whether ONE named kernel module is loaded on the machine, as the `kernel_module` **observe primitive** (agent 1.152.0+): `module` is a kernel module's name (letters, digits, `_` and `-`, at most 64; `-` is read as `_`). The answer is `loaded`, `built_in` (compiled into the running kernel, so never loaded and never refusable), `available` (the running kernel has it as a file it could load), `holder_count` (the kernel's own count: sockets and files as well as modules), `holders` (the loaded modules built on it, at most 16, then `more`), and `refused` (the machine's `joinery-rare-modules.conf` names it). It answers "does any machine use this module" before the module joins the list the kernel never loads. Never a list of what is loaded, another module, a size, a state, a parameter or a load address; `/proc/modules` is not a `file_head` file for that reason. Inside a container it reads nothing and says `container`: the kernel there is the host's. It asks no leave of the owner's log-access switch: a module's name holds no personal information. `maintenance_scripts/sysadmin_tools/kernel_module.sh`, verified against the release manifest and carried in the support bundle. Asked from the Diagnostics tab (**Kernel module**) or `ask_node`; the job page says it in a sentence; `JobResultProcessor::sanitise_kernel_module()` keeps yes or no, counts and pattern-checked names | No |
| `top_processes` | What is using the machine's processor and memory right now, as the `top_processes` **observe primitive** (agent 1.153.0+), which takes nothing. The script reads every process and every systemd unit, waits three seconds and reads them again. The answer is `cpus`, `load`, `window_ms`, `cpu` (where the whole machine's processor time went over the window, in percent: `user_pct`, `system_pct`, `iowait_pct` for waiting on the disk, `steal_pct` for time the machine's own host gave to someone else, `idle_pct`), `memory` (`total_kb`, `available_kb`, `swap_total_kb`, `swap_free_kb`), `by_cpu` (the ten processes that used the most processor in the window) and `by_memory` (the ten holding the most memory), each row `name`, `user`, `unit`, `cpu_pct` (a share of one processor, so 200 is two), `rss_kb` and `age_seconds`; `units` (the five systemd units that used the most, each with everything under it, which is what names a compile made of hundreds of short processes); and `oom` (what the kernel killed for memory in the last seven days: `count`, and the last ten `kills` with `at`, `name`, `unit` and `rss_kb`; `read` false where the journal cannot be read). `name` is the program's short name as the kernel keeps it (15 characters), `unit` its systemd unit or `-` (a login session is `session.scope`, without its number), `user` a system account's name or `uid N` for any account numbered 1000 or above. The script's own process is left out. Never a command line or an argument, an environment, a working directory, an open file or a process number, and no other line of the journal: the kernel's own two lines for a kill are all that is read. Inside a container the processes are the container's own (`container` true) and the kill record, which is its host's, is not read. It asks no leave of the owner's log-access switch: a program's short name holds no personal information. `maintenance_scripts/sysadmin_tools/top_processes.sh`, verified against the release manifest and carried in the support bundle. Asked from the Diagnostics tab (**Busiest programs**) or `ask_node`; the job page gives a verdict line, then the units, the two lists and the kills; `JobResultProcessor::sanitise_top_processes()` keeps numbers and names of the script's safe set, and caps each list | No |
| `php_sandbox_status` | The state of the machine's PHP fence and of start-up binding, as the `php_sandbox_status` **observe primitive** (agent 1.155.0+), which takes nothing. The answer is `state` (`fenced`, `not_fenced`, `none`) and `reason`, `binding` (`startup`, `any_page`, `none`) and `binding_reason`, `off_switch`, `failed` and `binding_failed` (a failed proof's `release` and `reason`, or null), `silent` and `binding_silent` (site folders that have not proved themselves), `php_started`, and `refusals` (per site folder, a count of the error-log lines since PHP last started that say a write was refused). No log line leaves the machine, so it asks no leave of the log-access switch. The Overview tab's **Fence details** button. |
| `mail_log_summary` | What this machine's own Postfix did with mail sent to the site, as the `mail_log_summary` **observe primitive** (agent 1.136.0+), run as root behind the owner's log-access switch, on a machine with a site (not a machine word): `hours` 1 to 168, default 24. `maintenance_scripts/sysadmin_tools/mail_log_summary.php`, verified against the release manifest, reads `journalctl -o json` for the Postfix identifiers this install logs under (six hours further back than asked, so a delivery whose `client=` line came earlier is still known to be inbound; at most 50,000 entries, `truncated` past that), joins lines by queue id to `removed`, and counts only mail from a non-loopback client, one outcome per recipient at its last status in the window. It returns `{hours, covers_from, covers_window, connections, dropped_connections, counts: {delivered, deferred, handler_refused, expired, refused: {blocklist, relay_denied, unknown_recipient, lookup_failure, tls, other}, blocklist_matched: {client, helo, sender, other}}, recent, truncated}`: `delivered` is status=sent through the `joinery` pipe, `handler_refused` the delivery handler's refusal (bounced through the pipe), `expired` a recipient Postfix gave up on at the queue lifetime, `deferred` a recipient waiting for a retry at the end of the window; a refusal is matched on Postfix's own reject text, never the remote reply in it, and a blocklist refusal's `matched` is which check listed it (`client` the sending server's address, `helo` its greeting name, `sender` the sender's domain, else `other`), read from the class words Postfix writes before the name it looked up, never the name; `dropped_connections` are connections that hung up with no queue id (scanners, not refusals). `recent` is the newest 20 outcomes, each a minute time, the outcome, a refusal's reason and `4xx`/`5xx` code, and `from_domain` / `to_domain` read only from the line's fixed fields, kept only as an ASCII domain (`to_domain` only when it is one of the site's mail domains or their forwarding subdomains; a mailbox the site pulls over IMAP is not one of them), and on a blocklist row `matched` and `client_domain`: the registrable domain (last two labels, three under a two-label suffix such as `co.uk`) of the name Postfix verified for the sending server, null when it could not verify one. A reject line holding a second `; from=<` tail (a greeting name can carry one, and Postfix writes it first on a greeting refusal) has no fields read. A message the handler deferred and later dropped logs as sent, so it counts as delivered here; the drop is in the site's error log. `covers_from` is how far back the answer can see: the system journal's own first entry (any unit); only the system journal is read, for coverage and for the lines, never a person's own journal files, or the window's start when the journal reaches further, and `covers_window` says the journal covers the whole window; zeros mean no mail came only from `covers_from` on. `mail_log_from` is the oldest mail line read, to the minute (null when there is none): lines are read from the window's start less six hours, so a later time on a machine that gets mail means the mail log is missing a stretch. Mail still queued whose `client=` line is older than the hours asked plus six is not seen as inbound, so ask 168 hours to see everything still waiting for a retry. `own_mail` is what became of mail handed to Postfix on the machine itself, told apart by the submitting uid on the pickup line: `submitted` counts a system account's (a uid under 1000 that is neither the web user's nor the relay sealer's: scheduled jobs, system notices), `site_submitted` the web user's and the relay sealer's (`joinery-relay`, which hands members' forwards to Postfix) and `other_submitted` everything else; `site_counts` is a total per outcome for the web user's and relay sealer's submissions; `loopback_submitted` counts messages a program on the machine handed over by SMTP on loopback (the site's mailer among them), with `loopback_counts` a total per outcome and never a row: both are the site's and its members' outgoing mail, so a caller learns its volume, how much stayed on the site, left or failed, and by asking hour after hour roughly when, never who sent it or to whom, including every submission when the web user's uid cannot be read. Only a system account's messages, and the notices Postfix writes about them, are followed (a notice takes deliveries seen before Postfix named it only from a message with the null sender): `counts: {delivered, handler_refused, deferred, expired, sent_out, refused_out, machine_mailbox}` and the newest 10 as `recent`, each a minute time, the outcome, `notice` (Postfix wrote it about a failed message), `to_domain` (only one of the site's mail domains) and `from_role` / `to_role`. A role is the address's local part, lowercased and cut at the first `+`, sent only as one of `root`, `www-data`, `postgres`, `postfix`, `nobody`, `daemon`, `mailer-daemon`, `postmaster`, and only when the address is at one of the site's mail domains or is the bare account name the submission carried; anything else is null. The site's and other accounts' submissions are a number each, with no outcome and no row, and a notice about one of them, or about mail from outside, is not followed. No IP address, full hostname, greeting name, Message-ID, queue id, size or remote text is ever in the answer, and no local part beyond those role words on a system account's own mail, so it is not redacted. `{"refused":"no_postfix"}` where this machine's Postfix does not carry the site's mail (Mailbox off, or mail through the relay). Primitive only; the job page shows the counts and the recent rows | No `problems` counts the mail server's own `warning:`, `error:`, `fatal:` and `panic:` lines per program, level and compiled reason (`MLS_PROBLEM_REASONS`), with the first and last minute; a row's `subject` names the service, setting or table that failed only when the line's name is one the machine's own `postconf -n` or `postconf -M` holds, and a lookup key or a setting's value is never read. At most 40 rows, the rest as `more`. `queue` is `postqueue -j` as numbers: a count per queue, the oldest message's age as one of four bands, and for deferred mail a count per compiled reason (`MLS_QUEUE_REASONS`); no row per message. `JobResultProcessor::sanitise_mail_log_summary` rebuilds both from its own mirrors of those lists (`MAIL_LOG_PROBLEM_*`, `MAIL_LOG_QUEUE_*`, pinned against the script by `job_result_processor_test`), and both are null from a node whose release has neither. |
| `mail_test_send` | One fixed test message from one of the site's ordinary mail domains to the probe mailbox, as the `mail_test_send` **operate primitive** (level 8), run as the web user: `MailTestProbe::sendOrdinary()`. **One parameter**, `domain`; the sender's local part, the recipient, the subject and the body are compiled. Returns whether it went, the token in its subject (which finds the message, and its `Authentication-Results`, at the receiver), the sender, recipient and transport; or a refusal: not a hosted domain, protected (its mail leaves only from its owner's signed-in session: the Setup page's **Send test message**), email test mode or dry run on, or one sent for the domain less than ten minutes ago. `maintenance_scripts/sysadmin_tools/mail_test_send.php` | No |
| `host_converge` | Run `host_housekeeping.sh` — fail2ban's jails and drop-ins, the trusted-proxy list, the rest of the host's daily housekeeping — as the `host_converge` **operate primitive**: on a site, `_plugin_installers_start.sh --only=host_housekeeping.sh` under the runner lock, the same root runner the host timer uses, touching neither the converge stamp nor the timer's last-run record; on a machine with no site, the bundled runner in `--machine` mode, rooted at the support bundle, which runs housekeeping and the host timer installer together. The wire carries the name and nothing else; both arguments are constants compiled into the agent, picked by the machine's posture (an empty site root), never a parameter, and the runner refuses any name outside its `CORE_INSTALLERS`, a site name under `--machine`, and a site installer under `--machine --only=` anyway. On a siteless machine the agent also runs this word once, on its own, each time a new support bundle is installed — the machine's twin of a site's path trigger, and how the host timer first arrives on a host nobody pressed a button for. The runner exits 0 on every path, so `JobResultProcessor::process_host_converge` reads the transcript: `host_housekeeping.sh: ok` is green (on a container node the installer reports that fail2ban is the host's and does nothing, which is a complete answer); a WARNING, a missing or untrusted installer, a lock it never got, or silence is red with the reason. A completed run queues one `host_report` for the node. Primitive only; the repair step recipe `fail2ban` calls | No |
| `agent_report` | What would restart this agent if it stopped, as the `agent_report` **observe primitive**: whether systemd is supervising this very process with a unit that restarts it, and whether the cron keepalive is installed and executable; and (agent 1.87.0) whether anything starts it after a reboot (`starts_at_boot`: the keepalive's `@reboot` line, or the unit's `multi-user.target.wants` link); the same files `restart_agent` reads before it will exit, so the two never disagree. No process runs, no parameters, no file content travels. The check word of recipe `agent_supervision` | No |
| `agent_converge` | Run `install_agent.sh` — this agent's own supervision: the unit file and the cron keepalive — as the `agent_converge` **operate primitive**: `_plugin_installers_start.sh --only=install_agent.sh` under the runner lock, one constant compiled into the agent and never a parameter. Refused on a machine with no site: the bundle carries `install_agent.sh` only for the relay's first boot, which runs it by name, and the runner never runs it there. Under a job marker (every plane job and every recipe attempt sets one) the installer writes supervision and defers any swap or restart of the running agent to its own signed self-update. The repair word of recipe `agent_supervision` | No |
| `check_status` | Disk, memory (inside a container, the site's own cgroup out of its limit, or out of the whole server where it has none), load, uptime, PostgreSQL, version and database list, the site's recorded plugin checks (`plugin_checks`, agent 1.42.0+), and its plugins (`plugins`, agent 1.76.0+): each not uninstalled, by name, with the version its recorded `plugin.json` gives, whether it is switched on, and `plg_status`; the management API's stats endpoint carries the same list. With agent 1.120.0+, a plugin that declares a `host_installer` carries `installer`: `state` (`installed`, `refused`, `failed`, `refused_untrusted`, `refused_unsigned`, `missing`, `inactive`, or `not_run` when no run is recorded), its redacted `reason` (a refusal's last line), `finished_at`, `release`, and `queued` (a Run setup again request waits), read from the runner's record for the site (the one the Plugins page reads) as regular files only; the node page names each one not installed. With agent 1.144.0+, each plugin row also carries `has_install_id` (whether the site minted the plugin's install id; the id itself never leaves the site, because removal requests and a sandboxed plugin's file reach are matched against it) and `installed` (an install time and no uninstall time), both booleans, and the result carries `stamps`: the platform's one-time step counters from a list compiled into the agent (`plugin_address_moves_done`), each reduced to 8 safe characters and left out when the setting is unset, so an absent field means not reported, never false or zero. And `themes`, from `thm_themes`: each by name with its version, whether it is the active one, its status and its kind; the node page shows the active theme and the rest. With agent 1.81.0+, `release_trust`: for the site and for the agent, the release and statement keys in the trusted set and the authority over them, each by the first 12 hex characters of its sha256, with `recorded` (a release recorded the set; false is the keys compiled into the agent or the site's key files, whose authority is the whole set) and `set_by` (the release that set it); the stats endpoint does not carry it, since only the agent reads the agent's set (`JobResultProcessor::status_release_trust`, `specs/release_key_rotation.md` R6). With agent 1.88.0+, `php`: each installed `phpX.Y-fpm`, `-cli` and `-common` package with its version, read from dpkg's status file, and each php-fpm master with its binary, `running_current` (false when an update replaced that binary on disk after the master started, so the old code is still serving; absent when `/proc` would not say), when it started and when its oldest worker started (`JobResultProcessor::status_php`); the node page shows it as the **PHP** card, with **Old code serving** in red. With agent 1.90.0+, `dpkg_unfinished`: the packages a package run left half done, as `dpkg --audit` lists them (a package flagged `reinstreq`, or `unpacked`, `half-configured`, `half-installed`, `triggers-awaiting` or `triggers-pending`), read from dpkg's status file, as `{count, packages, in_progress, since}`: the first 20 by `name` and `state`; `in_progress`, whether apt or dpkg holds its lock now (asked of the kernel with `F_GETLK`, which takes nothing; absent where neither lock file could be read); `since`, when the holder started. Absent where there is no status file (`JobResultProcessor::status_dpkg_unfinished`). With agent 1.126.0+, `parser_jail`: the document parser's launcher at `/usr/local/sbin/joinery-jail`, read as the site reads it (`DocumentText::jailAvailable` and `::jailFenced`), nothing run: `state` is `fenced` (root's, setuid, and its binary names `JOINERY_JAIL_INTERFACE=2`), `deny_list` (installed without that mark), `not_setuid` (a file there that is not root's and setuid, or a link, which the site does not use) or `absent`; `interface`, the number the mark names (0 for none); and `user`, whether the `joinery-jail` user exists. `fenced` is Vault Health's parser jail row reading verified, without signing in to the site. On a node with an agent this is the `check_status` **observe primitive**, which collects all of it without running a command; on a Joinery site without one, the management API; on a machine with neither, a **probe** of what the machine publishes about itself | No `settings` (agent 1.149.4) is a closed list of fourteen of the site's own settings compiled into the agent (`observe_check_status_settings.go`), each reduced on the node to a shape: a flag, a number, one of the setting's declared words, a hostname or the word `ip` for `upgrade_source`, `default` or `custom` for a path, a time zone the node's own zone database knows, a theme the site's own registry holds; a value of any other shape leaves as `other`, a missing row as `unset`. No parameter selects a setting, and adding one is an agent release. `JobResultProcessor::status_settings` holds each to the same shape on arrival (`STATUS_SETTINGS`, pinned against the agent's list and against `settings.json` by `tests/agent_status_settings_test.php`), and the node's Overview shows them under **Settings**. |
| `backup_database` | Run `backup_database.sh`, optionally upload to cloud | No |
| `backup_project` | Run `backup_project.sh` (DB + files + Apache config), optionally upload | No |
| `list_backups` | List backup files on local server and cloud target | No |
| `upload_backup` | Push one existing backup file from the node to its cloud target; keeps the local copy | No |
| `delete_backup` | Delete backup files from local, cloud, or both | **Yes** |
| `restore_database` | Restore a backup file on a node | **Yes** |
| `restore_project` | Restore the database and the uploaded files of a full project `.tar.gz` in place on an existing node, then reconcile it to that machine. The node keeps its own code ([Backups](../../../docs/backups.md#what-a-restore-brings-back)). Runs `restore_project.sh --force --domain <domain>`, which cascades `--non-interactive` into `restore_database.sh`. Every uploaded file in the archive must exist on the site afterwards or the restore fails and names what is missing | **Yes** |
| `restore_chain` | Restore a node's database and uploaded files from an incremental backup chain — what the fleet's scheduled backups actually produce. The node keeps its own code. Fetches the chain manifest, recovers the chain key on the node from the node's own `backup_site_key`, downloads every artifact the manifest names up to the chosen run, then runs `restore_chain.sh`, which verifies each artifact against its recorded size and hash **before writing anything** and applies them in order. A chain another server made (the site's server before a switch-over) is staged without a key, and the approval opens it with the recovery key the operator pastes (agent 1.85.0+; `docs/backups.md`, *Approve it on the node*) | **Yes** |
| `apply_update` | Run `upgrade.php` on the node. The node's `upgrade.php` ends every run with one `APPLY_RESULT:` line, which `JobResultProcessor::apply_result` reads into the job's result as `apply`: `version_before`, `version_after`, whether the pipeline updated itself and re-ran, each migration with its outcome and rows affected, each schema change, each plugin synced with its version before and after, the deploy tier's verdict with any failed test names, whether and at which step it rolled back and whether the schema was left ahead of the code, and the duration — counts and names, never row data. The job page renders it as a card above the transcript, which stays for forensics. The transcript is masked on the node before it leaves (`apply_update` sets `Redact`), the `APPLY_RESULT` line with it: a failed migration can print a row's value, and the masking adds no character that would stop the line parsing. A node whose `upgrade.php` predates the line records `apply: null` (not reported) | **Yes** A run that did not finish carries `stop` in its `APPLY_RESULT`: `kind` (`refused` when a verification said no, else `stopped`) and `reason`, the stop's title and detail as one line of plain text cut to 500 characters. `apply_result()` keeps the kind from those two and the reason without angle brackets or control characters, and `process_apply_update` makes it the failed job's message (`apply_stop_reason()`); from a node whose `upgrade.php` sends no `stop`, the message is the transcript's last `ERROR:` line and the indented line under it. |
| `update_database` | The site's schema pass alone, as the `update_database` **operate primitive** (agent 1.150.3+): the node runs its own `utils/update_database.php --upgrade` as its site's web user, which brings its tables and columns in line with the release it already has and runs the migrations not yet run. **No parameters** and no release installed; it drops no column and no table (a constraint or index whose definition changed is dropped and rebuilt, as in an apply). The agent starts it with none of its own environment: a PATH, the web user's home and a locale. The script takes its own database lock, so a run that meets another (an apply's included) is turned away having changed nothing. The transcript is masked whole on the node; `JobResultProcessor::update_database_result` reads its one `UPDATE_DATABASE_RESULT:` line into the job's result (each migration with its outcome and rows, each schema change), and a failed run's message says which migrations failed or that another run held the lock. A run cut off at its half-hour limit may still have finished its last statement on the node, so it is run again to see where the database stands. Offered as **Run Database Update** in a node's Actions menu, level 8; refused for a machine with no site, for a copy, and for a site being switched over to its copy (a site that merely has a copy is not refused: what the pass changes travels with the data at the switch-over). |
| `restart_unit` | Restart one of the host's expected units (`fail2ban`, `apache2`, `php-fpm` — the versioned unit the host runs — `cron`, `postgresql`) or the mail apps gateway (`joinery-mail-gateway`, agent 1.74.0), as the `restart_unit` **operate primitive**: never the agent (which restarts only through `restart_agent` and its proof) and never sshd. The node runs `restart_unit.sh`, which re-validates the unit, restarts it (no stop, disable or mask), and returns `{unit, absent, before, restarted, after}`. A restart the node did not accept is a failed job; an accepted one queues a `host_report`. The repair of recipes `service_health` and `mail_gateway`. Mirrored in `JobCommandBuilder::RESTART_UNIT_UNITS` | No |
| `unban_address` | Lift one fail2ban ban on the node, as the `unban_address` **operate primitive** (agent 1.131.0+, a machine word): `jail` is a jail name and `address` one IPv4 or IPv6 address, sent in its canonical spelling (`JobCommandBuilder::build_unban_address`). The node's `unban_address.sh` takes the jail only if its own fail2ban lists it, takes the address only as an address, and makes one changing call, `fail2ban-client set JAIL unbanip ADDRESS`: it never bans, stops or reloads fail2ban, and the jail bans the address again if it earns it. It returns `{jail, address, fail2ban, unbanned}`: `unbanned` is the count fail2ban gave, 0 when the address was not banned there (an answer, not a failure). A node where fail2ban is absent or does not answer fails the job; a lifted ban queues a `host_report`. Offered on the Diagnostics tab under **Diagnose and repair** as **Lift a ban in**, with the jails the node's last host report named, to a person who may change the node (level 8) | No |
| `restart_container` | Restart one of a Docker host's site containers, as the `restart_container` **operate primitive** on the host's own agent: `name` is a site slug, and the node's `restart_container.sh` refuses any container whose name is not its own `SITENAME` (the shape install.sh creates), so an operator's other containers are out of reach. `docker restart` keeps the container, its layer and its volumes. The repair of recipe `container_health` | No |
| `hold_container` | Stop one of a host's site containers and keep it stopped, or start it again (a switch-over's old container, or a site an operator holds stopped from the host's Site containers), as the `hold_container` **operate primitive** on the host's own agent (agent 1.60.0): `action` is `stop` or `start`, `name` a site slug, and the host's `hold_container.sh` refuses any container whose name is not its own `SITENAME`. Stop writes the hold first (`/etc/joinery/sites/<site>/held`, holding the restart policy the container had), turns its restart off and stops it; while the hold exists `container_health` leaves it alone and `restart_container` refuses it, and with its restart off Docker does not start it at boot. Start puts the policy back, starts it, and lifts the hold once it runs. The container and its volumes stay; `remove_account.sh` removes the hold with the container. A switch-over whose source is a container holds its old container stopped this way, last in its start or once its DNS move settles, and starts it again on the way back. `process_hold_container` keeps the container, the action, whether it was done, whether it is held, and its state, marks the job failed when the container did not stop or start (a stop that timed out still leaves it held) or the answer cannot be read, writes the hold into the host's last report, and moves the site's row in or out of the **Held stopped** install state (`ManagedNode::fold_container_holds()`, which every host report also runs, so a hold placed on the host by hand is followed too; a row in another install state, such as a switch-over's retired old container, is left alone). A held site is not a working site: no backup, upgrade, uptime check or incident touches it, its page says who held it, when and why (`ManagementJob::hold_words()`, from the job that asked), and it is started from the host's page | No |
| `site_certificate_stage` | Hand a site in a container its own certificate for its copy's export, as the `site_certificate_stage` **operate primitive** on the host's own agent (agent 1.91.0+): `action` is `stage` or `clear`, `name` the site's container, `domain` (stage) the site's domain. The host ends the site's TLS, so the lineage is on the host, where `copy_export` (made inside the container) cannot see it. `stage` copies, into the container's `/etc/letsencrypt`, every lineage whose certificate names that domain or its `www.` and nothing else: its `live/` links, the archive files they point at and its renewal file without its `account` line. The host's ACME account, shared by every site there, never leaves it, nor does any DNS-01 credential. The host refuses a domain it does not serve that container at (its vhost for it, else the `DOMAIN_NAME` it gave the container), a lineage naming the site beside another name, and a container that is not one of its own sites. It records what it wrote (`/etc/joinery/sites/<site>/certificate-staged`), and `clear` removes exactly that. A copy's run puts `stage` just before `copy_export` and `clear` just after (`SiteCopyRunner::run_steps()`), and a discard clears what a declined export left. On the copy, `provision_origin_cert` adopts the carried lineage under the machine's own ACME account (`adopt_carried_lineage`, registering one when there is none), so it keeps serving and renews there. |
| `outbound_limits` | Turn the machine's outbound limits on or off, or set their figures, as the `outbound_limits` **operate primitive** (agent 1.62.0) on the agent of the machine that holds them: a Docker host's own agent, or a bare-metal site's, which is the machine's. `action` is `on`, `off` or `set`; `set` takes any of `ceiling` (Mbit/s, `off` or `default`), `conn_rate`, `conn_burst` and `open_conns` (a whole number or `default`), and `site` for one container site's own figures. The agent composes the argv of `maintenance_scripts/install_tools/outbound_limits.sh` (on a Docker host, from the support bundle): `on`, `off`, or `set` with each figure as the script's flag and `--by=plane`, so the host file records that this management node set them and each site's settings page says the figure is set by whoever hosts it. The script writes `/etc/joinery/outbound_limits.json` or the site's run spec, brings the installed `joinery-limits` up to its own copy, and runs the unit. The machine's own state is the switch: this management node records nothing, and the next host report shows what is in force. **Turn limits off**, **Turn limits on** and **Set the figures** on the Overview's Machine tile dispatch it (`JobCommandBuilder::build_outbound_limits()`) | No |
| `suspended_page` | Show the plain "This site is suspended" page for one of a host's sites in place of the site, or take it down again, as the `suspended_page` **operate primitive** on the host's own agent (agent 1.61.0): `action` is `show` or `clear`, `name` a site slug. The host's `suspended_page.sh` refuses a site with no enabled proxy vhost carrying the switch (`default_proxy_vhost.conf` 1.05). It places or removes the mark `/etc/joinery/sites/<site>/suspended`, tests Apache's configuration and reloads it, then reports whether the proxy now answers the site's name with the suspended page (`page`: `suspended`, `site` or `none`). The site and its container are untouched; a configuration Apache refuses puts the mark back. `JobCommandBuilder::build_suspended_page()` builds the job; nothing on the node page dispatches it | No |
| `data_root_migrate` | Move a host's data onto its data root, `/srv/joinery`, as the `data_root_migrate` **operate primitive** (agent 1.69.0+, `install_tools/joinery_data_root.sh migrate`; specs/one_data_root.md D5). No parameters: the host finds what moves (PostgreSQL, the Postfix queue, rspamd, each site's six folders, Docker's data-root) and sizes the data root from it, refusing with every reason before anything changes. Its sites, database and mail stop for as long as one copy of the data takes; a move that does not finish puts everything back. The move runs in a systemd unit of its own (`joinery-data-root-migrate.service`, log `/var/log/joinery-data-root-migrate.log`), so a job that times out ends only its transcript. The copies from before stay on the host until its data root passes check after a reboot. Offered on a host with no data root as **Move its data onto the data root** under Health; never on a site container, whose data is its volumes | No |
| `data_root_enrol` | Enrol the node's encrypted data root with this management node as its escrow holder, as the `data_root_enrol` **operate primitive** (`joinery-agent data-root enrol`): the node signs with its unlock identity and vouches with its node key, so the holder hands over the escrow secret at once; the secret goes to the node in the holder's answer, never into the job. Sent by `DataRootEscrowSync` when a host report shows an open encrypted data root not enrolled here, a dormant copy included once its agent is 1.75.5 or newer (it takes this word and `data_root_recipient` on a quiet site); a job not yet succeeded holds the next back an hour. Offered as **Enrol with this management node** on the node page's encryption card ([Encrypted data root](/docs/encrypted_data_root.md)) | No |
| `data_root_recipient` | Set the recovery public key the node's break-glass copy is sealed to, as the `data_root_recipient` **operate primitive** (`joinery_data_root.sh recipient --set-by=operator KEY`): this management node's own proven key, for a machine in one of our accounts. Sent by `DataRootEscrowSync` to every such machine whose host report names an older key, or names this key as set by anyone but the operator (`recipient_set_by`: a server made here is given it at its install, and its site would otherwise call it another key); the node seals its copy again on its next tick | No |
| `data_root_decrypt` | Turn the node's encrypted data root back into a plain one, as an **operate primitive** (`joinery_data_root.sh decrypt`): `joinery-data-encrypt.service` runs for hours at idle priority, reported in the host report (`reencrypt`, `reencrypt_percent`), and stops the services for seconds at its end. Queued by **Decrypt**. No word encrypts a data root: that is decided when a server is installed | No |
| `data_root_rekey` | Re-encrypt the node's data root under a new volume key, as the `data_root_rekey` **operate primitive** (`joinery_data_root.sh rekey`), after a recovery key that may have been seen: online, for hours, and its escrow slot made again with a new secret through the holder's `rekey` action. **Re-encrypt under a new key…**; one machine at a time | No |
| `site_limits` | Change one of a host's sites' memory, CPU ceiling and disk allowance without rebuilding it, as the `site_limits` **operate primitive** on the host's own agent (agent 1.63.0+, `sysadmin_tools/site_limits.sh`): `name` is a site slug, and `memory`, `cpus` and `disk` are each a figure, `none`, or `keep` (an empty field on the node page). Memory and CPU change on the running container (`docker update`, swap held to the memory figure), the disk allowance on the host's disk pool (`docker_disk_pool.sh allow`, `release` for none), and the run spec records each, so a rebuild keeps them. A memory change restarts the site, so PostgreSQL and PHP-FPM size themselves to it. The host refuses a site held stopped (only `hold_container` starts it), what `install.sh site` would, a CPU ceiling above its own, an allowance on a host with no pool, and lifting a running container's memory limit or CPU ceiling (Docker keeps a CPU ceiling in the container's configuration and puts it back at the next start): a rebuild with `--memory=none` or `--cpus=none` does that. `process_site_limits` keeps the figures on record, whether the site was restarted and whether a job of its agent was cut off by that (`agent_job_cut_off`); a change the host did not make, or made only in part, is a failed job that says what is in force, and a host report follows either way. Offered on a Docker host's Site containers as **Change a site's limits**. `install.sh site-limits SITENAME [--memory=] [--cpus=] [--disk=]` runs the same script on the host | No |
| `remove_site_certificate` | Remove one HTTPS certificate a removed old container of a switch-over left on its host, as the `remove_site_certificate` **operate primitive** on the host's own agent (agent 1.59.0): `name` is the certificate's name (the domain, with certbot's optional `-NNNN`). The host's `remove_site_certificate.sh` refuses, touching nothing, while anything uses the certificate: a file Apache loads (`apache2ctl -t -D DUMP_INCLUDES`) or could enable (`sites-available/*.conf`) naming the lineage or its placeholder directory, any other file under `/etc` naming either, an Apache configuration that does not load, or the machine serving the certificate on 443 for its domain (asked over `127.0.0.1` and `::1`). Vhost backups beside a site (`<site>.conf.before-render.<time>`) do not count. Nothing is moved aside to test. Otherwise it runs `certbot delete` (so renewal stops) and removes `/etc/ssl/joinery/<domain>`. Offered on the old row's Overview, and on the site's Copy tab, once its container is gone and the host still reports a certificate for its domain (`MovedSiteCheck::leftover_certificates`), never for a domain a live site on the same host serves. A status check on the host follows | No |
| `site_quiet` | Freeze the site for a switch-over, or let it run again, as the `site_quiet` **operate primitive** (agent 1.46.0+): `action` is `on`, `off` or `forward` (agent 1.84.0+, with `to`, a public address). `on` is not sent to an agent from 1.117.0 up to 1.148.0 (`quiet_transfer_agent_ok()`): under one of those, the final backup cannot leave a frozen site. `forward`, on a site already frozen, has it forward every visitor to its copy at `to` while the site's DNS moves: the web drop-in proxies every request there over https with the copy's certificate checked against the site's own name, and the ACME challenge path over http, and the firewall rule lets the web user reach that address on 80 and 443; `on` stops forwarding. The agent (1.156.19+) forwards only to an address the site's own operator agreed to in the last 90 days, in approving a `copy_export` that named it: what was agreed is root's own file on the machine (`/etc/joinery-agent/forward_approved`), which no word of a management node writes. The node runs `maintenance_scripts/sysadmin_tools/site_quiet.sh`, verified against the release manifest, under the host runner lock. `on` sets `quiet switchover` (never `quiet copy`, which only the installer sets), asserts the quiet measures at once and waits up to five minutes until the web user runs no command-line PHP; a worker still running then is named and the job fails with the site still quiet. It then waits for mail already on its way in, since the final backup runs next: a Postfix reload changes no session already open, so each smtpd that was serving a client when the deferral was reloaded is given half a minute and then ended (its sender retries and meets the deferral), and every message Postfix already accepted must leave its incoming and active queues, which is the site's handler taking it; one still there after five minutes fails the job the same way. `off` clears the state and puts back what quiet took away; over `quiet copy` the agent refuses unless its own node id is the one the dormant install recorded, so a copy never goes live beside its source. While a site is quiet its agent runs every observe word and, of the rest, only a word that declares the reason (`site_quiet` under both, `backup_run`, `copy_export` and `copy_vouch` under `switchover`, `copy_import`, `copy_take_vouch`, `copy_take_key`, `copy_stage`, `copy_restore` and `take_node_id` under `copy`); everything else is refused before its parameters are read. See *The quiet state* in `docs/deploy_and_upgrade.md` | Primitive only | No |
| `trust_forwarder` | Believe X-Forwarded-For from one public address for a while, or stop, as the `trust_forwarder` **operate primitive** (agent 1.84.0+) on the machine whose Apache answers a copy (its own server, or the host fronting a copy in a container): `action` is `trust` (with `hours`, 1 to 168) or `untrust`, `address` a public unicast address (shared address space, where a tailnet lives, and the protocol, benchmarking and reserved IPv4 blocks refused too, on the agent and here: `JobCommandBuilder::NOT_PUBLIC_V4`). `maintenance_scripts/sysadmin_tools/trust_forwarder.sh` keeps `/etc/joinery/forwarders` (each address with its end) and renders `joinery-forwarders.conf`'s `RemoteIPTrustedProxy` lines from it, leaving out any address past its end; host housekeeping runs its `expire` on every converge, so an address past its end is dropped though nobody untrusted it. A switch by DNS trusts the old server while it forwards visitors and untrusts it once the move settles or goes back: its address returns to the provider's pool when the server is deleted | Primitive only | No |
| `copy_probes` | Prove one site's walls by acting as it, as the `copy_probes` **operate primitive** (agent 1.84.2+) on the machine that holds the site (its own server, or the host of its container): the rows of a copy's security check that a report cannot carry, because they are the attempts themselves (specs/site_copy_final_test.md, the rig). `site` names the site; optional `neighbour`, another site on the host whose config volume the site's root must not list; optional `old_address`, the site's old server, which no `RemoteIPTrustedProxy` may still name. `maintenance_scripts/sysadmin_tools/copy_probes.sh` tries, as the site's web user, a mount inside a user namespace, a mount, a packet socket (asked with Perl) and a write to `serve.php`, and reads the database's listener; it prints one `PASS`, `FAIL` or `SKIP` line per row and `RESULT:` last, and creates nothing on the way (a mount let through is taken down, the write appends nothing). It runs under any quiet reason, since the source and the dormant copy are both probed before the switch. No shipped script loosens a kernel setting: the check that one is put back is the test plane's own, over its login (`tests/lib/check_loosen_restored.sh`). `JobCommandBuilder::build_copy_probes()` | Primitive only | No |
| `copy_restore` | Apply a staged backup chain of the site this node is a dormant copy of, as the `copy_restore` **operate primitive** (agent 1.47.0+): `project` (this machine's own, cross-checked), `chain_id`, optional `seq`. The node runs `restore_chain.sh --adopt-secret-key --skip-ssl` on the chain workspace `restore_<chain_id>` under its backup base: the copy takes its source's code along (a dormant copy is the one site a restore does that for unasked), takes its source's `secret_box_key` into its own config and arms no certificate retry. It runs only under `quiet copy` (refused on a live site and on a frozen source), and only for a staged manifest whose hash is listed with its chain id in root's `/etc/joinery/sites/<site>/vouched` (`<sha256> <chain id>` per line, written by `copy_import`; refused when absent, writable by other accounts, or not root's); the node's own upload ledger does not count. No approval: a dormant copy holds nothing of its own. See `site_copy.md` | Primitive only | No |
| `copy_export` | Hand a dormant copy what its source holds and it cannot make, as the `copy_export` **destructive primitive** on the SOURCE (agent 1.49.0+; 1.99.0+, `COPY_EXPORT_KEM_MIN_AGENT_VERSION`, to seal to the copy's X-Wing key, and an older source is refused): `profile`, `chain_id`, `target_public_key` (the copy row's recorded agent key; `build_copy_export($source, $copy, …)` refuses a row that is not a `copy` recorded as this node's), `target_kem_public_key` and `target_kem_signature` (the copy's X-Wing key and its agent key's signature over it, as the copy reported them). Destructive for what the class means on the node: never unattended. The node composes its own statement (the copy's key fingerprint and full SHA-256, the chain and its newest upload time, the certificate lineages and whether an ACME account goes with them, the DKIM key count, and the addresses in `forward_to`), and its own operator approves on its own Backups page with its recovery key (the `export` scope of `ApprovalChallenge`), at every export. It then refuses unless the chain's local manifest is bytes its upload ledger recorded, opens the chain data key with its own `config/backup_site_key`, gathers the host bundle (each certbot lineage's current version with its `live/` links and renewal file, the ACME account, `/etc/letsencrypt/*.ini`, the DKIM signing keys under `/etc/rspamd/dkim/`; for a site in a container, the lineage its host staged inside it, `site_certificate_stage`), seals it all to the copy's X-Wing key (refused unless the signature verifies against `target_public_key` under `joinery-agent-kem-v1`; a v2 seal under the scope `joinery-copy-export-v1:seal`; the builder refuses a copy that has not reported the key) and signs it with its own agent key under `joinery-copy-export-v1`. With `forward_to` (agent 1.156.19+: the copy's server's public IPv4 and IPv6 address, where it has one), the statement says where the site will send its visitors if it switches over and asks that the address be checked, and the approval lets `site_quiet forward` use those addresses for 90 days; an export that names none takes the last approval back. With `history` (agent 1.85.0+, sent by `build_copy_export` only when the source and the copy are both at `COPY_HISTORY_MIN_AGENT_VERSION`, since an older copy refuses a bundle carrying anything it does not know), the bundle also lists the site's backup history: the newest manifest of each chain the source's upload ledger holds, by hash, size and upload time, and the statement says so. Runs on a live site and under `quiet switchover`; refused on a dormant copy. `process_copy_export` keeps the bundle; `JobResultProcessor::bundle_of($job)` reads it back | Primitive only | No |
| `copy_import` | Take in a source's export on a dormant copy, as the `copy_import` **operate primitive** (agent 1.49.0+): `bundle`, as `bundle_of()` returned it. Only under `quiet copy`. The node checks the signature by the source key its dormant install recorded (`/etc/joinery/sites/<site>/copy_of_key`), that the bundle names the node in `copy_of`, that it is sealed to this node's own key, that it has not expired (six hours) and is newer than the last one taken (`copy_import_issued`), then opens it and keeps each chain's key in `/etc/joinery/sites/<site>/chain_keys/<chain_id>.key` (root's, never under the web user's `backups/`), the host bundle into `/etc/letsencrypt` and `/etc/rspamd/dkim` (each entry a root by name and a path inside it; a `live/` link must point into its own lineage's archive), the `vouched` record whole, the site's backup history whole into `history` beside it (removed when the bundle carries none; agent 1.85.0+), and last the new high-water mark. Carries the chain ceiling (`ManagementJob::CHAIN_WORDS`) for its size. Its result also carries `look_path`, the path that sets the copy's look cookie (agent 1.50.0+), which `process_copy_import` keeps and `JobResultProcessor::look_path_of()` reads back | Primitive only | No |
| `copy_stage` | Download the chain a dormant copy will apply, as the `copy_stage` **operate primitive** (agent 1.49.0+; not sent to an agent from 1.117.0 up to 1.148.0, which runs the download as the web user that the quiet firewall refuses and does not carry the transfer itself, as 1.148.0 does with a proxy on loopback: `JobCommandBuilder::quiet_transfer_agent_ok()`. A copy installs its source's release and that release's agent, so the Copy tab refuses a source whose agent is in that range and names the release to update to, `QUIET_TRANSFER_FIXED_RELEASE`): `chain_id`, `manifest_url`, `artifact_urls`, optional `seq`. The links are signed under the SOURCE's slug on the source's target (`sign_chain_links` asks `ManagedNode::backup_node_of()`, which answers with the node in `mgn_copy_of_node_id` for a row in state `copy`). Only under `quiet copy`, and only after `copy_import` wrote the chain's key. The node passes its own workspace, the vouched manifest hashes and the `history` record (`--profile`, `--history`) to `utils/copy_stage.php` (`CopyStaging`), run as the site's web user, which keeps the manifest only when its hash is vouched for and checks every artifact against the manifest's size and hash; it writes no key. It records in the copy's own upload ledger, marked handed over, the vouched manifest, every artifact it names and the history's manifests, so the site's backups from before a switch restore on the copy once it is the site, and refuses by name when the ledger cannot be written | Primitive only | No |
| `copy_vouch` | The switch-over's final copy on the frozen SOURCE, as the `copy_vouch` **operate primitive** (agent 1.53.0+): `profile`, `chain_id`, `target_public_key` (`build_copy_vouch($source, $copy, …)`, the same checks as an export's). Only under `quiet switchover`. The node refuses unless the chain's local manifest is bytes its upload ledger recorded, and signs its hash, the chain and the copy's key with its own agent key under `joinery-copy-vouch-v1`, valid for an hour. No secret is in it and no approval is asked. `process_copy_vouch` keeps it; `JobResultProcessor::vouch_of($job)` reads it back | Primitive only | No |
| `copy_take_vouch` | Take the source's vouch on a dormant copy, as the `copy_take_vouch` **operate primitive** (agent 1.53.0+): `vouch`, as `vouch_of()` returned it. Only under `quiet copy`. The node checks the signature against the source key its dormant install recorded, that the vouch names its source and its own key, that it has not expired and is newer than any export or vouch it took, and that it already holds the chain's key from an approved export; then it makes that manifest the one run it may apply (`vouched`) | Primitive only | No |
| `copy_look` | A dormant copy's look path, as the `copy_look` **observe primitive** (agent 1.54.0+), no parameters: the path that sets its look cookie, so its owner can reach its own page past the quiet state. Refused unless the site is `quiet copy`. `process_copy_look` keeps it | Primitive only | No |
| `copy_take_key` | A copy from backups takes its chain's key, as the `copy_take_key` **operate primitive** (agent 1.54.0+; `manifest_url` from 1.68.0, `JobCommandBuilder::COPY_TAKE_KEY_MIN_AGENT_VERSION`, and an older agent is refused): `chain_id`, `manifest_sha256`, `run_time`, `recovery_fingerprint`, `recovery_sealed` (the chain's data key as sealed to the recovery key, from the manifest's envelope), `site` and `manifest_url`, a signed link to the manifest (`build_copy_take_key($copy, SiteCopyRunner::key_request(…))`). Only under `quiet copy`. The node first reads the manifest through the link and refuses unless it hashes to `manifest_sha256`, is the chain's, seals `recovery_sealed` to `recovery_fingerprint`, and names no run after its provider stored it; it takes the run from the manifest, and the provider's date when the link is at a provider's storage host. It then stages the backup's statement on its own **/copy-key** page (`CopyKeyHandoff`, the `copy_key_request` and `copy_key_answer` settings rows) and waits up to an hour: the owner's browser takes the recovery key, checks its fingerprint, and posts the one value that opens that one box (`VaultCrypto.halfOpenKeyBox`: the X-Wing box's `dek`-scope AES key); a chain whose recovery recipient is not X-Wing is refused before the job is built; the node finishes opening it, says a wrong key's reason on the page and keeps waiting, and on the right one keeps the chain's key in `/etc/joinery/sites/<site>/chain_keys/` and the stated manifest as its vouch. A withdrawn job or a decline ends the wait. `process_copy_take_key` keeps which chain it took, its newest run, and when and at which provider it was stored | Primitive only | No |
| `take_node_id` | Take over the node id of the site this node is a dormant copy of, keeping its own key, as the `take_node_id` **operate primitive** (agent 1.50.0+): `node_id`, `node_slug` (`build_take_node_id($copy, $source)` refuses any node but the copy's recorded source). Only under `quiet copy`, only the id the dormant install recorded in `copy_of`, and only when something is proven to restart the agent. The node stages its identity under the new id beside the live one (`node_identity.json.pending`) and posts its result; this management node swaps the two node rows while answering it and says `node_id_taken`, and only then does the node make the staged identity live and restart as the node. Without that answer the staged file is deleted. Processing the result anywhere else (a page view, the sweep) records what was staged and swaps nothing | Primitive only | No |
| `site_census` | Count what the node's site holds, as the `site_census` **observe primitive** (agent 1.48.0+), no parameters. The node runs `maintenance_scripts/sysadmin_tools/site_census.php` as the site's web user, verified against the release manifest, which prints one `CENSUS=` line: the rows in every table, the files, directories, bytes and a path-and-size digest per top-level directory, and the key canary's state with the stored and dead sealed secrets. It leaves out what each machine keeps as its own (see *Checking a restore: the census* in `docs/backups.md`). The result keeps the count (`JobResultProcessor::census_of()`), for `SiteCensus::compare()` against another node's; nothing is folded into the node's status. Read-only, so it runs on a dormant copy and a frozen source | Primitive only | No |
| `run_installer` | Run one installer by name through the host runner, as the `run_installer` **operate primitive**: a core installer (`JobCommandBuilder::RUN_INSTALLER_CORE`, the runner's `CORE_INSTALLERS`, `site_housekeeping.sh` among them — the site's logrotate file and cron entry, written when absent; on a machine with no site only its host installers, under `--machine`), or `plugin:NAME` for an active plugin's declared `host_installer` (`--only-plugin=NAME`). Every one is idempotent and is what the host timer already runs daily. `process_run_installer` reads the transcript as `host_converge`'s is read: green only on the runner's ok line for the installer asked for | No |
| `unseal_hold` | Drop every open vault window on the node and hold its unseal daemon, as the `unseal_hold` **operate primitive** (agent 1.112.0+): **no parameters**; the site's shipped launcher (`maintenance_scripts/install_tools/joinery_unseal/launch.sh hold --all`) writes `/run/joinery-unseal/KEY.hold` for every site whose daemon is installed and sends that daemon `SIGUSR1`, which zeroes every key it holds and refuses every unlock until root lifts the hold. There is no lift word: lifting is root's alone on the node (`sudo /var/lib/joinery-unseal/KEY/launch lift --all`), so a compromised management node cannot undo a hold. The sentinel's word for an open infiltration case ([Sealed Vault § The unseal daemon](../../../docs/sealed_vault.md#the-unseal-daemon)) | No |
| `reclaim_managed_file` | Put one host file back to the platform's definition, as the `reclaim_managed_file` **operate primitive**: `file` from the resettable list (`JobCommandBuilder::RECLAIM_FILES`, each with the installer that owns it — fail2ban's jail files, the remote-IP conf, `mpm_event.conf`, the journal cap and the PHP-FPM `php.ini` (`host_housekeeping.sh`), the site vhost (`render_vhost.sh`), the agent's cron file (`install_agent.sh`), the site's logrotate and cron files (`site_housekeeping.sh`)). The node's `reclaim_managed_file.sh` moves the file to `FILE.reclaimed-YYYYmmddHHMMSS` beside it — nothing is deleted — and runs its owner through the runner's `--only`; when the owner does not write that file on this machine the copy is moved back and the transcript says so. `jail.local` is the one whose reset is its removal. `apache2.conf`, the certbot vhost, the mail files, the security settings, the apt files and docker's `daemon.json` are never on the list. The job is green on the owner's ok line, and the job page shows what moved where. Read the file first (`file_head`): a hand edit may be deliberate | No |
| `follow_plane_upgrade_source` | Set the site's `upgrade_source` to the management node the agent is enrolled with, as the `follow_plane_upgrade_source` **operate primitive** (agent 1.143.0+). **No parameters**: the address comes from the agent's own enrollment, kept to scheme, host and port, and is written only after it answers `?serve-upgrade` with a release. The agent writes the one setting itself, so a site whose code is too old to carry a new script is still moved; it does not pass the settings page's vault gate. Answers `previous`, `upgrade_source`, `changed` and `offered`. **Take releases from here** on the node's Updates tab, offered where this management node serves releases and the node reports taking them from another site (`ManagedNode::source_elsewhere()`), which the tab names | Primitive only | No |
| `restore_release_file` | Put one deployment file an upgrade replaces first back to the bytes the installed release signed, as the `restore_release_file` **operate primitive**: `file` is one of the five (`ReleaseManifestSource::SELF_UPDATE_FILES`, mirrored from the agent's compiled list). The bytes come from the agent's kept copy or from this management node, asked for by the sha256 the node's key-verified manifest lists (artifact kind `release_file` with `sha256`; the node's `VERSION` is a hint of where to look first, never what decides, so a node rolled back under a newer release's manifest is still repaired, and one whose `VERSION` cannot be read too), are checked against that manifest before a byte is written, every directory is opened without following links, mode and owner are kept, and the file replaced is saved under `/etc/joinery-agent/release-files/replaced/`. Refused when the file already matches, when the manifest is unusable, and when no source has a verifying copy. **Restore signed copy** on the node page | Primitive only | No |
| `repair_release_files` | Put every one of the five deployment files that differs from the installed signed release back at once, as the `repair_release_files` **operate primitive** (agent 1.79.0): no parameters; the node decides which differ and restores each exactly as `restore_release_file` does, naming in `restored` each file put back with its source and in `failed` each that could not be with the node's reason; `ok` when nothing remains. Refused when the manifest is unusable and when every file already matches; fails outright only when nothing could be put back. The repair word of recipe `release_files`; **Put them all back** on the node page. `process_repair_release_files` keeps the two lists | Primitive only | No |
| `upgrade_preflight` | Whether an upgrade would stop before it started, as the `upgrade_preflight` **observe primitive**: no parameters; six checks (`manifest`, `files`, `version`, `lock`, `disk`, `theme`), each a pass or fail with one short reason, and an overall `ok`. It reads the active theme's name and file sizes and hashes, never file contents or rows. A staged rollout asks it before each node's apply | No |
| `file_head` | The first lines (1 to 400) of one host configuration file, as the `file_head` **observe primitive**: `file` is a name from the compiled readable list (`JobCommandBuilder::FILE_HEAD_FILES`, a mirror of the agent's — fail2ban's jail files, the site vhosts, `apache2.conf`, `mpm_event.conf`, the remote-IP conf, the HTTP/2 conf (`apache_http2`, agent 1.130.0+), the uploads conf (`apache_uploads`, agent 1.156.0+), the PHP-FPM `php.ini` (settings only), journald's size limit, the site's logrotate and cron files, the agent's and certbot's cron files, the two apt files, docker's `daemon.json`, the sysctl hardening file, and the mail settings files), never a path; a per-site file takes the node's own site, or `site` on a Docker host. Files that are themselves secrets (the maps `main.cf` points at, OpenDKIM's keys and tables, `letsencrypt/live`, the agent's env file, `Globalvars_site.php`, sudoers, crypttab, passwd, shadow, `/etc/ssh`) are not on the list and cannot be named; a symlink in place of a listed file is refused. Redacted on the node by the configuration shape; refused while `agent_log_access` is off | No |
| `schema_probe` | One table of the site's own database, as the `schema_probe` **observe primitive**: `table` is an identifier the node must find in its own `information_schema` before anything else runs; the node returns whether it exists, its columns (type, nullability, length, default), its indexes and its row count (an aggregate; a table too large to count in 20 seconds reports the planner's estimate and says so). No SQL crosses the wire and no row is read | No |
| `package_signatures` | What the site's own signature check says of its code, as the `package_signatures` **observe primitive** (agent 1.150.11+), run as the web user. **No parameters.** `maintenance_scripts/sysadmin_tools/package_signatures.php` prints one `SIGNATURES=` line from `PackageSignatureReport::run()`: `core`, one verdict word; `packages`, a row per plugin and theme folder the site knows as a package, each a `kind` (plugin or theme), a `name` and a `verdict` from `PackageSignature`'s closed list (`signed`, `unsigned`, `unknown_key`, `no_keys`, `tampered`, `extra_file`, `missing_file`, `unreadable`, `unlogged`, `unauthorized_keys`, `wrong_release`), what is not signed first, 200 at most with `more` counting the rest; on `unknown_key`, `retired` says whether the key is one the site held and retired; an unsigned theme that holds nothing that runs carries `style`. A folder is named only when it has a row in the plugin or theme registry or its own `plugin.json` / `theme.json`, and its name fits `PackageSignatureReport::NAME_SHAPE`; every other folder or stray file is counted in `unnamed` by kind and verdict. Never a key, a key id, a path or a file name. `JobResultProcessor::sanitise_package_signatures` holds each row to the same shapes and adds the line a person reads first. It is a report: a verdict here refuses nothing and opens no incident. Offered as **Package signatures** on a node's Diagnostics tab, level 7; refused for a machine with no site | No |
| `vault_unlocker_counts` | How the site's encryption vaults are opened, as counts, as the `vault_unlocker_counts` **observe primitive** (agent 1.150.4+). **No parameters.** Three fixed statements of `count()` aggregates over the site's vault and unlock-row tables: vaults as the account vault, the root vault or a content vault (with how many different content scopes there are, never a scope's name), by who holds the key, and how many accounts have any; unlock rows by type (passkey, recovery code, passphrase, phone app, content key under the root, other) as in use or removed, recovery codes already used, and rows a request left unfinished; `passphrase_root_with_content`, the accounts whose root vault a passphrase still opens while they hold a content vault; `retired_passphrase_unscrubbed`, removed passphrase rows that still hold a wrapped secret. No row, user id, key, label or scope name is read. `JobResultProcessor::sanitise_vault_unlocker_counts` holds every value to a whole number and adds the line a person reads first. Offered as **Vault counts** on a node's Diagnostics tab, level 7; refused for a machine with no site | No |
| `page_probe` | Render one of the site's own pages as a throwaway `anonymous`, `member` or `admin` viewer, as the `page_probe` **observe primitive**. The node refuses a page that is not on its own list (its admin menu entries, every admin page of an active plugin, and its public views, no query string) or that acts on arrival (`PageProbe::REFUSED_PAGES`). Inside the one run the node makes the viewer (a member, or an administrator at permission 10), mints a one-minute grant, sends one request over its own connection carrying the grant's token — the request runs as that viewer with no cookie and no PHP session, and cannot persist anything a user could ask for — then deletes the grant and **permanently** deletes the user. It returns HTTP status, bytes, render time, statements run, peak memory, PHP warnings and errors as type and `file:line`, theme and plugin assets that fail to load, a landmark check (header, main, footer, form count), a structure hash, and the page's outline (`PageOutline`): its headings, buttons, links, field labels and column headers, the page's own content apart from its menus, each only when the site's own code holds that exact text, a link's address only when it is one of the site's own pages and never with its query. It never returns text the site's code does not hold (what people wrote, or anything built from it), HTML, form values or a warning's message; the texts it held back are counted. A probe that could not render the page (it could not make its viewer, say) fails its job with the node's reason — a sentence and an exception's class name, never its message. A probe that cannot finish its cleanup fails its job and says so, and the next probe sweeps the leftover | No |
| `build_own_agent` | Build this site's own agent from the agent's source and restart into it, as the `build_own_agent` **operate primitive** (agent 1.156.11+): **no parameters**. Only for the site that writes new release numbers, from its Upgrades page (**Update agent**) and ahead of each publish there. The job's output says the commit built, the compiler, the version installed, or why nothing was installed; the result is posted before the agent restarts. See *The agent of the site that writes new releases* | No |
| `publish_upgrade` | Build and sign a release from a node's own tree, as a primitive of that node's **own** agent, dispatched by the management node that manages it (node detail, Updates tab, for a node that is a management node — its own report says the Server Manager plugin is active there: `server_manager` on every poll (`active` or `inactive`, stored in `mgn_agent_server_manager`), or `server_manager_active` in a check_status report — and its agent reports the primitive; a plain site never publishes and is not offered the action). A management node that manages itself is the same case pointed at its own record: it connects to itself from its Management Node page, approves the request on its own dashboard, and `ManagedNode::self_node()` is the row its Publish page dispatches to. A management node that is another plane's node is published from that plane, and its Publish page says so (`ManagedNode::managed_by()`). See `specs/publish_as_node_action.md` | No |
| `site_create` | A new live Starter site as a container on its host, as the `site_create` primitive on the **host's own agent**: the release fetched from this management node and verified, then `install.sh site --docker … --admin-email --admin-password-stdin` with the starter limits. The admin password rides the job and is blanked from it once the host answers (`process_site_create`) | No (refuses a name the host already has) |
| `provision_certificate` | Issue the node's certificate as a primitive on the **issuer**: the node itself on bare metal, its host's own agent for a container (`for_node_id` names the site). Driven by `ProvisionPendingSsl`, which observes a certificate the machine already reports before asking | No |
| `fleet_enroll` | Seed a new site's fleet-service URL and API key pair (three settings; the names are compiled into `utils/fleet_enroll.php`). The secret is blanked from the job row once the node answers | No |
| `backup_run` | This management node's own backup of a node. The node runs its backup engine — chain, envelope, upload, local sweep — writing through a broker run opened for that job ([The backup broker](#the-backup-broker)); no bucket key is sent. What opens the archive is not supplied: the node seals to the recovery key it holds and has verified | No |
| `stage_chain` | Put a whole backup chain back on the node, ready to restore: the plane signs a link to every object under the chain (`JobCommandBuilder::sign_chain_links`) and the node reads its own manifest, fetches what a restore of the run needs, checks each against its upload ledger (recording first the artifacts a matched manifest names that the ledger lacks) and recovers the chain key from its own `backup_site_key`. A chain that key does not open but the recovery key does is staged without a key (`STAGE_KEY=recovery`), for the restore's approval to open. The `stage_chain` **operate primitive** (script `utils/stage_chain.php`, run as the site's web user: it writes only into `backups/`, which is that user's); no approval. The link set is every object in the chain, so the word takes up to 1024 links under a 1020 KiB params ceiling (agent 1.45.0). An agent before 1.45.0 takes 64 links under 60 KiB; a chain past that is refused when that node claims it, naming the update | No |
| `verify_backup` | Prove one of the node's backups restorable without restoring it, as the `verify_backup` **operate primitive** (script `utils/verify_backup.php`, agent 1.24.0+). It names one backup: a run of a chain by `chain_id`, with the same links as `stage_chain` under the same bounds, or a standalone backup by `filename`, its archive's bare name, with links to that archive, its key file and its offloaded-files index and no others (`JobCommandBuilder::sign_archive_links()`). The `filename` form is sent only to an agent at `VERIFY_FILENAME_MIN_AGENT_VERSION` or newer on a site at release `VERIFY_FILENAME_MIN_CORE_VERSION` or newer; any other node, and one whose release is not known, is refused at build with what to update (`StandaloneVerifyRefused`). Either form carries a level — 2 opens and reads every artifact to the end, 3 rehearses a restore into a scratch tree and a throwaway database on the node. Nothing on the site is touched, so no approval; the schedule dispatches level 2, a person chooses 3. The `VERIFY_*` result lines stamp `mgn_backup_verify_*` (`JobResultProcessor::process_verify_backup`). See [Verifying backups](../../../docs/backups.md#verifying-backups) | No |
| `restore_objects` | Bring a run's offloaded files home from the node's manager-profile backup storage, as the `restore_objects` **operate primitive** (script `utils/restore_objects.php`, agent 1.38.0+), paged and driven from the plane (`FleetObjectRestore`): a survey job carries the run's index link and its epochs' envelope links, and the node answers with the names the file bucket cannot serve, those it has no key for last; each page job carries the signed links for a slice of them with the envelope of each epoch they are sealed under, filled to the job's byte ceiling, and its result issues the next page. A file that does not come home is counted and named and the rest go on; the loop's last job then ends as failed with the number. Started by a completed `restore_chain` in `missing` mode (`JobResultProcessor::process_restore_chain`), and by hand from the node's Backups tab (**Bring them back**, the `restore_objects` backup action) when the node's own daily file-store check has found offloaded files its bucket can no longer serve. Overwrites nothing and deletes nothing in any bucket, so no approval. See [Restoring a managed node](../../../docs/backups.md#restoring-a-managed-node-from-its-management-node) | No |
| `decommission_node` | Permanently remove one container site from its shared host, as the `decommission_site` primitive on the **host's own paired agent** — the site itself approves its removal first. The old machine of a switch-over (state `retired`) takes `decommission_moved_site` instead, where the host's own 14-day hold and its proof that the domain reaches another server stand in for the approval, and a held Starter site marked ready to remove takes `decommission_held_site`, where the host's own 55-day hold does (level 10; see [Removing a container site](#removing-a-container-site-decommission)) | **Yes** (the old machine of a switch-over, or a held Starter site: no) |
| `moved_site_check` | Ask the Docker host whether the old machine of a switch-over (state `retired`) still holds its domain: `decommission_moved_site`'s proof, reported instead of enforced, removing nothing, and since when the host holds the container stopped (`held_since`, agent 1.156.19+; empty when it does not). Filed against the **host's** node with `victim_node_id`; the answer lands on the victim's `mgn_moved_check_*` (see [Removing a container site](#removing-a-container-site-decommission)) | No |
| `moved_site_reach` | Place a one-time token on the **new** server of a switch-over (`ssl_probe_place`) and fetch it over the domain, to show the domain reaches the site's new home. Filed against the new server's node with `victim_node_id` (the old row) and `domain`; the answer lands on the old row's `mgn_moved_reach_*`, and `moved_site_reach_clear` (`ssl_probe_clear`) empties the file after the fetch | No |

Destructive operations take no safety copy of the state they replace: a restore happens because the current state is wrong, and the operator approves a statement that anything written since the archive was taken is gone. The UI requires explicit confirmation checkboxes.

**Note on bare-metal nodes:** nothing of this management node's signs in to a server it makes. Everything after the first boot — backups, restores, certificates, upgrades — runs on the node's own agent, which is root.

### One-Click Node Install

**Dashboard → Install New Node** opens a form that provisions a Joinery site in a single click, on a new cloud instance:

- **Create a new cloud instance**: no server exists yet. The form records an admin-origin `CustomerCloudProvision` (the cloud account — one of ours, the default preselected, or a customer's connected one — region, instance type, plus all install parameters) and the **Provision Customer Cloud** task births the instance, creates the node, and dispatches the install — see [Customer-Cloud Fulfillment](#customer-cloud-fulfillment). The instance is created in, and billed to, the selected account; a Linode sign-in expires after two hours, so connect (or re-connect) shortly before submitting. In-flight provisions appear in a banner at the top of the dashboard.

  The cloud target also offers **Bare instance** as the install type: the instance is born with Docker and its host agent, and the managed node created with `mgn_skip_joinery_checks` set — but no site is installed (no web root, site URL, or SSL flow). This is how infrastructure nodes that host no Joinery site — a mail relay shard, for example — enter management; the role's own provisioning (e.g. the mailbox plugin's provision-relay job) builds on the bare node afterward. Bare is admin-origin only; orders always install a site.

Install types:

- **Copy** (`install_mode = copy`): a dormant copy of another node, made from that node's **Copy** tab rather than this form; see [Site copy](#site-copy).
- **Fresh**: empty Joinery site with default schema. Admin picks the domain. The admin login is the username `admin` with a password generated for that site alone — there is no shared default. Like the generated Postgres password, it stays on the node rather than in the management node: read it at `/var/www/html/{sitename}/config/admin_credentials.txt` (root only), or set a new one with `maintenance_scripts/sysadmin_tools/reset_admin_password.php`. `usr_force_password_change=true`, so the first sign-in forces a new password.

The server installs itself from its first boot (`plugins/server_manager/provisioning/site_first_boot.sh`, the `site` payload of a [server rollout](../../../docs/server_rollouts.md)): fetch the release this management node pinned by hash, then `install.sh -y -q docker --management-node=URL --node-name=NAME-host` (Docker plus the siteless host agent, which asks to join), then `install.sh -y -q site --docker SITENAME - DOMAIN PORT --enable-agent --management-node=URL`. Without `--no-ssl`, install.sh writes the universal proxy vhost on the host (both ports forward `X-Forwarded-Proto https`; the :443 block is guarded on the certificate path), tries for a certificate, and when DNS is not pointed here yet arms the host's own retry timer, which issues once it is. The container name is the site name this plane chose and is recorded when the node is made; the published port is read from the `CONTAINER_PORT=` line install.sh prints, which the server's report carries. Both `install.sh docker` and a bare-metal `install.sh server` carry the outbound limits' figures from the provisioning settings (`server_manager_outbound_ceiling_mbit`, `_conn_rate`, `_conn_burst`, `_open_conns`; 200, 20, 100 and 256 by default) as `--outbound-*` flags (`JobCommandBuilder::outbound_install_flags()`, which leaves out an empty value or one that is not a figure, and always adds `--outbound-set-by=plane`, so the machine records that this management node set them); a machine already running keeps its own, changed from its node page. A `bare` instance is the docker half alone. A `copy` is bare metal only: it installs the source's release (`latest_release?version=`) instead of the newest, adds `--dormant --copy-of=<id> --copy-of-key=<source agent key>` to the site install, and creates no admin account. Nothing opens SSH: the server reports in when it is installed, and its agents ask to join.

**The release stream** (`ReleaseStream::source_for()`). A server takes its release, and its upgrades, themes and plugins after (`--upgrade-server`), from whoever serves this management node's releases: this node itself when it has published one whose archive is on disk, otherwise this node's own `upgrade_source`. A management node built from a release and never published from serves none (its `?serve-upgrade` answers 404), so its servers go to the publisher it takes its own from, and run the same builds under the same key. A node that publishes and lacks a pinned version does not ask upstream for it: its numbers name its own builds. The join (`--management-node`) always names this node.

The `mgn_install_state` column tracks the lifecycle: `installing` → `NULL` (success) or `install_failed` (failure). A site copy (`specs/site_copy.md`) adds three more: `copy` (a dormant copy of another node's site, set when its join is approved onto a new row or, for a server this management node created, kept by a finished install of a row with `mgn_copy_of_node_id`), `switching` (the source of a switch-over in progress) and `retired` (the old machine after a switch-over, kept for the way back). `ManagedNode::INSTALL_STATES` lists all five with the words the fleet list badges them with, and `ManagedNode::is_operational()` is false for a node in any of them (or in any state it does not know): the fleet backups (`FleetBackupPolicy::eligible_nodes`, and with them the pruning that runs before each backup; `FleetBackupRetention::prune` also refuses one directly), staged rollouts (`StagedRolloutRunner::node_refusal`), the uptime task and `NodeMonitorHealth::evaluate`, the incident sources and the dashboard's status polling all skip it. The node stays in every list; its status dot is blue, a failed install red and a retired source grey. On failure, the node detail page shows the run's reason and the end of the server's log, and a **Retry Install** button, which installs the site again from a new first boot: the server is re-imaged (Linode), or deleted and made again where the provider cannot re-image with a first boot (Hetzner) or the data root is ours to encrypt (`ProvisionCustomerCloud::retry_install()`). A first boot that stops before the server reports in still gets its node, marked `install_failed`, whenever the server is running, so the button is there for it too. Everything on it is erased, so it is taken only for a failed install (the node `install_failed`, its provision `failed`). The failed server's agents are forgotten, since the new server's join with new keys. Where the provider can keep a server's addresses past its deletion (Hetzner, `CloudAddressCarryOver`), a deleted server's IPv4 and IPv6 are kept and the new server is made with them (`cvp_kept_address_ids` holds them until then), so the site's address and its DNS stay as they were. A create refused while they are kept (the old server's delete not finished, or the provider declining) leaves the provision waiting at `ready`, tried every pass, with one mail to ops; the addresses are never let go of on their own. A provision that fails with nothing made keeps them, and Retry Install on its node makes the server again; one parked for its buyer to reconnect keeps them in the buyer's account until they do. Removing the node lets go of them, and a row still holding them cannot be dismissed. Where it cannot, a deleted server's host node and its placement record at the old address go with it, and a retry that would move the address of a domain this management node registered for the site, once that domain's records are published, is refused: those records are only ever added to. A new root password replaces the console's on the provision only once the provider takes it. Postgres passwords are auto-generated and stored in the target's `Globalvars_site.php` — Server Manager does not capture or display them.

**Docker notes:**
- The reverse proxy step is skipped when the domain is a bare IP address — a routable hostname is required for Apache `ServerName`-based virtual hosting. With an IP domain, the site is accessible directly on its mapped port, published on every interface. A site with a domain publishes its port on `127.0.0.1`, reachable only through the host proxy.
- `backup_project.sh` requires `rsync`. The bare-metal and Docker install scripts install rsync as part of the essential packages (`install.sh` line ~948). Sites installed before this was added can install it manually with `apt install rsync`.
- After a Docker install, `mgn_container_name` is automatically recorded in the management node DB so future jobs correctly use `docker exec` to reach the site.

## SSL Management

### SSL State

Each node tracks its TLS certificate state in `mgn_ssl_state`:

| Value | Meaning |
|-------|---------|
| `null` | Unknown or not configured |
| `pending` | Waiting for DNS propagation; certbot has not run yet |
| `active` | A valid Let's Encrypt cert is installed |
| `failed` | Provisioning failed after repeated retries |

### Automatic Detection

A `check_status` on a node with an agent enumerates the certificate lineages the node holds, and `JobResultProcessor` matches them against the host this plane expects. Where no certificate is reported, an HTTPS probe from here catches a site whose TLS terminates at an edge. `JobResultProcessor` updates `mgn_ssl_state` and stores `ssl_domain`, `ssl_expiry_raw`, and `ssl_expiry_ts` in `mgn_last_status_data`. State transitions:

- `CERT_FOUND` → sets state to `active` (from any prior state)
- `CERT_MISSING` → clears state to `null` only if currently `null` or `active`; never overwrites `pending` or `failed`

### Manual Provisioning

The **Overview** tab shows an **SSL Setup card** when `mgn_ssl_state` is not `active`, the node has a domain in its site URL, and `mgn_cert_expiry_ts` is empty. The last condition excludes nodes whose served certificate already covers their name (see [Certificate monitoring](#certificate-monitoring)) — their cert lifecycle is owned by an external renewer (e.g. Caddy), and the card's certbot-based provisioning does not apply to them. The card:

1. Resolves the domain via DNS and shows whether it points to the node's host IP
2. Enables the **Provision SSL** button when DNS is ready (or when the host IP is not configured)
3. On submit: starts the certificate chain (`ProvisionPendingSsl::begin_chain`), sets `mgn_ssl_state = 'pending'`, redirects to the jobs tab

The chain ends in a `provision_certificate` primitive on the **issuer** — the node's own agent on bare metal, its host's paired agent for a container (routed through the placement record, `mgn_mgh_managed_host_id` → `mgh_mgn_managed_node_id`; a container on a host with no paired host agent has no issuance path and the refusal says to pair the host). The job names the site in `for_node_id`, and `JobResultProcessor` reads what the script actually did (`SslProvisionOutcome`) before setting that site's `mgn_ssl_state` to `active`.

**Cloudflare-proxied domains** are gated on a routing probe first: the `ssl_probe_place` primitive writes a one-time token into the site node's webroot, the management node fetches `/sm-ssl-probe.txt` through the domain, and `ssl_probe_clear` removes it either way. The token is only fetchable because core serve.php routes that URL to `views/sm_ssl_probe.php` — a Joinery front controller never serves arbitrary webroot files, so a node whose code predates that route (`PROBE_MIN_CORE_VERSION`) is refused by name rather than blamed on Cloudflare. Only a match — proof that traffic for the domain actually lands on this node — dispatches the certificate; a miss leaves the domain pending until the customer's DNS actually routes here. The universal vhost already forwards `X-Forwarded-Proto https`, so nothing is patched.

### Automated Provisioning (installs only)

For nodes installed via **Install New Node**, `ProvisionPendingSsl` (scheduled hourly) watches for nodes with `mgn_ssl_state = 'pending'`. It **observes first**: a machine this plane installs issues its own certificate during the install or on its host's retry timer, and the node's (or its host's) `check_status` enumerates every lineage under `/etc/letsencrypt/live` — a CA-issued, unexpired lineage covering the domain flips the node `active` with no job at all. Only then does it **ask**: it checks DNS and drives the certificate chain above on the issuer. After ~16 hours of failed certificate attempts it flips state to `failed` — except a Cloudflare domain still waiting on its DNS cutover (`CF_ROUTING_UNVERIFIED`), which never flips: a cutover the customer has not made is not a fault, and can legitimately take days. Instead the routing wait is paced — hourly for the first `ROUTING_FAST_ATTEMPTS` tries, then one try every `ROUTING_SLOW_GAP` (six hours) — and entering the slow lane emails the operator once (recipient chain: `server_manager_provisioning_admin_alert_email` → `webmaster_email` → first superadmin; the sent marker is stamped into a job row's parameters as `routing_alert_sent`). The slow lane and the alert apply only while the domain still resolves to Cloudflare: once it repoints, the next attempt is due within the hour, and the 16-hour give-up window opens fresh at the first non-routing failure — time spent parked at Cloudflare never burns it. Pressing the button on the node's page opens a new window too, also after a give-up. Manual provisioning via the Setup card is the fallback.

## Hosting Provisioning

Paid hosting orders on getjoinery become installed, SSL'd Joinery sites with
no human touch. A hosting product is fulfilled by `customer_cloud`
(`pro_fulfillment_provider`); the **Poll Hosting Orders** scheduled task also
files a provision for a paid order on a remote store that carries an answer
to the configured domain Question, and reports any such order whose product
is not `customer_cloud` (nothing builds it).

A hosted site a customer bought has a **Suspension** box on its node page:
**Suspend** (level 10) stops it for abuse (its container held, or its instance
powered off), closes its mail and emails the customer the reason, and
**Unsuspend** reverses it. A disputed payment alerts the operator
(`order.disputed`). Either one holds the buyer's next hosted order for a person.
See [Hosted tier § Abuse](hosted_tier.md#abuse-terms-reports-suspend).

- **`customer_cloud`**: a product opts in by picking **Customer cloud server** in the product-edit
  Purchase grants picker (`CustomerCloudFulfillment`, declared in `plugin.json` under
  `contracts` as a `store.fulfillment` provider); that stamps the provider value
  and contributes the one checkout requirement the line carries — the id of
  the site the buyer configured beforehand (see **The buyer configures first**
  below). The reference picked beside it decides **whose cloud account the
  server is born on**, and it is the product's decision rather than the buyer's:
  - *the buyer's own account* — they connect it, the provider bills them, and
    none of the operator's keys are involved. See below.
  - *the operator's account (hosted)* — the operator's own token creates it,
    there is no Connect page, and the mail, billing and banner legs apply. See
    **[Hosted tier](hosted_tier.md)**. This is Managed hosting (reference 1).
  - *a container on a shared starter host (hosted)* — Starter hosting
    (reference 2). No instance is created: the row's landing is `container`
    (`cvp_landing`), it never holds an instance id, and it is installed on a
    `ManagedHost` whose tier is `starter` (`mgh_tier`; `pick_for_provisioning`
    places a site only on a host of its own tier). The instance processor
    (`ProvisionCustomerCloud`) never takes such a row. Sold only through the
    configure page, while a starter host has room. **Starter sites**
    (`ProvisionStarterSites`, a phase of the provisioning umbrella) places a
    paid row on the starter host with the most room: a node row for the site
    (`mgn_container_name` = its site name, the host link, a port from
    `next_container_port()`), the admin password minted and sealed, and a
    `site_create` job on the host's own agent (`cvp_install_job_id`). Each
    site is installed with the starter limits (`server_manager_starter_memory`
    448m, `_cpus` 1, `_disk` 5G: seven sites share a Linode 4 GB, and a
    starter host is born with Max Sites 7, `ManagedHost::STARTER_PLACES`). When the host answers, the node is installed and
    awaits its certificate, the site agent's key is recorded
    (`cvp_expected_site_key`), the welcome email goes out, and the row is
    done. With no starter host with room the paid row waits at `ready`, the
    board says so and the operator is alerted once. A place is reserved under
    one lock (`ManagedHost::reserve_starter_place`), at payment and by the
    worker, so two payments never share the last place; when a place is taken
    and `server_manager_starter_free_places_alert` free places or fewer are
    left (default 2), the operator is emailed to make another starter host.
    A starter host has no port 25, so a finished site gets its own slot on the
    mailbox plugin's relay fleet (a Managed site, on a server of its own, runs
    its own mail server and takes no slot): its fleet seeding is queued
    (`cvp_fleet_seed_state`, see the mailbox overview, *Two ways a slot is
    granted*), the site enrolls itself, and **Inbound mail**
    (`ProvisionSiteInboundMail`, a phase of the umbrella) places the MX and
    ownership TXT its domain needs (`FleetService::site_inbound_records()`):
    published additively on a name registered through us, or listed for the
    buyer on their sites page otherwise (`cvp_inbound_dns_state` `published`
    or `buyer`). A record we did not set is never overwritten: one in the way,
    a zone that cannot be read, or a record skipped is reported and asked
    again next pass; a drifted record of ours is updated.

Every mode ends the same way: the server reports its site installed, the
welcome email goes out, and `ProvisionPendingSsl` turns HTTPS on once DNS
resolves.

A customer-cloud buyer can have their **domain name** registered for them in
the same payment — see **Managed domain registration** below. The choice is
made on the configure page, and when it is made the buyer never touches DNS.

### The buyer configures first, then pays; payment activates

Nothing about a customer-cloud site is asked in the cart. The buyer describes
it on one page, **`/profile/server_manager/configure`** (signed-in only; the
Managed product page sends a buyer with no configured site there). A visitor
with no session is sent first to **`/server_manager/start`**, step 1 of three:
the account, offered as sign-in and sign-up side by side with no preference.
Both forms post to the start page, which hands them to `login_logic` and
`register_logic` — so every gate those hold (throttles, activation, the
second-factor divert, the bot defences) holds there — shows a refusal in
place, and lets every success land on the configure page through the
session's return slot. Every page on the path carries the step strip
(`ManagedSiteDraft::steps_html()`: 1 Your account, 2 Your site, 3 Payment;
the summary, whose one button is Continue to payment, is step 3). A buyer
who confirms their email from the activation link lands on Your Sites, signed
in when the link is recent (the plugin claims anyone with a site or
a draft through `contracts.activation_landing` in its `plugin.json`; see
[Account Security](../../../docs/account_security.md)). The setup page uses
the bare purchase layout (`noheader`), as the cart, checkout and confirmation
do. On the confirmation page the site's line says its own case
(`CustomerCloudFulfillment::after_purchase_message()`): whose server it is
built on, a registered domain or one of the buyer's with its one DNS step, a
licence bought with it, a Linode connection still owed, an unconfirmed email.
The product's fixed message is not used for it. The
configure page asks for: the domain
— their own, or one this plane registers for them, with the live availability
check and price and the registrant contact block — the site's internal name,
the region (`server_manager_hosted_regions`; one region in the list means the
field does not render), and the site admin email. **Save and continue**
validates everything (`ManagedSiteDraft::save_and_freeze`, with the domain
gates in `ManagedDomainIntake`; the admin email must be at a domain that
receives mail, the rule the new site's account applies, since a refused address
leaves that account as the username `admin`) and writes a **draft provision**: a
`cvp_customer_cloud_provisions` row with `cvp_origin = buyer` at status
`pending_payment`, carrying the domain source (`cvp_domain_source`: `own` |
`register`), the frozen domain-year quote (`cvp_domain_quote`, `_time`) and
the sealed registrant block (`cvp_registrant_sealed`). **A draft holds
nothing** — no instance, no domain, no slug — and the pipeline cannot see it
(`draft` and `pending_payment` are outside every phase's query).

**Continue to payment** is a single-button form posting `product_id`,
`product_version` and `managed_site=<draft id>` at the product's own URL, so
the store's `product_logic` adds the line exactly as a product-page submit
would. `ManagedSiteRequirement` — contributed by `CustomerCloudFulfillment::
extraRequirements()`, never attached by hand — is the whole coupling: it
renders no fields, `validate()` refuses anything but the signed-in buyer's own
`pending_payment` draft, `process()` stores the draft id (`managed_site`) and
the freeze time (`managed_site_frozen`) in the line's form data plus, when
registering, the frozen quote under the keys the registration guard reads
(`managed_domain_price_line`, `managed_domain`), and `extra_cart_lines()` adds
the domain-year line from that frozen quote without ever re-quoting.
While another site of the same plan is in the cart the button gives way to a
sentence saying so (`ManagedSiteDraft::other_site_in_cart`): the plan's product
takes one line per cart (`pro_max_cart_count`), so sites are paid for one at a
time.

The draft's states:

| State | Meaning | Buyer actions on the sites page |
|---|---|---|
| `draft` | editable; expires after `server_manager_draft_days` (default 14) with no order item | Continue, Delete |
| `pending_payment` | frozen; the cart line was built from it | Finish payment (the cart, or a fresh add), Edit, Delete |

**Edit** on a frozen draft returns it to `draft` and drops its lines from the
buyer's cart (the hosting line and the domain-year line). A copy of the line
elsewhere is stale from then on: `CustomerCloudFulfillment::checkAvailability()`
— asked through `FulfillmentRegistry::cartRefusal()` with the line's form data,
on the checkout page before any payment session is created and by the charge
handler before it charges a card, never after money has moved — refuses a line
whose draft is not `pending_payment`, not the buyer's, or was frozen again since
the line was made, with *You changed your site setup after adding it to the
cart. Remove it from the cart and continue to payment again.* The checkout page
shows the sentence in place of the payment forms. A line that goes bad between
the payment session and the buyer's return is `fulfill()`'s to report (below).

**Payment activates.** `fulfill()` loads the draft the paid line names,
requires `pending_payment` and the buyer's ownership, and moves it to `ready`
with `cvp_external_order_item_id` stamped, `cvp_hosting_mode` from the
product's reference, and `cvp_mail_state = pending` on the operator's account
(or `pending_connect`/`ready` by the buyer's grant on their own). When the
draft registers a name, the `rdm_registered_domains` row is created here from
the sealed registrant and the frozen quote, and the draft's copy of the
registrant is erased. A slug or domain already held by a provision past
payment fails the activation closed: the row keeps the paid order item at
`failed`, so it is on the operator's board, and the alert names the clash.
Any refusal at `fulfill()` is logged and emailed to the alert recipient with
the order item id — the order is paid, so it is a person's task.
On the operator's account an order past the per-buyer limit is not activated but
**held** (status `held`, nothing built) until a person presses **Approve** or
**Refuse** on the board; see [Hosted tier § One buyer, a few sites](hosted_tier.md#what-the-buyer-sees).

The **Drafts** phase of the provisioning umbrella (`SweepSiteDrafts`, first in
the sequence) soft-deletes a `draft` whose last change is older than
`server_manager_draft_days`, and returns a `pending_payment` row that old to
`draft` (its quote is stale). Both measure from `cvp_update_time`.


### Activation — the Provisioning page

**Server Manager → Provisioning** (`/admin/server_manager/provisioning_setup`)
activates the pipeline. It is six tabs (`?tab=`), one subject each: **Setup**
(the job agent, the store API connection, scheduled tasks, emails), **Hosting**
(the cloud accounts, below; the Linode sign-in app; a new server's region,
type, image and the Linode referral URL), **Hosted tier** (see
[Hosted tier](hosted_tier.md)), **Shop** (the domain question, products), **Domains** (registration) and **Cleanup** (the
test-account cleanup). Every requirement shows a live status badge, and each
automatable step is a one-click, idempotent action backed by
`includes/ProvisioningSetup.php` — mint the store API service user
(permission 8, a machine account (no website or password sign-in; its key keeps working), password recovery disabled, a random `provisioning-<hex>@<host>`
address; found by the id in the managed setting
`server_manager_provisioning_service_user_id`, never by address — an account
at the old `provisioning@<host>` address is adopted once only when it owns the
configured key, otherwise a new account and key replace it) and machine
key and write the API settings (with a loopback probe badge, which asks for
one domain answer with `numperpage=1` and, when it fails, shows why: the HTTP
status and the API's own error, or the connection's; and key rotation), create the domain Question, save the
email settings, activate the scheduled tasks (the provisioning umbrella, which
runs the draft sweep, order polling, customer cloud, SSL and the
managed-domain phases in one pass, plus the core Send Queued Emails task that
drains the welcome-email queue), the domain-registrar credentials and
promotion code, and the customer-cloud settings (referral URL, instance
defaults). The page also shows what stays manual: opting a starter host in and
registering the Linode OAuth app. When the store
is a remote site rather than the management node itself, the service key is
minted on the store site and its values entered in the API settings fields.

### Cloud accounts

The **Hosting** tab holds the cloud accounts of ours this management node
creates and manages servers in (`OperatorCloudAccount`,
`oca_operator_cloud_accounts`), at Linode or Hetzner (`oca_provider`). Each
account's driver is its provider's (`ComputeDriverRegistry`, in
`includes/cloud_compute/`): everything that acts on a server or an account asks
the registry for it, and asks the driver for a capability (an address swap, a
plan list, an activity log) before using one. Each is added one of two ways:

- **By API key**, pasted once, with its provider. The provider is asked first
  for the account's name, company and the token's scopes
  (`OperatorCloudAccount::add_key()`); a token it refuses saves nothing. A
  Hetzner Cloud token reaches one project with every right it was made with and
  never expires, and Hetzner's API does not name the project, so it is added
  under the name typed with it, and a check keeps that name. The key is sealed
  (`oca_operator_cloud_accounts.oca_credential`), never shown again, and never
  reaches a machine this node creates. **Replace key** takes a new token for the
  same account (`replacement_refusal()`: the provider's name for it must match,
  or, where the provider names none, the token must reach every server on
  record in it), since every server in the entry would follow it.
- **Connect with Linode**, a sign-in through the platform OAuth2 core (consumer
  purpose `operator_cloud`, `OperatorCloudConsumer`; superadmin only). Linode
  grants two hours and no refresh, so the entry shows the time it ends, then
  shows expired with **Reconnect**, and is offered nowhere: right for one server
  in somebody's own account, wrong for an account the node keeps managing.

Each entry shows the provider's name for the account, its company, who added it
(a record only: removing that login removes nothing), the scopes it lacks with
what each is for (`OperatorCloudAccount::SCOPES`), and how many servers are in
it. **Check** asks the provider again. The company `Joinery Test disposable`
flags the test account. A credential the provider answers 401 (at a check, or
in the daily transfer watch) marks the entry refused until it is replaced.
**Remove** erases the credential and keeps the row, so a server in it still
says which account it was in.

**The default** (`server_manager_default_cloud_account_id`) is where a server
goes when nobody chose one: a hosted order, and the account chosen first on the
forms that create a server. It cannot be a Linode sign-in, nor the test account
on a node that holds any other account (`OperatorCloudAccount::default_refusal()`),
and it cannot be removed while it is the default.

**Every server knows its account.** A provision in one of our accounts names it
(`cvp_oca_operator_cloud_account_id`; a customer's names
`cvp_cca_customer_cloud_account_id`, never both). A new server in our accounts
that names none is given the default when first saved. Everything done to a
server later uses its own account's credential
(`HeldCloudAccounts::provision_token()`): creating it, reverse DNS, a handover,
an address swap, shutting a hosted site down, removing its node. A server whose
account is no longer held (removed, refused, or a sign-in that expired) gets the
reason instead, and removing its node asks the person to confirm the machine is
gone. The hosted tier's transfer-pool alert reads the default account.

Customers' connected accounts are listed below ours, read-only: who connected
each and when. Only the customer reconnects one, from their own Connect page.

Migration `sm_019_operator_token_to_account_list` makes a single operator token
held in settings the first entry and the default, and points every server and
transfer record that named no account at it.

A server is created where the provision says, else at the Hosting tab's region,
plan and image when it is at Linode (those settings are Linode's), else at its
driver's own defaults (`ProvisionCustomerCloud::create_choices()`; Hetzner's:
`fsn1`, the cheapest x86 plan sold in the provision's location, `ubuntu-26.04`).
A plan is sold in a location when Hetzner's own entry for that location in the
plan's list says it is available now and not being withdrawn; its price list keeps
naming a location the plan is withdrawn from or sold out in. The provider's own disk
encryption on it is recorded when it is made (`cvp_provider_disk_encryption`),
and for an older server from the provider's listing by the daily transfer watch,
for the node page's count of the layers its data sits under
(`DataRootLayers`). Hetzner has no disk encryption of its own.

The management node holds no SSH key and stores no root password. A provider
will not make a server without one, so the driver makes a random one for that
call and forgets it: nobody holds it, and SSH never takes it (the first boot
turns SSH password login off). At Hetzner, which
cannot be told one, the server's first-boot user data sets it from its SHA-512
hash with `runcmd` (`usermod -p`), after cloud-init's password module: Hetzner's
own vendor data sets root a random password of its own in that module, after
any the user data names there, and asks for it to be changed at first login,
which the user data turns off. Only the hash is in the user data, which
Hetzner's metadata service hands to any process on the server. Nothing of the
platform's is ever placed on the machine. The install runner never reads a
key file, and `config/` on the management node contains none.

### Test-account cleanup

A management node that holds a cloud account flagged test (see *Cloud accounts*) cleans each such account up on its own, one at a time. The **Delete Old Test Servers** task (`TestCloudCleanup`) runs hourly and is off until turned on under Scheduled Tasks. It deletes servers, and storage volumes attached to nothing, that are older than `server_manager_test_cloud_max_age_hours` (24 when it is blank or not a number).

**The safety catch is the account's own name.** Every run reads the account's company name from the provider (`CloudAccountCleanup::accountCompany()`; on Linode, Account Settings, which needs `account:read_only`). It deletes only when the name is exactly `Joinery Test disposable`. On any other account, or when the name cannot be read, it deletes nothing on that account. It then records the refusal, and `plane:test_cloud_cleanup` opens on this management node's own node, naming the account and the company it found. The incident clears when a run passes or the task is turned off. A live account flagged test by mistake, or the task turned on at a production management node, therefore deletes nothing. No site setting can make an account count as disposable.

**Test servers are small.** On an account whose company name is `Joinery Test disposable`, every driver's `createInstance()` first asks `TestCloudCleanup::refuse_oversized_server()`, and a plan with more memory than `server_manager_test_cloud_max_memory_mb` (default 1024, Linode's 1 GB plan) is refused before anything is made, whichever path asked: a site's provisioning, a relay shard or a site copy. A plan the account does not list is refused too, since its size cannot be checked. Raising the limit is the owner's decision. Hetzner has no account company name, so its test project is not covered, and its smallest plan is larger than 1 GB.

**Never deleted:**
- anything tagged `keep` at the provider (any case);
- a server at the address of a live managed node here, IPv4 or IPv6, by the transfer watch's address rule. It is listed as held, so the operator tags it `keep` or removes the node first.

A live-proof test build's node (`mgn_agent_test_build`, see *Live proofs of agent words*) holds no server: its server goes at its age like any other, and the node is removed with it, so a run killed part way leaves nothing behind.

A server or volume whose creation time cannot be read is left alone.

A deleted server's address records go with it: every A and AAAA record in the test zones (`TestCloudCleanup::DNS_ZONES`, joinerytest.com) that names one of its addresses, under any name, whichever test account the server was in. The zone lives in a Linode test account, and that account's own token removes the records (`TestCloudCleanup::zone_holder()`, `LinodeDnsDriver`, which needs `domains:read_write`). A record left on a released address would name whoever the provider gives that address to next. Records that cannot be read, a record the provider refuses, or no held account holding the zone are each reported as a failure of that run; the servers still go.

The Cleanup tab of the Provisioning page shows the task's state, each test account with the scopes a run needs that it lacks (`linodes:read_write`, `volumes:read_write`, `account:read_only`, `domains:read_write`), and the last run per account: what it deleted, held and kept, or why it refused. **Preview the next run** asks the provider what a run would do now on each test account and deletes nothing. A failed delete, or volumes that cannot be listed, is reported in the run's message without stopping the rest.

### Discard test site

A provision whose server is in a cloud account of ours flagged test (a test-mode purchase or an admin's rehearsal) shows **Discard test site** under Cloud provisions on the dashboard. It needs permission 10 (`discard_test_provision`), and the domain is typed to confirm. One click clears the site away (`TestSiteDiscard`):

- its server, at the test account;
- in the test zones, every record at or under the site's own name, and every A and AAAA record naming the server's addresses;
- its mail subaccount at SMTP2GO, closed with its SMTP user and webhook (one already closed is left as it is);
- its backups, from every live storage space its nodes own;
- a test-mode order's subscription, cancelled at once in Stripe's test mode (the test charge stays);
- the site's node, and the node of its Docker host when the server hosts only this site. The provision and its hosted trial go with them; a provision that never got a node is removed with its trial directly.

The safety catch is the test-account cleanup's: the account's company name, read from the provider at the click, must be `Joinery Test disposable`, or nothing is deleted. It is refused for a site bought with a live payment, while the site is still being built, while its server also hosts another site, while another site's domain sits under its own, while a box it would remove is on the Main side of the dashboard, and while a copy of the site is under way. A server tagged `keep` at the provider is deleted too: the tag spares a server from the nightly cleanup's age limit, not from a person discarding it.

The subscription is cancelled on Stripe's test side whichever side the clicking session is on (`TestMode::on_test_side()`). One already cancelled there counts as done, and so does a mail subaccount SMTP2GO no longer lists.

Each step skips what is already gone, so a click that stops part way (a provider refused one step) is finished by the next. The records here go last, and only once every step before succeeded: until then the provision names what is left and stays on the board, and the message lists what was not done. A domain bought for the site is parked on the Domains page, as on any removal. Records for a domain outside the test zones are left.

**A Starter site, in a container on a shared host.** Its row names no cloud account and no server, because the server is its host's and holds other sites. It is a test site when its host is on the Test side of the dashboard; the account the safety catch reads is the one the host machine's own record names, or, for a host made by hand, the test account held here. A host whose own record names a main account is never a test host. The same answer decides where the site's mail goes (the test-site mail trap). Discard never deletes the host's server, never removes the host's node or record, and deletes only the DNS records at or under the site's own name, since the host's address is shared. Its container is removed by its host through *Permanently Delete Site*'s job (`decommission_node`, where the site approves its own removal), which the first click queues; nothing else is removed until the host has verified the container gone, because the approval is given on the site and needs its name and mail to still work. Click **Discard** again after that and the rest goes. A site that never stood up (a failed install) has no container to remove and goes in one click.

**A test purchase on the buyer's own cloud account.** Its row names no account of ours, so it is a test site by its order alone: one bought in test mode is offered, one bought with a live payment never is. Its boxes are filed as the customer's, which the dashboard lists on the Main side, and that is accepted here; a box filed as ours on the main account still refuses it. A test buyer connects the test account, so the server is looked for in the test account held here and deleted when it is there. A server that is not there is in an account we hold no key to: it is left running, and the message says to delete it there. Everything else goes as for any test site. The test-site mail trap applies only to sites in our own test account.

### What stays manual

The Provisioning page reports these, and cannot do them:

0. **Job agent.** Every job the pipeline creates sits pending until a
   joinery-agent polling this site's queue claims it. Install the agent on
   the management node's host (`sudo bash joinery-agent-installer.sh --config
   <Globalvars_site.php path>`, built from the agent repo's
   `build_installer.sh`); hosts without systemd are detected and supervised
   via cron. The page's agent badge must show Online before anything below
   can execute.
1. **Per hosting product.** For customer-cloud fulfilment, pick **Customer
   cloud server** under Purchase grants; that stamps the provider, and the
   buyer configures the site on `/profile/server_manager/configure` before
   paying — nothing is attached to the product by hand. For a buyer-account
   product, put the Connect link
   (`https://<management-node-host>/profile/server_manager/connect_cloud`)
   in the after-purchase message; the Connect page is deliberately in no
   member menu. To sell domains on the configure page, see **Managed domain
   registration** below.
2. **Starter only.** Make a starter host with **Install New Node → Install
   Type: Starter host** (a cloud instance, Ubuntu 26.04, `g6-standard-2` =
   4 GB): the install is `install.sh docker --site-engine --multi-tenant` with
   no site (`cvp_starter_host`), and when it finishes its host record is made
   a starter host at the instance's IPv4, its own node as the host's agent,
   Max Sites 8, Provisioning off (`ProvisionCustomerCloud::make_starter_host`).
   Its data root takes the whole disk at install (`joinery_data_root.sh create all`),
   since each site's disk allowance is promised out of its size; its own agent's
   join is approved with no person, and so is each Starter site's.
   Once its agent is connected and its host report says its sites run on
   `podman`, turn Provisioning on from the host's Edit page. Starter is offered
   on the configure page only while a starter host has room. Its IP is sent to
   customers as the DNS A-record target, so it must be routable.
3. **Buyer-account fulfilment only.** Register the OAuth client in Linode
   Cloud Manager (Profile → OAuth Apps → Create OAuth App, **not** public,
   callback `https://<management-node-host>/oauth_callback`) and enter the
   client id and secret at **Admin → System → OAuth Providers**. The referral
   URL from Cloud Manager → Profile → Referrals goes in the page's field.

### Verifying end to end

1. Place a test order for a hosting product with a test domain (for a
   customer-cloud product: configure the site on
   `/profile/server_manager/configure`, Continue to payment, pay).
2. Wait up to 15 minutes for the next provisioning run.
3. The buyer's Connect page shows progress (buyer account), or the buyer's
   sites page does (hosted).
4. When the server reports its site installed, the welcome email reaches the buyer.
5. Point the test domain's A record at the node IP.
6. The node's SSL badge flips from `pending` to `active` on the next
   Provision Pending SSL run once certbot succeeds.

### Failure modes

| Symptom | Likely cause |
|---|---|
| No node appears after 15 min | API credentials wrong (the page's probe badge) — check the provisioning task's last run in Scheduled Tasks |
| `[hosting] Paid but not activated: order item N` | The paid line's draft was not `pending_payment` (edited after the line was made, deleted, or another buyer's), or its name is held by a live provision. The order is paid; look at the provision on the dashboard and resolve with the buyer |
| A site card says the name was taken before it could be registered | The registrar reported the name gone after payment (`rdm_taken_time`). The buyer chooses another name on the same card, at the paid price or less; the row returns to `pending` and registers on the next tick. If the box already exists, the operator is emailed to rename it by hand |
| Node stuck at `install_failed` | The install failed — read the reason and the end of the server's log on the node page, then Retry Install |
| SSL stuck at `pending` for hours | DNS not pointing at the node — `dig domain.com` |
| SSL badge `failed` | ~16 hours of certbot failures — job output names rate limits or DNS |
| Welcome email not received | The store's queued email queue; `welcome_from_email` must be SPF/DKIM-authorised |
| Domain field says registration is unavailable | No registrar credentials, or no domain-year product selected — the page's Sellable badge names which |
| Domain row `pending` with a transient error | The registrar is refusing or unreachable; the queue page shows its words. An IP-allowlist error names the address to add |
| Domain row `failed` | Terminal — name taken or refused. Resolve with the buyer, then Retry from the Domains page |
| `[managed-domain] Paid but never registered: order N` | The buyer kept the domain line and dropped the hosting line. Refund the domain line, or register and file the row by hand. Reported once per order |
| Domain row `failed` saying the order did not pay for it | The domain-year line was removed or repriced in the cart. Nothing was registered — settle the difference, then Retry |
| Domain registered but mail records never publish | The box's mailbox provisioning refused, or the mail leg stopped — the row's error says which. A DKIM key not yet generated keeps the step open on purpose |

### Customer-Cloud Fulfillment

The buyer connects their Linode account once at
`/profile/server_manager/connect_cloud` (the **Connect page** — also the
re-connect page if a grant is later revoked). The grant flows through the
[platform OAuth2 core](/docs/oauth2.md) (provider `linode`, consumer purpose
`customer_cloud`, scopes `linodes:read_write`, and `ips:read_write` with
`firewall:read_only` for a site copy's switch-over by IP swap — no account or
billing access). Tokens are SecretBox-encrypted on the buyer's
`CustomerCloudAccount` row. **Disconnect** on the same page deletes them
(`clear_grant()`); it is refused while a server is being built on the grant, its
agents still wait to be let in, or a site copy's switch-over acts on one of the
account's servers (`in_use_by()`). Nothing is withdrawn at Linode: the grant
stays listed there until it runs out or the owner removes it.

Each provision is a `CustomerCloudProvision` row that the
**Provision Customer Cloud** scheduled task advances:

`pending_connect` → (grant arrives) → `ready` → instance created on the
connected account with the site's first boot → `booting` → running + IP →
ManagedNode → `installing` → the server reports in → `done` (or `failed`,
which alerts the ops address).

An ask for a server that is not answered does not prove that none was made, so
the next pass looks for one by its name (`CloudInstancesByLabel`) before it
asks again. The name carries the provision's id. When the account lists exactly
one server with it, made after this order's run was opened, and that run still
waits with a live token, it is this order's: its id is recorded and the build
goes on. Otherwise the provision fails with an alert that names the server, and
**Retry setup** looks again once a person has deleted or renamed it at the
provider. Nothing here deletes a server.

Provisions have three origins (`cvp_origin`):

- **buyer** — created by the buyer on the configure page before paying, and
  activated by the paid order (see **The buyer configures first** above).
  Installs fresh + Docker, and sends the buyer welcome email on completion
  (the order-item linkage drives it). The welcome email points to the sites page's
  one DNS list when the buyer brought their own domain (no registration row on
  the order; see hosted_tier.md, *Buyer DNS*), and says there is nothing to add
  when this plane registered it.
- **order** — created by the Orders poll from a shared-store order. Starts at
  `pending_connect`, installs fresh + Docker, and sends the buyer welcome
  email on completion.
- **admin** — created by the Install New Node form's cloud-instance target.
  Starts at `ready` (the admin picked an already-connected account), carries
  its install parameters on the row (`cvp_docker_mode`, `cvp_install_mode`,
  `cvp_source_node_id`, `cvp_port`, `cvp_sitename`),
  and sends no welcome email. The row belongs to the grant owner
  (`cvp_usr_user_id`), so a stale grant is re-connectable by the person who
  can actually re-consent.

If the buyer hasn't connected yet, they get an email pointing at the Connect
page; the page's create-account link uses `server_manager_linode_referral_url`
so new Linode signups carry the referral credit. A token-refresh failure or a
provider 401 parks the provision back at `pending_connect` and flags the
account link — a fresh grant resumes it automatically. A refusal to create
the server in the buyer's own account (its limit of services, an unpaid
balance) parks it the same way with `cvp_error` beginning
`CustomerCloudProvision::PROVIDER_REFUSED` and the provider's own words
(`CloudComputeException::$provider_reason`): Your Sites shows those words above
Connect, the buyer is sent `hosting_provider_refused`, and connecting again
builds the site. The same refusal on one of our own accounts fails the
provision and alerts the operator.

**Customer-owned node semantics:** the resulting node is a normal
`ManagedNode` (installs, upgrades, uptime checks, SSL all apply). Provisioning
is keyless — the instance is created with no SSH key of ours, so
`mgn_ssh_key_path` is empty, and with a random root password nobody records
(the cloud driver makes it for the one call and forgets it); the machine is
managed by its own agent, which joins at install and whose join is approved
here.

**No root password is recorded.** A failed install's server stays for review,
and is opened at the provider's console after a password reset there (Linode
and Hetzner both offer one in their own panels; Linode's needs the server
powered off). A finished provision leaves the dashboard's list when it is
`done`.

**A join from a provisioned machine is checked with the provider.** The join
records the client address this plane can vouch for (behind Cloudflare, the
client header only from a verified edge). When that address is a provision's
instance, the join card names the provision, instance and age; approval asks
the provider for the instance and refuses unless it is `running` at that
address and the node being approved is the provision's site or a host record
at its address. A second join from that address after the node's agent is
admitted is refused and logged as an alarm. A docker provision's
container gets `mgn_mgh_managed_host_id` (its placement record, minted at booting), and
the host's own agent, once approved, is named in `mgh_mgn_managed_node_id`. The
server is the customer's property: cancelling their subscription stops
management, never touches the instance.

The install runs on the new server itself: it is created with the `site`
payload's first boot (`SiteRolloutPayload`, a [server rollout](../../../docs/server_rollouts.md)),
which the provision asks for before the create (`cvp_sro_server_rollout_id`
names the run). The script fetches the release this management node pinned
by hash, fetches the site's first admin password once (the rollout's `secret`
call), runs the installer with the provision's options, installs any root
keys (`cvp_root_ssh_keys`) and closes root password login over SSH, and
reports the lines its agents' keys and the container's port were printed on.
The report completes the node (its state, its certificate wait, the port, the
agents' keys for their automatic admission) and sends the welcome email. A
script that stops posts the end of its log, which the node page shows; the
whole log is `/var/log/joinery-first-boot.log` on the server, which a failed
install leaves in place. Every shape travels it: fresh, copy (a dormant copy
of another node's site) and bare (a Docker host with no site). Fleet enrollment
seeding (the mailbox plugin's `FleetProvisionSeeding`) is the `fleet_enroll`
primitive on the new site's own agent, so it waits for that agent to pair:
`cvp_fleet_seed_state` goes `pending` at completion, `dispatched` once the node
reports the primitive, then `done` or `failed` by the job's answer.

**One layer of encryption, never two.** Every new server is born under the
provider's own disk encryption: the task asks `disk_encryption: enabled` at
create wherever the region lists Linode's "Disk Encryption" capability
(`CloudRegionFacts::regionInfo()`), and sends nothing where it does not (Hetzner
has no disk encryption of its own). That is the encryption servers use.
Encrypting the data root ourselves ([Encrypted data root](/docs/encrypted_data_root.md))
is untested and off on every machine; where it is being tested, a server whose
data root is encrypted by us has the provider's layer off instead.
`cvp_data_root_encrypted` decides it, set when the
provision is created and only where the core setting
`data_root_encryption_offered` is on (off by default): a hosted order or an
activated Managed draft on our account, Remote Install into one of our
accounts, and a site copy onto a new server, whose layer the Copy tab decides
from where it is born (`SiteCopyRunner::copy_encryption()`): in one of our
accounts, ours; in its owner's account, ours sealed to the site's own proven
recovery key (`cvp_recovery_public_key`), or the provider's own where none
is proven. Any other server in a customer's own account is born unencrypted.
For such a provision the task refuses, before anything is created, when the
key it is sealed to is not proven (this management node's, unless the
provision names the site's own) or the region is a distributed one (where
Linode's layer cannot be turned off); creates the instance with `disk_encryption: disabled` (sent
only where the region lists Linode's "Disk Encryption" capability) and
`swap_size: 0`; saves `cvp_instance_id`, then records the provider's answer in
`cvp_provider_disk_encryption` (`enabled`, `disabled`, or `unknown` when it
gave none) at create and again at `booting`. A layer reported on fails the
provision before anything is installed, leaving the instance for its owner to
delete; unknown proceeds. The install then runs `install.sh docker` or
`install.sh server` with `--encrypted-data-root
--recovery-public-key=<that key>`.
An adopted server records what the provider's listing said and is never marked
encrypted by us; relays are born with the provider's defaults (on, in a Linode
region that offers it). The node page
says it in one line under the address: "Data root: encrypted by us · provider's
disk encryption: off" (or on, or unknown).

**Only at the install.** This management node never encrypts a server in use:
it has no button, job or agent word for it, and a server's own site cannot ask
root for it. To have a site on a server encrypted by us, copy it onto a new one
(**Create it for me** on the Copy tab), which is born with ours and the
provider's layer off.

**The escrow holder.** This management node holds the escrow secret of each
encrypted node enrolled with it (`dre_data_root_escrows`, `EscrowEndpoint` at
`/api/v1/agent/escrow/*`) and answers its boots; the node page's encryption
card shows what it holds, the last answer and refusal, the addresses a node may
ask from, and **Unlock it from here** with the recovery key in the browser. A
machine that is not one of its nodes asks to enrol on the dashboard's
**Machines asking to have their key held here**, where a person compares the
fingerprint. For a node in one of our accounts whose key holds
`events:read_only` the holder is Tier 2 (`EscrowTier2`): it reads the
provider's activity log before it answers, refuses a boot after a rescue boot,
a root-password reset and the rest, and offers **I did this myself** or a copy
from backups. The full picture: [Encrypted data root](/docs/encrypted_data_root.md).

Settings: `server_manager_customer_cloud_region` / `_type` / `_image` (instance
defaults), `server_manager_linode_referral_url`. Provider credentials are the
core `oauth_linode_*` settings (Admin → System → OAuth Providers).

The compute API surface is `CloudComputeProvider`
(`includes/cloud_compute/`) with `LinodeComputeDriver` implementing it; a new
provider is a new driver plus its OAuth provider class.

## Managed Domain Registration

A hosting buyer who does not already own a domain can buy one in the same
click as the server. At checkout they type the name they want, see live
availability and the one-year price, and fill a contact block prefilled from
their account. One payment covers both. Behind it the pipeline registers the
name, points it at their box, publishes their mail records and sets reverse
DNS — so their website answers and `jane@theirdomain.com` works by the time
the welcome email lands. No registrar dashboard, no DNS panel, no waiting on
the buyer to paste a record somewhere.

**The buyer legally owns the domain from the moment it is registered.** They
are the WHOIS registrant on day one; the operator holds only management and
billing, so that buying it could be one click. Those move to the buyer later
(see *Graduation*). Ownership is never in question and never waits on a step.

### Selling it

Two things have to be set before a domain can be sold, and until both are the
checkout field refuses the order rather than taking money for a name it cannot
register:

1. **Registrar credentials** — the *Domain registration* card on
   **Server Manager → Provisioning**. Namecheap needs an API username, an API
   key (sealed at rest), and the management node's public IPv4 address
   allowlisted in its API panel. Namecheap grants API access only to accounts
   with 20+ domains, $50 in the balance, or $50 spent in the last two years.
   A sandbox switch points every registrar call at Namecheap's sandbox for a
   full rehearsal.
2. **A domain-year product** — an ordinary store product, not publicly
   listed, with one version whose price type is `user`. Select it in the
   store's `store_domain_registration_product_id` setting. Its price comes
   from the live registrar quote at checkout, so the buyer pays one year at
   cost.

With both set, the configure page offers *Register one for me*; without them
it offers only *I own one already*. `server_manager_domain_tlds` (default
`com net org`) bounds what can be asked for. A registrar **promotion code**
(`server_manager_namecheap_promotion_code`, sealed, set on the same card)
rides every quote and every registration alike — `PromotionCode` on
`users.getPricing`, whose `CouponPrice` becomes the quote when the code
applies to the ending, and the same `PromotionCode` on `domains.create` — so
the buyer pays what the registrar charges. An ending the code does not cover
quotes and registers at `YourPrice`.

Both gates check the thing they name, not just the setting: a domain-year
product that was deleted, or whose version was deactivated, reads as unusable
and the checkout field refuses — because a silently skipped cart line would
mean registering a domain nobody was charged for.

One payment consequence worth knowing: a subscription hosting line plus a
one-time domain line is a mixed cart, and PayPal cannot process one
(`ShoppingCart::is_paypal_available()`). Deployments selling subscription
hosting with managed domains take card payment through Stripe.

### What the buyer's answer becomes

`ManagedDomainIntake` is the one gate for what a name and a registrant may
be, called by the configure page and by the taken-name alternate: the name has
to be registrable, in an offered ending, available, and not premium, and the
contact block has to be complete (including a phone number with an explicit
country code — a bare number is refused rather than guessed at, because
guessing puts a stranger's country code on a public WHOIS record). The quote
is the registrar's, live, at the moment the buyer presses Save and continue.

That quote is frozen on the draft and drives two things. It becomes a
**second cart line** against the domain-year product when the buyer continues
to payment, priced through the existing `prv_price_type = 'user'` path — a
line rather than a surcharge because a line carries its own recurrence, and a
one-time fee folded into a subscription line would bill every cycle. And at
activation, `CustomerCloudFulfillment` files the `rdm_registered_domains` row
for the pipeline to work from, from the draft's sealed registrant and frozen
quote. Nothing price-shaped is ever read from a browser.

**When the name is gone after payment**, the registration phase parks the row
`failed` with `rdm_taken_time` stamped, and the buyer's sites page offers an
alternate name on that card. The alternate is gated the same way (shape,
ending, availability) plus one rule: its quote must not exceed what was paid
(`rdm_price_paid`). Submitting it returns the row to `pending` under the same
paid-line guard; the provision's own domain and slug follow while no box
exists yet, and once one does the operator is emailed to rename it by hand.

### Fulfillment

`ProvisionManagedDomains` runs as a phase of the provisioning umbrella task
and takes at most one step per row per tick:

| Step | Guard |
|---|---|
| register the name with the buyer as registrant, WHOIS privacy on | `rdm_status` is `pending` |
| publish apex + `www` A records at the box | `rdm_dns_bootstrap_time` |
| ask the box for its mail records and publish them | `rdm_dns_mail_time` |
| set the PTR to `mail.<domain>` | `rdm_ptr_time` |

Each null timestamp is an outstanding step retried next tick; a stamped one is
never redone. Registration is guarded by status rather than a timestamp
because a stamp written after a charge is one crash away from a second charge
— and when the registrar reports the name unavailable, the phase asks whether
*we already hold it* before concluding someone else took it.

The web records unblock certificate issuance, so `ProvisionPendingSsl`
succeeds without the buyer doing anything. The mail records are **not**
computed on the management node. The box is asked, as a
`managed_domain_prepare` job on the agent channel whose whole vocabulary is the
domain: the node runs
`plugins/mailbox/utils/managed_domain_prepare.php` against its own site, makes
the domain mail-ready, and prints the record set
`InboundEmailSetupCheck::dnsPlan()` prescribes — the box is what knows its own
topology, SPF shape, DKIM key and Joinery Direct state, and a management node
that guessed would publish a plausible set the box does not match.

The answer therefore lands on a later tick than the question, and the mail step
is a four-state check rather than a call: a completed and unread job is read,
published and marked consumed; a job in flight is waited for; a finished one is
re-asked after `PREPARE_RETRY_GAP_MINUTES`. **Reading it exactly once is what
makes the incomplete answers work.** A record set returned without DKIM is
published anyway (MX and SPF are what make mail arrive) but the step stays open
until the signing key is included — and without the consumed mark, that same
answer would be re-read and re-published every tick and the signing key never
asked for again. The lookup is scoped to the domain as well as the node,
because a shared host carries many managed domains. A node whose agent does not
offer the primitive writes the reason onto `rdm_error`, where the Domains page
shows it, and is retried rather than failed.

**Before anything is bought, the order is checked for the money.** The
checkout answers and the payment are two separate objects, and the cart lets a
buyer separate them: every cart line carries its own Edit and Remove, so the
domain-year line can be deleted — or repriced through its own product page —
while the hosting line carrying the answers is submitted unchanged. The intake
reads the hosting line, so without a check the domain would be registered on
the operator's card for free. The rule: the order must hold a paid
domain-registration line worth at least the quote, and each such line backs at
most one registration. Anything else parks the row with an alert. That turns
every one of those doors into something an operator sees rather than a silent
loss.

Publishing always goes through `DnsReconciler` in additive mode, never a
driver's raw call: Namecheap's `setHosts` replaces a zone's entire host list,
and additive means the pipeline can create records a zone lacks but never
overwrites something a person put there. A shared-host row stamps the PTR step
immediately — one address serving many domains has no per-domain PTR to set.

The mirror case has its own sweep, because there is nothing to run it from. A
buyer who removes the *hosting* line from the cart and keeps the domain line
pays for a domain year whose intake never fires — no row is written, so no
queue could ever show it. `ManagedDomainWatch` therefore looks for the
arithmetic signature directly: an order with more paid domain-year lines than
registration rows. It reports each such order once (a high-water mark over
order-item ids), and gives a fresh charge fifteen minutes to file its row
before judging it.

A terminal failure parks the row at `failed` and emails the provisioning alert
address. It is never auto-retried: a name someone else took needs a
conversation with the buyer, not another attempt.

### Ownership and graduation

Legal ownership is immediate and never moves. What moves is custody —
`rdm_graduation_state`, running `operator_managed` → `push_requested` →
`push_sent` → `self_custody`.

While the domain sits in the operator's registrar account, its renewal bills
the **operator**, and the platform never renews a buyer's domain and never
fronts the cost. So the domain has to reach the buyer's own account before its
first expiry. `ManagedDomainWatch` is what makes sure it does:

- It sweeps for domain years that were paid for but never registered (above).
- It refreshes the expiry from the registrar at most weekly.
- At **expiry minus six months** it pushes a custody state to the buyer's box,
  and `ManagedDomainNotice` starts rendering a take-ownership notice there —
  calm at first, sharper at 30, 14, 7 and 1 days. That notice is the buyer's
  first mention of graduation anywhere; nothing in the setup wizard or the
  welcome email raises it. It is shown to permission-5+ users only, never to
  the site's visitors.
- A name with no notice to show, because its site is gone or shut down or
  because its DNS or mail step never finished, is watched the same way and its
  buyer is emailed instead, six months, 30 days and 7 days before the expiry
  (`HostingBuyerNotices::tell_domain_expiry()`).
- Once a push is in flight it asks `inAccount()`. **False is the success
  signal** — the domain has left the operator's account — and flips the row to
  `self_custody`, updates the box, and emails the buyer a confirmation with
  the auto-renew reminder.

The buyer's side of it is `/profile/server_manager/domain`: create a free
registrar account, tell us its name, then finish in their own dashboard. That
middle step is the only part that happens here, and submitting it queues an
operator task — Namecheap's Change Ownership push has no API. The push itself
is free and immediate, and DNS records, WHOIS privacy and auto-renew settings
all survive it.

### The operator queue

**Server Manager → Domains** (`/admin/server_manager/domains`) is ordered by
what needs a person: hand-overs waiting for a dashboard push first, then
terminal failures with a Retry button, then every domain as a ledger with its
status, custody, expiry and per-step progress.

### Node settings

Four core settings, declared `managed` so the node's own settings page does not
offer them and the management node is their only author:
`managed_domain_name`, `managed_domain_expiry_time`, `managed_domain_state`,
`managed_domain_manage_url`. Empty `managed_domain_state` renders no notice,
which is what every deployment that did not buy a domain this way has.

They are written by a `managed_domain_notice` job, and **the setting names are
not on the wire**. The job carries four VALUES; which settings they land in is
decided by `utils/managed_domain_notice.php` on the node, which writes them
through `Setting::put` — so an undeclared name is refused by the declared-
settings gate, and a generic write-a-setting job that could reach the rest of
`stg_settings` does not exist.

`ManagedDomainWatch` **converges** on that state rather than pushing at it: each
tick computes what the box should be holding, compares it against the last
notice job that completed for that node and domain, and files one only when they
differ. A push that failed therefore self-heals on the next tick, and
`rdm_prompt_pushed_time` — the record that the buyer has seen the take-ownership
notice at all — is stamped from a job that COMPLETED carrying a state that
renders one, never from a dispatch.

### Adding a registrar

`DomainRegistrarProvider` (`includes/domain_registrar/`) is the seam;
`DomainRegistrarRegistry` discovers implementations by interface, so a second
registrar is a class in that directory and nothing else. It covers
availability and price, registration with a registrant contact, WHOIS privacy,
expiry, a custody probe, and which DNS driver serves its zones. It has no
renewal call and no DNS methods — the platform never renews, and records are
published through the shared DNS stack by driver key.

## Joinery-run services for self-hosted sites

A self-hosted site can send its email through this plane's SMTP2GO account
and keep its offsite backups in this plane's backup storage, on credentials cut to its
own slice, for as long as a paid-through date on this plane says so. The
customer's own Managed site uses the same legs because that is what Managed
is; a self-hosted site *rents* them, and the difference is only how the
credential reaches the box. The master keys never leave this machine.

**Receiving on a buyer's own server.** A site on its buyer's own server that has
its own mail server is told at the build to receive at its own domain
(`install.sh site --mail-hostname=`, `mailbox_mail_hostname`), so the MX record
is in its first DNS list. A domain that already receives email somewhere else
keeps doing so, on every plan: the site's own MX
(`ProvisionBuyerDns::site_records_for_buyer()`) and a hosted site's relay MX
(`plane_inbound_records()`) are left out of the list and the publish box while
the domain's MX names another host (`receives_elsewhere()`), and Your Sites
says where the email goes now and which record would move it
(`mx_left_alone()`).

**Which store a site buys from.** A site's `services_url` setting names the
deployment its Connect button goes to; its default is getjoinery.com. A
management node that sells hosting names itself at every build
(`install.sh site --services-url=`, from the `services_url` build parameter
`ProvisionCustomerCloud` passes when `SmHosting::enabled()`), so a site's owner
buys email and backups from the store that built the site.

**The account link.** Nobody types a key. The site's setup wizard (Email or
Backups step) can show a button that starts the link (only on a site already linked, or
where `ServicesClient::offered()`); it mints a
single-use state and a proof, both kept in the owner's browser session, and sends them to
`/services/authorize?site=&return=&state=&challenge=` here (`challenge` is the proof's sha256). Signed out, they go through
the platform's sign-in (sign-up beside it) and come back; signed in, the page
names the site and the account and takes one click. Approval is a POST that
redirects to the site's own return address with a one-time code and the state
(`ServicesConnect::issueCode`), and the site's server collects its key with the
code and the proof: `POST /api/v1/action/server_manager/services_redeem` (code,
proof, host), sessionless (`ServicesConnect::redeemCode`). A page address is
written to web server logs, so the key stays out of it. The code is an `Activation`
code (`SITE_CONNECT`): kept as a digest, good once, for ten minutes, for that
site and that proof, and ended by a new password or a Disconnect. Collecting it
mints an `ApiKey` for the site (`ServicesConnect::mintKey`: machine, read +
write, no delete, named *Joinery services* — `apk_name` is varchar(32), so the
host is recorded on the tenant rows, not the key; its scope is
`ServicesConnect::KEY_ACTIONS`, the actions a site calls for its services and
for Help, so it reaches nothing else of the account's). The return must be on
the site's host over https. One active key per site per account: a
re-connect mints a new key, moves the site's rows to it and deactivates the
earlier one. Connecting is the site's first contact: one `ServiceTenant` row
per service is created at `unpaid`.

**The tenant row** (`svt_service_tenants`, `ServiceTenant`) is one site's
standing with one service (`mail` | `shelf`), keyed by the connected key
(`svt_apk_api_key_id`); the host is a label refreshed on every status call.
What decides is `svt_paid_until`: null means never entitled. States: `unpaid`
(no date yet), `provisioning`, `active`, `suspended` (the date passed and the
grace ran out), `released` (the customer left, or the account holder
disconnected). The four shared states are the core `ServiceTenantLadder`'s
vocabulary. The figure (`svt_figure`) is sends this month for mail — the
provider's month-to-date count, read hourly by the reconcile, nudged between
reads by the SMTP2GO webhook — and the ledger's completed bytes for backup storage.

**The actions** the site calls over its key, all under
`/api/v1/action/server_manager/`: `services_enroll` (service, host),
`services_status` (host, backups, and the site's backup schedule), `services_release` (service), and the five shelf
broker actions below. `JoineryServices` is the operator side of all of them.

- *Mail enrol* builds everything at once (`Smtp2GoLeg`, shared with
  `ProvisionHostedMail`): the subaccount capped at
  `server_manager_hosted_send_allowance`, the sender domain (the host itself)
  (zero DNS records from the provider fails loudly), and one SMTP user. The
  answer carries the send values (host, port, username, password, sender,
  HELO, hostname) and the DNS records; the site writes them and publishes
  the records. The password is never kept on this plane: a second enrol
  removes the tenant's SMTP user and mints a fresh one in the same
  subaccount, so the answer is always a working credential. A host change
  adds the new sender domain and releases the old. The status answer
  reports `domain_added` until the provider verifies the domain, probed once
  per status call.
- *Shelf enrol* mints nothing: the answer is the tenant's slug, backup storage
  path prefix, `{prefix}/{slug}/`, the 90-day retention promise and the
  bucket's coordinates — no credential anywhere in it.
- *Status* is umbrella contract C2 per service: `figure`, `allowance`,
  `paid_until`, `state`, `notice`, the first door (`action_label`,
  `action_url` — the referral settings `server_manager_smtp2go_referral_url`
  and `server_manager_storage_referral_url`, `''` when unset), `manage_url`
  (the account's Connected sites page), plus the ready-made banner row
  (`label`, `used_label`, `allowance_label`, `percent`). The call's `backups` is
  the site's word on its own backups (`ServicesClient::backupWord()`): `no_key`
  (no proven recovery key), `elsewhere` (kept somewhere other than here) or
  `ready`. It is kept on the backup storage row with the time it was first said
  (`JoineryServices::noteBackupWord()`, in `svt_nudged`).
- *Sign-up forwarding* is the public address `/server_manager/open?service=NAME`
  (`views/open.php`): it sends the visitor to the referral link stored for that
  service, or to the service's own sign-up page when none is stored. The names are
  `smtp2go` (`server_manager_smtp2go_referral_url`), `linode`
  (`server_manager_linode_referral_url`), and `backblaze` and `amazon_s3`, which
  have no referral setting and go to their own pages. A site's setup wizard links
  there for every "open an account" link on its Email and Backups steps
  (`ServicesClient::signupUrl()`), so the referral links are kept on this node only. `JoineryServices::signupTarget()` fixes the
  names it forwards and where each goes; any other name is a 404.
- *Release* removes mail's SMTP user and sender domain from its subaccount and closes
  it now (a removal that fails keeps its name on the row, and `ServiceTenantWatch` reopens the
  subaccount, removes what is left and closes it again until both are gone), or marks backup storage tenant released so the broker
  refuses it; backup storage is kept 90 days from that day (`svt_prune_after_time`) and
  then pruned. Idempotent. The subscription goes on: while one that renews pays for the
  site, the answer carries `paying` (`JoineryServices::stillPaying()`: the page where its
  owner cancels it, and the site's services that are still on), and the site's Email step
  says so with that link. A new paid-through date on released mail waits for the site's
  next enrol, which reopens the subaccount, adds the domain and mints a user.

**The backup storage broker** (`ShelfBroker`, signing with `S3Signer::presign()`): no box ever holds a
storage credential. For every object it writes or reads a site asks the plane
for a presigned URL — one request, one key, one operation, good for an hour,
SigV4-signed with the plane's own credential for the target of the storage
space it is signed in (see [Storage spaces](#storage-spaces)): a run is taken
in the tenant's active space and every link signed for it stays there; a read
names a run, or a space (`space_id`, the active one when absent). Presigned URLs are the S3 standard, so backup storage is any
S3-compatible store by construction. Five actions: `shelf_begin_run`
(profile, chain, artifacts with sizes → a run id, its space and base key
`{space}{profile}/`, refused with the sentence the site's run history
records when the ledger's bytes plus the declared sizes would cross the
allowance, when the tenant is not usable, or when the chain's objects are in
a space the tenant was moved away from); `shelf_sign` (run id, name,
operation — `put`, `multipart_create`, `multipart_parts` in batches of ten
and `multipart_complete` need an open run and a key inside its base key, and
a write for a key a finished run completed answers `exists` with the size and
sha256 recorded for it instead of a link — nothing is written twice;
`get` needs no run: with run id 0 the name is relative to one of the
tenant's spaces, as `shelf_list` answers it; nothing signs a delete);
`shelf_list` (a prefix inside every live space of the tenant; each object
names its `space_id`, its key relative to that space);
`shelf_finish_run` (the objects completed, each with its bytes and sha256;
the ledger marks them with the hash — one named without it is not completed —
and everything else the run signed is cancelled — an open multipart aborted
at the provider with the plane's credential, a row never completed marked
pruned — and the run's ledger file is written to `{space}ledger/{run id}.json`);
`shelf_verified_run` (a finished run whose backup the site opened and read and
found sound: `svr_verified_time`, which retention and the draining release
read);
`shelf_status`
(the C2 fields plus `writable` and `readable`). Writes need a usable tenant;
reads (`shelf_list`, a `get`) are allowed to a suspended or released tenant
until `svt_pruned_time` is set, so the retention promise is a readable one (a
service that comes back clears it, and what it stores from then on is read and,
after a later stop, pruned like any other); a tenant never entitled reads nothing.
The ledger (`svo_shelf_objects`, `ShelfObject`) holds one live row per space and
key — owner's space, run, key, bytes, sha256, chain, signed and completed
times. An object that goes keeps its row, with `svo_pruned_time` and the cause
(`retention`, `lapse`, `abort`, `reconcile`); every count reads live rows only. A
key a finished run completed with its hash is never signed again; one a run
signed and never completed (a failed run's) is taken by the run that signs it
next, so a retry is never refused for its own leftovers, and a row the
reconcile adopted from a listing carries no hash and is taken the same way. A
key signed again while its row holds a multipart upload id has that upload
aborted at the provider first, so a retried `multipart_create` orphans
nothing — so the figure is exact and immediate; runs are `svr_shelf_runs`
(`ShelfRun`), spent once finished or aborted. The reconcile neither counts nor
adopts the run ledger files in a space; they are the plane's own record.

**The reconcile** is the `Services` phase of `ServerManagerAdvanceProvisioning`
(`ServiceTenantWatch`), last, every tick. Per tenant row: the allowance is
re-read and a changed one re-sets the subaccount limit; the date is compared
every pass and the row walked down the ladder — mail goes on sending and backup
storage goes on taking backups for `server_manager_services_grace_days`
(14) after the date passes (`JoineryServices::inGrace()`), then the row is suspended (mail's subaccount closed;
the backup storage broker refusing) and the retention clock starts, and a new date at
any point before the prune reactivates in place; an act the provider refused
(unreachable) is retried next pass. Mail's figure is read from the provider
hourly. The backup storage ledger is reconciled daily, space by space, against
a listing of that space's own target (an object it lacks is marked pruned, a
multipart still open at the provider aborted first; one the ledger lacks is
adopted at its listed size; a space that cannot be listed is reported and left
alone); a run open longer than 36 hours is aborted on the plane's side,
its open multipart cancelled with the plane's credential; every active
tenant's backup storage keeps each backup 28 days after its last file arrived
(`ServiceTenantWatch::KEEP_DAYS`) and the newest `server_manager_services_shelf_keep_chains`
(4) backups per profile, however old, across its spaces, chains and standalone archives alike,
by the ledger's clock (the date in a backup's name is the site's word, and can only make it older),
counting only those whose files are all on the ledger (what an interrupted run
left behind takes no place), and each offloaded file 28 days after it arrived,
named by a kept backup or not; chains whole, each from its own
target, a chain with an open run never touched, and only as `BackupSafety`
allows (the newest verified backup and everything newer stay, the newest and the
newest whole-site one stay, and one goes a day after a pass first found it
surplus — see *What retention will not delete* in `docs/backups.md`); a draining
space is kept whole until the active space holds a run the site reported verified
that could replace everything in it (a database-only run lets go of a space of
database-only backups alone), then retired once empty;
a suspended or released tenant whose prune-after day has come loses
everything in its spaces once, and the row says so.

**Node-linked rows: a site moved off Managed.** A hosted site handed to its
customer's own Linode account ([Hosted tier § Moving a site](hosted_tier.md#moving-a-site-to-its-customers-own-linode-account))
keeps its mail and backups through two rows linked to its node
(`svt_mgn_managed_node_id`) instead of a key — it never ran the Connect flow, so
the site itself cannot call enrol, status or release. Only the reconcile and the
operator reach them. The mail row is the Managed leg's subaccount, SMTP user,
sender domain and records, carried over; from there the meter, suspend and close
work as for any tenant. Backup storage is the node's own fleet backups in its storage spaces, not the
broker: the figure is what they occupy
(`mgn_backup_shelf_bytes`), the allowance pauses them and lifts its own pause,
suspend and release switch them off with a marker and reactivate switches them
back on (`NodeBackupShelf`), and the prune empties what this management node
took in each of the node's spaces (`{space}manager/`), never the site's own
backups beside them; the
ledger, stale-run and chain-retention passes do not apply. With no status poll
on the box, the reconcile composes the site's `services` banner from the node's
rows and pushes it over the agent when it changes, and the customer gets one
email when grace starts and one at suspension (`services_moved_grace`,
`services_moved_suspended`). Connected sites shows such a site as *moved from
Managed* with no Disconnect — one click would close its mail; the customer
leaves our mail through their own wizard's Email step, then the operator
releases the row.

**Mail subaccounts at the provider.** A subaccount cannot be deleted at
SMTP2GO, only closed, so its name is how a leftover is told from a customer's.
Everything a test creates there is named `test_` in front (`test-` as the
provider keeps it): a hosted site bought with a test-mode payment
(`CustomerCloudProvision::external_name_prefix()`), and a connected site's mail
row paid for with a test-mode payment or enrolled while the plane mints sandbox
SMTP users (`JoineryServices::externalNamePrefix()`). The **Mail Subaccounts**
page (`/admin/server_manager/mail_subaccounts`) reads every subaccount of the
account from the provider and sets each beside the record here that owns it
(`MailSubaccountAudit`): one open with no live record is a *leftover*, listed
first. **Close** is offered only for a leftover whose name carries the test
prefix, because one provider account may serve several management nodes and a
subaccount with no record here may be another node's customer; the close
re-reads the provider and checks the rule again before it acts.

**Operator pages.** The **Service Tenants** page
(`/admin/server_manager/service_tenants`) lists every row with state, figure,
date and the ladder's timestamps, and carries the two acts: **Grant** (write
the paid-through date by hand; a stopped row with a date ahead comes back in
place now, an unpaid row waits for the site's next enrol) and **Release**.
Managed sites have no row and never appear; a moved site's node-linked rows
do, naming their node. The account holder's **Connected sites** page
(`/profile/server_manager/services`) lists their linked sites with each
service's state, date and figure, carries **Disconnect**, and is where the
services are bought. Disconnect first cancels the subscription that pays for the
site's services, to the end of its paid period (`SiteRemoval::cancel_bundle()`,
the same cancel *Stop managing and remove* makes): a cancel the payment provider
refuses stops nothing and says so. It then deactivates the site's key and
releases every service it holds (a mail provider's refusal on one release is
surfaced after the rest have run, with the key already off). A subscription that
also pays for something the buyer keeps, such as another site's hosting bought in
the same checkout, is not cancelled: a cancel at the payment provider ends all of
it. The question and the message name what it also pays for
(`SiteRemoval::bundle_words()`).

**Selling the services.** A product grants them by its Purchase grants picker:
`pro_fulfillment_provider` = `joinery_services` and a **plan** number
(`JoineryServicesFulfillment::PLANS`; plan 1 is mail and backup storage
together). The price and the billing period are the product's; the plan says
which services it grants and, for a product bought once, how many days one
purchase buys (31). The allowances are the plane's own settings for every plan.
The line carries one requirement, `JoineryServiceRequirement`: the id of one of
the site's rows, posted by the **Buy** button on Connected sites to the
product's URL, refused unless it is a live row of the signed-in buyer's whose
key is still active. A site appears there to buy for once its Email or Backups
step has asked (which made its row at `unpaid`). Each site shows:

| The site | Connected sites shows |
|---|---|
| never paid, or past its date | each product on sale as **Buy**, with its price |
| paid, the date inside `server_manager_services_notice_days` (21) | the same as **Keep going** |
| paid by a subscription that has not been cancelled | that it renews, and where to cancel it |
| paid and not due, released, or its key inactive | nothing to buy |

Before the charge, `checkAvailability()` refuses a line whose site is no longer
the buyer's or connected, a product naming no plan, and a site already paying
by a renewing subscription. At payment, `fulfill()` writes the date on every
row the plan grants, creating a row the site has not asked for yet (a bundle
bought from the Email step covers backups too), and names the paying line on
the row (`svt_odi_order_item_id`). Bought once: the term from the later of
today and the current date. By subscription: the line's period end (a term
from today while the payment provider has not said it). A purchase never
shortens a date, and the same order item is granted once. Every reconcile pass then
moves a subscription row's date to the line's period end while the line pays
(`JoineryServicesFulfillment::follow_line()`); a cancelled or failing line
stops moving, so the date falls into the past and the ladder's grace and
suspension follow with nothing else to do. A line cancelled with a full refund
of its current period (the store's `subscription.refunded`) paid through the
day of the refund: the date of every row it pays for moves back to that day
(`JoineryServicesFulfillment::refunded()`), and the grace runs from there. A
part refund, or a refund of a line that runs on, moves nothing, and a date
further off than the line's own period was paid for otherwise and stays. A
refund made in the payment provider's own dashboard is not known to be of the
current period, and moves nothing either. A paid order that cannot be granted
is logged and emailed to the alert recipient with its order item id. Managed
sites never buy this: the hosting is the entitlement.

**What the site is told.** The status answer carries `offer` (the cheapest
product on sale: its label, its price, and the Connected sites address),
`notice_days`, and per service `renews` (the date advances on its own). An
unpaid row's notice names the offer and where to buy it, which is what the
site's Email and Backups steps show when they enrol a site not paid for. The
site's hourly status poll writes the paid period onto its banner as a row of
its own from `notice_days` before the date, never for a date that renews:
*paid through* the date, or *ended on* it with the day they stop, urgent
after it, with two doors, the site's own setup steps first and then
*keep going* at the offer's price (`ServicesStatusPoll::periodRow()`,
`HostedPlanNotice` rows with `due`, `urgent` and a second door). A banner
whose every date renews carries no date and says so.

**Reminder emails.** `ServicesNudge`, from the reconcile, emails the account
holder of a self-hosted site (template `services_nudge`, one per event, the
subject and sentences composed per event): at 80% and at 100% of an allowance
(once per service per month, naming the own-account referral link), when the
date comes inside the notice window, when it passes, and when the services
stop; the three date emails never for a date that renews. Each of these names the
two doors and says the site keeps working. Two more are about backups that do not
run, each linking the page of the site where that is put right: 3 and 14 days
after the site first says it has no recovery key (`HostingBuyerNotices::
KEY_REMINDER_DAYS`), while it still says so; and once when backup storage is
paid for and no backup has finished here for three days (nine on a weekly schedule)
(`JoineryServices::paidWithoutBackup()`), never while the missing key is the
reason or the site keeps its backups elsewhere. Each event is recorded on every
row of the site (`svt_nudged`) so it is sent once; one that fails to send is tried
again next pass. A moved site's node-linked rows keep their own two emails, and
its missing key is reminded of by `HostingBuyerNotices`.

**Removing an account waits for its services.** An account is removed for good
only once none of its tenant rows holds anything at a provider
(`ServiceTenant::provider_holding()`): a mail row whose subaccount is still open,
or a backup storage row whose copies are not yet pruned (copies in its storage
spaces, or a moved site's fleet backups while its node is still there),
refuses the removal whole, and the dry run names the site and what it holds.
Release the row first (the account's **Disconnect**, or **Release** on Service
Tenants); a backup storage row then waits out its 90 days, the prune empties its
spaces, and the removal goes through, taking the rows and their spaces with it.
The removal itself calls no provider.

**The webhook** (`ajax/smtp2go_webhook`) maps a delivery to a Managed site by
its SMTP username first; one it cannot map is tried against the tenant rows'
usernames and moves that tenant's figure.

## Backup Targets

Backup targets define where the backups this management node takes, and the backups it keeps for customers, are stored. Nothing is inferred from "the one enabled target".

### Storage spaces

Every stored backup on this management node is in a **storage space** (`sps_storage_spaces`, `StorageSpace`): one owner's folder on one target — a node's (`{target folder}/{node slug}/`) or a backup storage customer's (`{target folder}/t{id}/`). Every reader reaches a backup through its space, never through "the target in use now".

| State | Meaning |
|---|---|
| `active` | takes the owner's new backups; an owner has at most one, on any target: opening one active (`StorageSpace::open()`) drains whatever else of the owner's is active, a folder of the same name on another target included |
| `draining` | the owner was moved elsewhere, removed from the dashboard (a node) or released the service (a customer): read, restored and pruned only, takes no write, kept whole until the owner's active space holds a backup that a verify has passed (a node) or that the site reported verified (a customer) since it became active, and that could replace what this space holds (a database-only one lets go of a space holding nothing but database-only backups; a whole-site one of any), then aged out by the owner's normal retention |
| `retired` | a draining space whose whole folder is empty |

On one target no live space's folder equals or contains another's, so a customer `t5` and a node slugged `t5` can never list, prune or adopt each other's objects. The target's folder is stored in one form (`BackupTarget::normalise_prefix()`), and no two targets share a name: a node's chain follows the name of the target it is sent to (below).

**Where new backups go** (`server_manager_backup_target_id`, chosen on the Targets page among the targets switched on) is where every new node (`ManagedNode::open_default_backup_space()`, called by each path that creates a node, once it is saved) and every new customer of backup storage (at enrol) opens its first space. A node with its Joinery checks off (a relay, a DNS server, a bare machine) is given none, agent or not, since it is never backed up (`FleetBackupPolicy::is_eligible`); switching its checks on from its node page gives it its folder, and a handover carries only the folders of a node watched only from outside that hold backups. A node with no space has no backups taken from here.

**Moving.** *Move* on a node's Backups tab, or on a customer's row of the Service Tenants page, sends the owner's new backups to another switched-on target: that target opens (or gives back) the owner's space there and the old one starts draining (`StorageSpace::move()`). *Move everyone* on a target's page does the same for every owner whose new backups go there (`move_everyone_off()`). Nothing is copied: the next backup starts a full one on the new target — the broker takes the run in the owner's new space, the node starts a new chain when the space changes, and the broker refuses to extend any chain whose objects are in a draining space — and the old backups stay readable and restorable where they are until they age out.

`JobCommandBuilder::node_space()` returns a node's space by id, or its active one; `get_target()` is the active space's target switched on or off; `write_space()` / `write_target()` return it only while its target is switched on, for new backups and uploads. Downloads, Prepare, Verify and Bring them back name the space a backup is in (`space_id`, from the listing), and a chain named without one is found in whichever space holds it.

### Supported Providers

Every provider in `StorageProvider` (Backblaze B2, Amazon S3, Linode, Cloudflare R2, Wasabi, DigitalOcean Spaces, Hetzner, generic S3-compatible). The form is `BackupTargetForm`, the same one the core Backups page draws; each provider shows the region and endpoint fields it asks for, and Backblaze's are read from the key at save time. A target's location, how it is switched off and when it may be deleted follow [Backups § Saving a target](../../../docs/backups.md#saving-a-target).

All providers authenticate against their S3-compatible endpoint via AWS SigV4 signing performed by `S3Signer.php`. There is **no per-provider CLI dependency** — uploads, downloads, deletes, and listings all run as direct HTTPS calls, from the management node (web tier) or from the node's own agent.

### Configuration

1. Go to `/admin/server_manager/targets` and click **Add Target**
2. Select a provider, enter bucket name, path prefix, and credentials
3. Choose it under **Where new backups go**, so new nodes are given it
4. For a node that already exists, choose the target under **Move new backups to** on its Backups tab

### Upload Path Structure

All providers use: `{space}{profile}/…` — `{target folder}/{node slug}/{profile}/…` — where the profile is `manager` for the backups this management node schedules and `site` for the site's own. Chains sit in `chain-*/` folders, offloaded files in `objects/`, and a standalone archive (a single run, or one re-uploaded from a node's Backups tab) directly in the profile folder beside its `.keys.json`.

Example: `joinery-backups/empoweredhealthtn/manager/empoweredhealthtn-04_11_2026.sql.gz.enc`

### Credential Storage

Credentials are stored on the `bkt_backup_targets` table using a unified shape for every provider:

```json
{"access_key": "...", "secret_key": "...", "region": "...", "endpoint": "..."}
```

`bkt_credentials` holds a target's one key, SecretBox-sealed at rest, and it never leaves this management node. Nodes and customers reach backup storage through links it signs with that key (see [The backup broker](#the-backup-broker)).

A persisted job never contains a credential. A node's **backup run** and **re-upload** (`backup_run`, `upload_backup`) carry a placeholder, `__SM_BROKER_<space id>_<backup|upload>__`, that the agent channel turns into a broker run when the job is handed out; a job naming a key slot is refused at hand-out. A node-side **download**, **Prepare**, **Verify** or **Bring them back** carries presigned GETs for the objects it names, signed here; a **cloud delete** runs on this management node, in-process.

### Transient Failures

A storage provider that answers a request with a 5xx does not fail the job. `S3Signer::request()` retries, with jitter, for the failures that are worth another go. A request that carries bytes (an upload, a multipart part, a download to a file) is tried `TRANSFER_MAX_ATTEMPTS` (4) times, pausing 5 s, 20 s and 80 s, because a provider's "Service unavailable, please try again later" (Backblaze's busy answer) can outlast a few seconds. A small control call (a list, a head, a delete) is tried `MAX_ATTEMPTS` (3) times, pausing 2 s and 4 s, since a page may be waiting on it. Both retry the same failures: 5xx, 429, 408, and the transport errors that mean the connection died rather than the request being wrong. A deterministic error (403 signature, 404, 400) is returned immediately; retrying it would only burn the budget and bury the message. `S3Signer::is_retryable()` is the whole policy and is pure, so the classification is testable without a network.

Retrying is safe because every request the class makes is idempotent: a PUT overwrites its key (a single PUT, never multipart, so no orphaned parts survive a failure), and GET/DELETE/list have no cumulative effect.

Two bounds keep a retry from doing harm:

- **Wall clock.** Total time is capped at one attempt's timeout plus `RETRY_WINDOW_SECONDS`. An attempt that burns the entire transfer timeout leaves no room for another — the right answer, since a transfer that cannot finish in an hour will not finish on the second try. Job steps that shell out to the uploader take their own `timeout` from `S3Signer::transfer_budget_seconds()`, so the agent can never kill a transfer part-way through a retry.
- **Replay.** A retried upload rewinds the body stream before resending. curl consumes the stream on the first attempt while `CURLOPT_INFILESIZE` still claims the full length, so a retry without the rewind sends nothing and then blocks until the timeout — a hang rather than an error. A stream that cannot seek is not retried at all, rather than being sent truncated.

Each retry is named in the job output (`RETRY: attempt 1 failed (HTTP 500 internal incident); retrying in 5s`), a transfer that only succeeded on a later attempt says so, and a failure that outlasted every try says how many it took (`S3Signer::failure_text()`: `Upload of code-0002.tar.gz.enc failed: Service unavailable, please try again later (after 4 attempts)`). A provider that is degrading looks exactly like a healthy one unless the attempts are visible.

### Backup Browser

The **Backups** tab on each node includes a file browser that lists backup files from both local storage and the cloud target. Features:

- **Scan for Backups** — creates a `list_backups` job to scan local `/backups/` on the node
- **Other backup files** — every file that is not part of a backup in the Backups box: filename, size, date, and location (Local / Cloud / Both). A backup that is only on the node is here, and so are an archive whose key file is missing and what a delete that failed half way left. A name found in two folders or two storage spaces is listed once for each
- **Upload to cloud** — offered on rows that exist only on the node, when the node has an enabled cloud target. Creates an `upload_backup` job that pushes that one file from the node to the target. The transfer runs on the node, where the file already is; routing it through the management node would drag the archive down and push it straight back up. The local copy is kept regardless of the node's delete-after-upload setting — an operator asking for an offsite copy of a file they are looking at did not ask for that file to disappear, and deleting stays an explicit action. The button waits for the job's real verdict, so a failed transfer reports as failed with a link to the job output rather than reading as done
- **Delete** — single Delete button per row that removes the file from every location it exists in (local, cloud, or both); the confirmation dialog names the file and locations explicitly. A standalone archive in backup storage goes with its key file and its offloaded-files index (`NodeBackupShelf::delete_file()`), matched by whole name, so a backup whose name begins the same is not touched. A lock on any of the three refuses the delete before the first one goes. The archive goes first; if a later one cannot be deleted, the message names what is still there and those files stay listed under Other backup files
- **Restore Full Project** — for `.tar.gz` archives, see the `restore_project` row in the Job Types table
- **Backups** — one row per backup in the node's backup storage, newest first (when, full or incremental, who took it, size), whichever kind it is: every run of a chain, and every standalone backup, a full in one file, with the archive's name and *database only* where it is a dump. The last backup, the last full backup and the oldest backup held are stated above the list. `BackupChainListHelper` reads the runs from each chain's manifest and the standalone backups from the listing itself (`archives`, all of them; `chains` holds the newest 20), and `BackupListHelper::backup_rows()` puts them in one order. An archive without its key file is no backup and is under Other backup files. The helper lists the node's own folder in every live storage space, every page of it (a run kept on a target the node was moved away from says so), so ten thousand offloaded-file objects under one node never push a manifest off the end of the list. Restoring a run replays the last full before it and every incremental up to it, in order. Chain artifacts are deliberately absent from Other backup files — listed there, `files-0003.tar.gz.enc` invites a restore of one incremental with no full under it, which restores nothing at all. **Last verified restorable** is stated with the three facts (level name, date, the node's own counts, or the reason it failed), and each backup's **Verify** button opens a dialog with two choices, *Open and read* and *Rehearse a restore (needs about N free on the node)*, the room worked out from the backup's sizes the way the node works it out before downloading. Either creates a `verify_backup` job; the poller reports what the node said, and a reload shows it above and on the node's card. An **Offloaded files in backup storage** row totals the object store from the same listing — "N objects, X GB by this management node; last indexed at the run of …" — and, when a run in backup storage carries an offloaded-files index, offers **Bring them back**: the `restore_objects` survey job in `missing` mode, whose pages follow as their own jobs; the node's own Backups page says what its file store is missing, the plane only asks

### What a restore asks, and what it decides

Every restore form asks one thing and decides the rest.

**It asks for the domain**, pre-filled from the node's recorded URL. This is the one value a restore cannot work out for itself: a rebuild keeps the site's own domain and cuts DNS afterwards, while a rehearsal must not claim it, and the same backup on the same node wants opposite answers. A node provisioned during an incident carries whatever hostname somebody typed in a hurry, so adopting it silently is a mistake that surfaces only after DNS moves.

**It decides the serving config.** There is no Apache choice on the form. The restore regenerates the virtualhost for this machine from the platform's own templates and never installs the one the backup carries; a differing capture is preserved as `{site}.conf.from-backup` and named in the job output. On a container node the public name is the **host's** proxy virtualhost, which is outside the container and therefore in no backup; the restore keeps the node's own domain, so the host's proxy stays as it is. A different domain is set on the host with `manage_domain.sh`.

Every restore job ends with two gates: the site's identity must match the machine (domain, deployment shape, and a database that opens with this machine's credentials) and the site must actually be served — over **HTTPS** when the domain already resolves here, or reported as certificate-deferred when it does not. The HTTPS gate is explicit because an HTTP-only check passes comfortably while a site serves under a container's internal virtualhost with a valid certificate sitting unused on disk.

What gets reconciled, and why each item is on the list, is in [Backups](../../../docs/backups.md#what-a-restore-reconciles).

Cloud listings are fetched live via `S3Signer::list()` (capped at 500 objects per storage space, under the node's own folder in each) on every page render (one SigV4 HTTP GET per space, ~200–500ms each). The local listing comes from the most recent completed `list_backups` job; both the Backups and Database tabs auto-trigger a refresh on page load when that scan is more than 60 seconds stale, so the listing is effectively always current. Both the merge logic and the staleness window are owned by `BackupListHelper::get_for_node()`.

### Stored Backups (target-side)

The **Backup Targets** edit page shows **Who backs up here** — every live storage space on the target, its owner and folder, new backups or older backups aging out — with **Move everyone** to another switched-on target.

Below it, a **Stored Backups** panel lists the target's objects directly from the bucket and groups them by folder. It runs entirely on the management node via `TargetBackups` (which lists through `S3Signer::list`, a continuation-token-paged ListObjectsV2), so it needs no live node — the authoritative view of what is actually stored offsite. Each folder is tagged by the target's spaces (`FleetBackups::folder_map()`):

- **new backups go here** — an active space owns the folder; a node's links to its Backups tab
- **older backups, aging out** — a draining space owns it
- **unclaimed** — no space claims it (left by an earlier switch, or a deleted node, which is named). **Adopt as older backups of** gives it to a node or a customer as a draining space, so its backups are listable, restorable and pruned again

Delete acts through `S3Signer` from the management node: a single object (guarded so the key must sit under the target's own prefix), or a whole folder (type-to-confirm the slug; not offered, and refused, for the folder an owner's new backups go to — move the owner first). This is the deliberate path for erasing a retired site's offsite backups — deleting a node never touches them.

## Retiring a node

A node's Actions menu on the Overview tab has three retiring actions, all permission-10 and CSRF-guarded:

| Node state | Items |
|---|---|
| Live | Hide from Dashboard · Remove Permanently… · Permanently Delete Site… (container sites) |
| Hidden | Restore to Dashboard · Remove Permanently… · Permanently Delete Site… (when a site was ever confirmed) |

### Where a node is hosted

Every node records where its machine runs (`mgn_cloud_account`, shown and edited as **Hosted at** in Connection Settings and on Add Node; `CloudAccounts::HOSTED_AT`):

| Value | Meaning | Hosted by us |
|---|---|---|
| `main` | One of our cloud accounts (main) | yes |
| `test` | Our test cloud account | yes |
| `customer` | the customer's connected cloud account | no |
| `external` | anywhere else | no |

**Hosted at reads "Not recorded" until something places the machine.** A hand-added or joined node is filed under the default account so it has a tab, which says nothing about whose machine it is. `CloudAccounts::hosted_at_known()` is true when a person chose the value on a node form (`mgn_hosted_at_stated_time`), a provision record names the machine's account, the daily transfer read found the machine in an account this management node reads, or the value is `customer` or `external`; a site on a server is known when its server is. Where it is false the node page, the machine inventory and the removal form read "Not recorded" (`hosted_at_text()`), and the node forms offer that as the first choice and save nothing for it. Filing, the tabs and the removal guard read the stored value as before.

A site placed on a server is hosted where its server is (`CloudAccounts::hosted_at()`): the server's own node's value, else the host's account. A provisioned machine takes the flag of the account of ours it is in, and `customer` when bought on, or transferred to, the customer's account (`CloudAccounts::for_provision()`); an adopted server takes the account it was found on. A hand-added or joined node, or a host, defaults to the default account's flag, and to `external` on a management node that holds no cloud account at all (`CloudAccounts::new_node_hosted_at()`, `holds_no_account()`): there is no account of ours for its machine to be in, so removing its node stops managing it. Such a management node is one owner's, for the servers they run themselves, so each machine's break-glass copy of its data root key is still sealed to this management node's recovery key (`DataRootEscrowSync::sealed_to_operator()`). `main` and `test` are also the dashboard's tabs; `customer` and `external` nodes are listed on the Main tab. A node hosted in the test account sends no alerts unless its Alerts setting says On (see *Incidents*, A node's alerts).

### Hide from Dashboard

Soft-deletes the node record (`delete_node` → `ManagedNode::hide()`), all in one transaction: a step that fails leaves the node shown and every record as it was. The site keeps running on its host and every record is kept. Hiding ends the work on the site:

- Its unfinished jobs are cancelled: its agent is refused from then on, so nothing else would end them.
- Its active backup storage space drains: it takes no new backups and keeps what it holds.
- The hosting order's provisioning record and its hosted trial are removed, so nothing seeds, retires a password on, sends mail setup to, or powers off a site nobody tracks.
- The server stays recorded, since the site goes on running there: an adopted record of it (no order, never billed, no trial; owned by whoever hid the node) takes the order record's place, and a record that was adopted already is kept. The escrow holder's Tier 2 check, reverse DNS and an address swap find the server through it while the node is hidden and after Restore. A site in a container runs on its Docker host's server, so that record goes on the host's node (an adopted record is a whole machine), none goes on the site's, and a host already on record keeps its one record; a host with no node here keeps none, and the page says so. The other ways a node leaves the dashboard let its machine go (a discarded copy, the old server of a kept switch-over, a container its host removed) and keep no record of it.
- A domain bought for the site is kept: the buyer is its registrant, and its record carries the renewals and the hand-over. One still being bought or wired up is parked on the Domains page with the reason (Retry parks it again while its site is still hidden). An active domain needs no server and is left as it is; the domain watch sends a hidden node no notice.
- Billing is never touched. A subscription still charging for the hosting is named in the page's message, so whoever hid the site can cancel it from the buyer's user page (its Subscriptions panel).

Hidden sites, and their jobs, are left out of the dashboard (Hosts & Sites and Recent Jobs) and the Jobs page. **Show disabled and hidden sites** at the bottom of Hosts & Sites (`?show_all=1`), and **Include hidden sites** on the Jobs page, bring them back, each node with a **Hidden** badge and a link into its still-reachable detail page.

**A disabled node** (Enabled unticked under Management in its Connection Settings, `mgn_enabled` false) is left out of the dashboard with the hidden sites, and the same link lists it, with a **Disabled** badge and a grey dot, not polled: this management node leaves it out of release rollouts, does not watch its incidents or uptime, and runs none of its scheduled backups, security checks or reboots, until the box is ticked again.

### Restore to Dashboard

`restore_node` → `ManagedNode::undelete()`: the node is listed again, its agent is accepted with no re-pairing, monitoring resumes, and the backup space its hiding drained takes its backups again when nothing else is active for it. Nothing else is reversed: cancelled jobs stay cancelled, a removed provisioning record stays removed (its server's adopted record is what the node has), a parked domain stays parked. Refused when another live site has taken the slug.

### Remove Permanently

`purge_node`, on a live or a hidden node: type the slug, then `NodeRemoval`'s guards, in order:

1. **A copy under way.** Refused while the site has a copy that is not discarded or kept (being made, dormant, or in its switch-over), and on the copy's own row while that copy is (`NodeRemoval::copy_refusal()`): removing either side would leave the other running alone, its server's provision still advancing. Discard the copy, or keep its switch-over, on the site's Copy tab first.
2. **Backups.** Refused while the node's storage spaces still hold backups, or while one cannot be listed to confirm; clear them from the target's Stored Backups panel first.
3. **A container site hosted by us.** Refused until its host verified the container gone: Permanently Delete Site stamps `mgn_site_removed_time` on the site when its teardown is verified. A node where no live site was ever seen (no status check, Joinery version or uptime result) has nothing to tear down and passes. When its host has no node on this management node (never paired, or removed for good), nothing here can remove the container, so the person types the host machine's IP address to say they deleted it (`NodeRemoval::host_attest_text()`: the host record's address, else the site's own); that is logged as `[NODE_REMOVE_ATTEST]` before the delete. While the host has a node, typing its address does not stand in: the host removes the container, or, if the host machine is gone, the host's own node is removed first.
4. **A machine hosted by us.** Refused until the provider says the instance is gone: by the instance ID on its provisioning record (removed ones included), else by the node's IPv4 and IPv6 addresses in the account's server listing. Only "not found" passes; a provider error refuses. Removal never deletes the instance itself; on the test account, *Discard test site* does both. The provider is asked with the credential of the account the machine's provision record names (`NodeRemoval::account_token()`). Where no record names an account of ours, or that account is no longer held (removed, refused, a sign-in that expired), the person confirms instead by typing the instance ID, or the machine's IP address when no instance is recorded. The confirmation is written to the error log as `[NODE_REMOVE_ATTEST]` (user, node name and slug, account, what was typed) before the delete, since the node's own record goes with it.
5. **Not hosted by us, or a machine of ours whose agent moved away.** No machine guard: the site keeps running where it is and is no longer managed from here. A machine of ours whose agent said goodbye (`ManagedNode::agent_moved_away()`) is running, managed from the management node it named or from none on record here, so nobody is asked to say they deleted it; the removal says its machine keeps running, and is written to the error log as `[NODE_REMOVE_LEFT_RUNNING]` (user, node name and slug, account, instance ID or address, where its agent went) before the delete. Where this management node does not hold the machine's account, that line is the last record here of a machine still billed, and the removal says so. A container site that left is still guard 3's, its host being ours.

What can be known without a provider is shown up front in the menu (a refusal opens instead of the confirmation); the provider is asked only on submit.

The removal itself is `ManagedNode::remove_permanently()`, one transaction: a live node's site records are released first, as hiding would; then `permanent_delete()` removes every record the node owns by the deletion rules: its jobs, its incidents and their events, its provisioning record with its trial and transfers, and its storage spaces with their runs and ledger rows. A copy of the node that has ended (discarded, or its switch-over kept), and its provisioning record, stay, and stop naming it. Join requests, relays, mail fleet shards, hosts, machine and instance transfers, site copies, service tenants and registered domains stop naming it too.

### Permanently Delete Site

Creates a `decommission_node` job addressed to the **host's own agent** as the `decommission_site` primitive (see [Removing a container site](#removing-a-container-site-decommission)). The site approves its own removal on its own Backups page with its own recovery key (the old container of a switch-over approves nothing: its host removes it once it has held it stopped for 14 days); the host then runs the bundled self-verifying `remove_account.sh`. Only on `DECOMMISSION_VERIFIED` in the result does the result processor stamp `mgn_site_removed_time` on the **victim's** node record and hide it (the job's subject is the host; the victim travels in the job params); the job result lists what hiding did. A failed, declined or unverified teardown leaves the node intact and enabled to retry. Type-to-confirm the site name; the name is derived from the node's own fields, never operator input. Relays and bare-metal machines are refused: a whole machine is deleted at its provider, then its record is removed with Remove Permanently.

On a hidden node it is offered only when this management node once saw a live site there. With no such evidence (for example an install that failed and never stood a site up) the action is replaced by a short note, since there is nothing on the host to tear down. The page never probes the host directly. A `decommission_site` that reaches a host with no vhost for the named site is refused by the host, naming the site and the path it looked for, and the job fails: a request naming a site the host does not know is never reported as a verified removal, so a stale entry or a mistyped name cannot be "verified" away. The consent rule holds here too: the site must still approve on its own admin, so a container too broken to render its own approval is not removable this way; it is recovered by rebuild-and-restore instead.

A hidden or decommissioned site's offsite backups stay readable regardless (each carries its own key sealed to the recovery key) and are never deleted by these actions; delete them deliberately from the Stored Backups panel above.

## Backup Encryption and Key Custody

### Default Behavior

Encryption is **enabled by default** on both Database Backup and Full Project Backup forms. `backup_database.sh` / `backup_project.sh` encrypt with AES-256-CBC (PBKDF2, random salt) using the key minted for that run and passed as `--key-file`. The project archive is encrypted as tar streams into openssl, so the plaintext archive never lands on disk; the artifact is `.tar.gz.enc`. When a node's backup target is Backblaze B2 encryption is **mandatory**: the UI replaces the checkbox with a message and the server enforces it regardless of form input.

### Key model: one envelope per backup

Every backup run mints its own random encryption key. The archive is encrypted
with it, and the key itself is sealed to two recipients and written beside the
archive as a JSON envelope (`{archive}.keys.json`), which is uploaded with it:

- **recovery** — the recovery public key **the node itself holds and has
  verified**, read on the node. The private half lives in a password manager,
  held by whoever administers that node, and never touches a server. An operator
  who administers several sites may configure the same public key on all of them,
  and then one private key opens all of theirs; that is their arrangement to
  make, on each site, and not something this management node can impose from here.
- **site** — a key the node itself holds at `config/backup_site_key` (a 32-byte
  X-Wing seed, base64). This is what lets a site restore itself with nobody
  present: pre-restore rollback snapshots and routine restores need no operator.
  It is disposable — lose it and the recovery key still opens everything, and
  the host converger mints a new one.

Each recipient is an X-Wing seal (ML-KEM-768 + X25519, then AES-256-GCM),
marked `"alg": "xwing"` in a version-2 envelope. See
[Backups](../../../docs/backups.md#key-model-one-envelope-per-backup).

Nothing on a node is precious as a result. Losing a node, or its whole disk, costs
no ability to read any backup it ever made, so there is no per-node key to track,
seal, or reconcile.

**No key is ever sent to a node.** Sealing to a public key always appears to
succeed, so a key supplied over the wire would let whoever supplied it decide who
can open a node's database and mail, with nothing on any machine looking wrong
until a restore was attempted. Every backup job therefore carries no key
material, and `backup_envelope.php mint` refuses one if a job passes it anyway.
A node with no verified recovery key of its own is refused a backup, loudly, at
build time and again on the node — never quietly downgraded to an unencrypted
archive in somebody else's backup storage.

- The recovery keypair (a 32-byte X-Wing seed and its 1216-byte public key) is
  generated in the browser from the setup panel, or with
  `maintenance_scripts/sysadmin_tools/escrow_keypair.php` (no platform bootstrap,
  so it runs during disaster recovery when the platform is gone; it needs PHP's
  sodium and FFI extensions, OpenSSL 3.5 or later, and a copy of the Joinery
  tree).
- The **public** key is stored in the core `backup_recovery_public_key` setting.
- Minting and sealing happen **on the node**, in
  `maintenance_scripts/sysadmin_tools/backup_envelope.php`, which reads the
  node's own recovery public key. No key travels in the job step, so a
  `ManagementJob` row — which persists forever — carries nothing that can open
  anything.
- The plaintext key exists only as a 0600 file for the length of the run and is
  shredded by the step that seals the envelope to the finished archive.

`config/backup_site_key` is pinned to `640 www-data:www-data` by
`fix_permissions.sh`. A key that exists but cannot be read is an error, never
treated as absent — minting over a live key would orphan the site recipient for
every backup already sealed to the first one.

### Possession check

Sealing to a public key always appears to succeed, including when the pasted key
is wrong — every backup would then be permanently unopenable, discovered only
during a real recovery. So the key is honored only after the operator unseals a
challenge with the private key. Until that proof is recorded
(`backup_recovery_public_key_proven_fpr`), `BackupRecoveryKey::public_key()`
throws and encrypted backups refuse to run.

The check runs against the copy of the key the operator is actually keeping,
which is the copy that has to work in a disaster. Two ways to do it, both proving
possession of the same X-Wing seed. Each challenge is a v2 seal of the proof
string (`ct[1120] || iv[12] || ciphertext || tag[16]`, AES key HKDF-SHA256 of
the X-Wing shared secret with info `joinery-seal:v2:` + scope) under a scope of
its own, so neither opens as the other, and neither as a backup's data key
(scope `dek`):

- **In the page** — paste the key (from a password manager, typically) into the
  setup panel. `BackupRecoveryKey::browser_challenge()` seals under
  `BackupRecoveryKey::BROWSER_INFO`, and `assets/js/recovery-readiness.js` opens
  it through `VaultCrypto.openChallenge()` (WebCrypto plus the vendored X-Wing in
  `assets/vendor/noble/`), which opens only the challenge scopes, never `dek`.
  The key is read from an input outside the form, used in memory, and cleared;
  it is never submitted, stored, or sent anywhere. Only the recovered proof
  string is posted, and the server re-checks it.
- **At the command line** — `BackupRecoveryKey::possession_challenge()` seals
  under `BackupRecoveryKey::CLI_INFO`, and the panel prints the command that
  pipes it into `escrow_keypair.php unseal --scope
  joinery-backup-recovery-possession-cli: --private ~/recovery.key`.

What the challenge contains is a plain sentence ending in the key's full sha256
fingerprint — readable, so recovering it is self-evidently a success, and bound,
so a proof earned for one key can never satisfy another. It is ASCII with no
timestamp or randomness, because it is compared byte for byte after a copy-paste
through a terminal.

Replacing a proven key is a rotation, not an edit: backups already made carry
keys sealed to the old public key. Pasting over a proven value is refused.

### Guided setup

Recovery key setup is core, not fleet — a standalone site needs it just as much —
so it lives on the Backups page and is rendered by
`includes/RecoveryKeySetupPanel.php` (see
[Backups](../../../docs/backups.md#recovery-key-setup)). The Backup Targets page
shows the current state and links there rather than carrying a second copy of
the panel. `BackupRecoveryKey::setup_state()` is the single source of truth for
that state, so the panel, the node Backups tab, and the dashboard cannot
disagree.

That panel covers this management node's own site. Whether a **node** can be backed
up is a question about the node's key, answered by `RecoveryKeyFleet::node_state()`
from the last status check: a node whose key is missing, unverified or not yet
checked shows the explanation in place of the Run Backup forms, and the job
builder refuses to build a run for it, so an operator is told while looking at
the button rather than part-way through a backup. `NodeMonitorHealth::fleet_backup_health()`
leads with the same state, without a grace period — a node that cannot encrypt is
not a node whose backups are late.

### Backups across the fleet

This management node takes its own backups of the nodes it manages. They are a
separate party's copies of each site, in this node's backup storage — the
`manager` profile described in
[Backups](../../../docs/backups.md#two-parties-two-profiles). A site's own
backups are the `site` profile: its own schedule, its own business.

Neither owns the other. A site that takes no copies of its own is still backed up
from here; a site that takes plenty is still backed up from here. Nothing on
either side needs the other to be absent.

**Both open with the node's key.** The two profiles differ in who schedules them,
where the archive lands and who prunes it — not in who can read it. That belongs
to the node's administrator in both cases, which is what makes a compromise of
this management node a metadata problem rather than a fleet-wide disclosure.

**The node does the work.** `backup_run` hands it the bucket and a credential on
stdin, and its own `BackupRunner` builds the archive, extends the chain, seals the
envelope to the node's own verified recovery key, uploads and sweeps its local
copies. Routing archives through the management node would drag every byte down and
push it back up, and would put this machine in the path of every restore.

**Nothing is left on the node, and nothing is given to it.** The credential is
substituted into the step by the agent at run time and never written to a job row
or a node's database, and it leaves with the run. No encryption key goes the other
way: a run that arrives carrying key material is refused rather than obeyed, so a
management node that had been tampered with cannot re-seal the fleet's next backups
to a key of its choosing. A node holds no key to anyone's backups but its own, and
a node that leaves this fleet takes nothing with it.

#### The backup broker

A node holds no key to backup storage; it writes through this management
node's broker (`NodeBroker`, `BrokerEndpoint`, the shared signing and finishing
code in `ShelfBroker`). When a node's agent claims a `backup_run` or
`upload_backup` job, the agent channel opens a broker run (`svr_shelf_runs` with
`svr_mgn_managed_node_id`, `svr_kind` `backup` or `upload`) in the space the job
names, mints a token, keeps its hash and expiry on the run (the job's claim
budget plus an hour, `svr_token_hash`, `svr_token_expires_time`), records the
run on the job (`mjb_svr_shelf_run_id`) and puts the broker's address, the run
and the token in the job's credential slot. The job row at rest carries only
the placeholder.

The node's backup engine (`BackupBroker` in core) then calls
`/api/v1/broker/{begin,sign,finish,abort}` with the token in the
`X-Joinery-Broker-Token` header — a route dispatched before key
authentication, metered in its own bucket — and makes every upload request on
the link it is given:

- **begin**: the run's space, base key (`{space}manager/`), bucket and target name;
- **sign**: one write inside the base key, refused when the space is draining
  (the node was moved while the run was open), when the chain's objects are in
  another of the node's spaces, or for any read or delete; a key a finished run
  completed answers `exists` with its recorded size and sha256 — nothing is
  written twice, so a node can replace nothing it wrote. A chain manifest or an
  epoch envelope is never signed over one already in the bucket, even one
  written before runs went through the broker (it is looked for first). On a
  target that locks (`bkt_lock_days`), a put's or multipart create's link signs
  the COMPLIANCE lock headers (`ShelfBroker::lockHeaders()`) and the answer
  names them, so a node cannot write unlocked; a node older than
  `JobCommandBuilder::LOCK_MIN_CORE_VERSION` is refused such a job, naming the
  release (core `docs/backups.md` § Object lock);
- **finish**: every object written, with bytes and sha256; the ledger records
  them, cancels the rest, and writes the run's ledger file
  (`{space}ledger/{run id}.json`, outside every run's base key; locked with the
  run's objects on a target that locks). Asked again
  for a finished run — a lost reply — it answers what was recorded;
- **abort**: the run failed; what it signed is cancelled.

`FleetBackupRun` aborts every open node run whose token expired, and writes any
finished run's ledger file that did not reach backup storage
(`ShelfBroker::writeMissingLedgerFiles()`); one that cannot be written records
why (`svr_ledger_problem`), is tried again a day later, and is counted in the
pass's problems. A job handed out again replaces the broker run it opened.
Ledger files do not count when a draining space is checked for empty. Readers
of a chain take its newest manifest the broker recorded, before a newer one a
failed run left. A node whose core predates the
broker (`JobCommandBuilder::BROKER_MIN_CORE_VERSION`) is refused a backup or a
re-upload at build, naming the release it needs. The node's Backups tab shows
each run's manifest with the sha256 recorded when it was written — what a shell
restore checks the manifest against — and says when a set's newest manifest in
backup storage is not the one its run wrote; a site copy refuses such a
manifest outright.

`FleetBackupRetention` prunes from here, with the target's key, which never
leaves this machine; a deleted object's ledger row is kept, marked pruned by
retention. A credential that can delete is a
credential that can erase the fleet's backups, which is the first move of any
ransomware worth the name and the exact thing these copies exist to survive.

Pruning is driven by a bucket **listing**, which is the opposite of what a site
does for its own backups, and correct only here: this management node defined the
whole `{prefix}/{slug}/manager/` path, knows every slug under it, and is the only
party that can delete from it. It is also stricter — it keeps only sets of
objects that actually exist, so a run that failed part-way can never be counted
as a restore point. Chains are grouped by their directory, so they are kept or
deleted whole by construction. How long is the **site's** choice: each backup
run reports the site's `backup_retention_days` as `BACKUP_KEEP_DAYS`, the result
processor stores it in `mgn_backup_keep_days`, and the pass keeps that many days
— never fewer than the policy's `keep_days` (`server_manager_fleet_backup_keep_days`,
7 by default), the floor that stops an intruder on a site from shortening its
window to erase its history. A node that has not reported a window is read at the
site default of 28 days (`FleetBackupPolicy::retention_days()`). Within the window
the rule is the one a site's own retention uses (`BackupRunner::surplus()`): every
group started inside it, dated by the stamp in its name, and the newest one started
before it. What that finds surplus goes only as `BackupSafety` allows: the
newest backup a `verify_backup` job passed and everything newer stay, the newest
and the newest whole-site one stay, and a point goes a day after a pass
first found it surplus, recorded on its storage space (`sps_surplus`; see *What
retention will not delete* in `docs/backups.md`). `verified_chains()` reads every
verify job of the node on this management node's own copies, failed ones too,
and says for each backup whether its last pass or fail was a pass; a failed job
whose stored result has no verdict (`verdict`, `parse_verify_backup_result()`)
says nothing. A job names what it opened by `chain_id` or `filename`, with the
`space_id` it was read from and the `profile`, so a pass of a standalone backup
protects that backup as a chain's protects the chain. A group counts as a backup
only when `is_complete()` finds its key file or its manifest beside it. The site removes its own records
of manager runs outside its window by the window alone, so its Backups page lists
what is kept.

Every run of a chain writes its own manifest (`manifest-{seq}.json`), so no
key in backup storage is written twice and a versioned bucket keeps no
superseded versions of one.

#### Scheduling

The **Fleet Backups** task (`plugins/server_manager/tasks/FleetBackupRun.php`)
runs every cron tick, finds due nodes, prunes each one's backup storage across its
storage spaces (`FleetBackupRetention::prune()`, each point deleted from its own
space's target; a draining space kept whole until a verify has passed in the
active space on a backup that could replace what the old one holds), and dispatches one `backup_run` per node.

`FleetBackupPolicy` resolves each node's schedule: the declared fleet settings,
then that node's own `mgn_backup_policy` overrides. A number of days or minutes
in either that is blank or not a whole number is the shipped default
(`FleetBackupPolicy::DEFAULTS`), never 0; a 0 is a choice someone typed. **The fleet default is
enabled.** That default is what stops a newly managed node being forgotten —
there is deliberately no detector for "nobody has decided about this node",
because a node nobody decided about is backed up anyway.

The node detail Backups tab edits the policy, as one of three positions:

- **Fleet default** stores nothing, so the node follows the fleet settings —
  including future changes to them.
- **A schedule of its own** stores the full field set (frequency, window, mode,
  retention, full interval, days between verifications), frozen against the
  fleet default: a value the operator saw and saved is a value they chose.
- **Off** stores exactly that decision, which is what lets the dashboard treat
  a node without fleet backups as somebody's choice rather than a gap.

The tab's **Run backup now** dispatches the same `backup_run` the schedule
dispatches, with mode and full-interval taken from the node's policy, so a
manual run extends the same family of restore points the schedule builds.

Three rules keep a fleet from behaving like a thundering herd:

- each node's minute is derived from its slug and spread across a window
  (default 03:00 UTC, 120 minutes wide), so forty nodes do not all begin a
  multi-hundred-megabyte upload at once;
- a node whose previous run is still pending or running is skipped, so a slow
  node gets fewer backups rather than a queue;
- one machine takes one backup at a time (`FleetBackupPolicy::machine_key`).
  A backup's cost lands on the machine that takes it — the database dump, the
  file read, the upload — so container sites on one host (siblings share
  `mgn_mgh_managed_host_id`) take turns, and a node on a machine of its own
  waits for nobody. Only claimed work occupies a machine: an agent claims
  within seconds of polling, so a job still pending is one no agent is
  running, and it holds nobody back. A lost claim is failed as lost when its
  agent checks in idle or its budget runs out (`ManagementJob::markLost`,
  `failStaleClaims`), which frees its machine.

A node whose agent has never checked in, or not within the two hours after
which **The agent stopped checking in** opens (`IncidentSourceAgentSilent`),
is skipped and named in the pass message (`FleetBackupPolicy::agent_unheard`):
a job sent to it would wait unclaimed and run whenever the agent came back,
not in its slot. Removing a node cancels its unfinished jobs
(`ManagedNode::withdraw_open_jobs`), since its agent is refused from then on
and nothing else would ever end them.

A node is due when no run has started since its newest slot, on whatever day
that slot was (`FleetBackupPolicy::newest_slot()`): one just before midnight is
filled by the first pass after it, and a node never backed up from here is due
at once.

Due is keyed on when the last run was *started*, not on whether it succeeded.
Retrying a failing node every fifteen minutes until its next slot would hammer a
machine that is already unwell. One retry is allowed: the first run after the
slot that failed is tried once more an hour after it finished
(`FleetBackupPolicy::RETRY_AFTER_SECONDS`), so one provider blip does not cost
the node a day of backups. A failed retry is the last attempt until the next slot.

A run that never started, because the site's own backup, a verification or a
download being built held its machine, is no attempt. It is sent again every half
hour (`BUSY_RETRY_SECONDS`) for half a day after the slot
(`BUSY_RETRY_FOR_SECONDS`), and after that at the next slot. The pass message,
the node's Backups tab and its Status box say that it waits and when it is tried
again (`FleetBackupPolicy::busy_text()`).

#### Verifying what was backed up

The same pass proves the backups it takes, at two of the three levels described
in [Verifying backups](../../../docs/backups.md#verifying-backups):

- **The backup storage check** runs on every retention listing, free: for each backup on
  the node's manager-profile backup storage the pass reads the manifest (one small GET) and
  checks every artifact it names is in the listing at the recorded size, and
  that the manifest carries its envelope (`FleetBackupRetention::check_shelf`;
  `compare_manifest` is the pure rule). A standalone archive is held against its
  key file the same way, also one small GET (`compare_archive`): the key file is
  there and reads, and the archive and its offloaded-files index are at the sizes
  it records; one written before tamper tags records no sizes, so only that it is
  there is checked. What it finds is stamped on
  `mgn_backup_shelf_problem` — one line in the pass's words, empty when every
  backup is whole — and the health check turns anything else into **"A backup
  in backup storage is incomplete"** on the node's card. It catches a partial
  upload, an object deleted out from under retention, and a manifest rewritten
  after its artifacts were pruned. A manifest or key file the pass could not *read* (a
  transport error, an HTTP status) is a fact about the pass, not backup storage: it
  is named in the pass's report and the stamp is left as it was, so a network
  blip is neither shown as an incomplete backup nor clears a real one found
  last time. The check runs on every retention listing, which is once per
  backup cycle for each node, not on every tick. Every offloaded file an index
  it read marks stored and the listing lacks goes to that node's run in the
  same pass as `objects_missing` (to an agent at 1.83.0 or newer, a page that
  fits in the job), and the run stores those files again from the
  site's copy ([Backups § Objects backup storage lost](../../../docs/backups.md)). The
  object half reads every restore point's index in each chain it holds, not
  only the newest, and names the restore points that cannot bring a file back
  by their times (`compare_chain_indexes`); earlier restore points that name a
  lost location stay reported until retention removes their chain.
- **Opened and read** is dispatched as a `verify_backup` job (level 2, of the
  newest complete backup this management node took, of either kind:
  `FleetBackupRun::newest_to_verify()` compares the time of a chain's newest run
  with the time in a standalone archive's name) when `FleetBackupPolicy::is_verify_due()` says
  so: the policy's `verify_every_days` is above zero (fleet default
  `server_manager_fleet_backup_verify_every_days`, 7; 0 means never, stored
  as a decision), the node has a successful backup from here, and either no
  verify has ever been attempted, or the last attempt is older than the
  interval and a newer backup exists. The last attempt is the later of the
  node's verify stamp and the creation of its newest `verify_backup` job,
  whatever became of that job (`FleetBackupPolicy::last_verify_attempt`). A
  result, pass or fail, stamps the node when it is read; a job still waiting,
  or lost with no result, has stamped nothing, and the stamp alone would send
  the whole download again every tick. A verify
  takes its machine's turn the way a backup does and is never
  dispatched beside a running backup, Prepare or verify of the same node; a
  backup due on the same tick waits for it. A node whose agent or release is
  too old to verify a standalone backup is named in the pass message under
  "verification skipped" with what to update, and its card says the same beside
  the last real result; that is not a failed verify, its backup goes on, and so
  does the pass. A failed verify is never retried
  automatically. Level 3 is never scheduled: it is a person's choice on the
  Backups tab.

The pass message names verifies dispatched and skipped the way it names backups.

#### What is reported, and what raises an alarm

`check_status` asks each node's management API for both profiles: whether each is
scheduled, when it last ran, how it went, whether it reached the bucket, and
which recovery key it sealed to. The manager profile's answer is denormalised
onto `mgn_last_backup_time` and `mgn_last_backup_outcome` so the dashboard reads
columns instead of visiting nodes.

**Only this management node's own runs raise an alarm** —
`NodeMonitorHealth::fleet_backup_health()` judges a node a problem when its last backup from
here failed, whose backups have stopped arriving within its schedule's window,
or whose last full backup was a tenth the size of the previous one or smaller
(outcome `warning`, from the node's own `BACKUP_WARNING` line: the run is kept,
the card says "Last backup is suspiciously small" with both sizes).
The alarm is "my backups of this node are broken", not "this node is
unprotected", which is not this management node's call to make.

A node that is backed up and verified, but whose clean-ups after these runs have
not finished for about three days (`BACKUP_CLEANUP_PROBLEM`, kept on the run's
result as `cleanup`), reads "Backed up, but clearing away what is past its time
does not finish" with the part, since when and why, in the node's words
(`kind` `uncleaned`). It opens no incident: the backups are good. The clean-up
after a site's own runs is said on that site.

A failed run is reported from the run history, not from the stamp alone. The
line says since when the runs have been failing and how many, when the last one
worked, and the reason the node gave — a refusal's reason is recorded on the
run's result by `process_backup_run` — and links the failed job. The summary is
`NodeMonitorHealth::backup_run_summary()` over the node's `backup_run` jobs
(`backup_runs_from_here()`, which leaves out skipped runs), counting back to the
last success and stepping over jobs the sweep has not read. A run with no `BACKUP_TIME` line is
stamped at its job's completion time, so a refusal read by the sweep hours later
still says when it happened.

A successful run's `BACKUP_LEVEL` and `BACKUP_BYTES` lines are stored on its job
result as `level` and `bytes`. The Backups tab lists the recent runs from here
(**Recent runs from here**, the last seven `backup_run` jobs) with each one's
outcome, whether it was a full or an incremental, its size, and a link to its
job; a run that printed neither line shows neither.

**A backup problem is an incident** (see *Incidents*), judged exactly as the
node's Backups tab judges it (`NodeMonitorHealth::fleet_backup_health()`,
whose result carries a `kind`): the last run failed (`plane:backup_failed`,
critical, with the reason the node gave and its run); backups are not happening
(`plane:backups_stopped`, critical: the Fleet Backups task paused or off on this
management node, which stops every node's backups at once and is said at once;
no verified recovery key on the node, never
backed up, not landing in storage, or the last success older than the schedule
allows; a node in its first two days with no recovery key yet opens none, since
only its own administrator can set one up, while its Backups tab says so from the
first pass; a node whose backups became possible again, for whatever reason they
were not (switched off, the node disabled, no proven recovery key, its agent
managed from elsewhere, its backups service not paid), is waited for as a new one
is, from that moment (`mgn_backups_resumed_time`)); or a backup was taken but is not proven whole (`plane:backup_unverified`,
a warning: a suspiciously small run, an incomplete stored backup, or
verification failed, stale or never done). A node the scheduler would not back
up, or whose fleet backups somebody switched off, has none. Each clears when
the judgement does.

**The node's word is cross-checked against the bucket.** The scheduler lists each
node's backup storage with this management node's own credential on the first
pass after the node reports a successful run (`FleetBackupRun::witness_landing`,
due while the claimed run started after the last listing; a failed listing is
retried next pass), and the retention pass lists it again before every run. Each
listing stamps what it saw — when backup storage was listed and the newest object
write on it — onto `mgn_backup_shelf_checked_time` and
`mgn_backup_shelf_newest_time`. The health check compares that against the
node's claimed last run: backup storage listed after a claimed success that holds
nothing written since raises **"Backups are not landing"**. Backup storage is the
one witness a compromised or misconfigured node cannot talk into its story —
everything else in the health picture is the node reporting on itself.

A node with fleet backups switched off produces nothing either — that was
somebody's decision.

**Whether a backup is verified restorable is the next question the card
answers**, from `mgn_backup_verify_*` (stamped by `process_verify_backup` from
the job's `VERIFY_*` lines, and adopted from the node's own status report when
the node verified itself and that is newer — `adopt_reported_verify`).
`NodeMonitorHealth::verify_state()` gives four answers: a backup storage problem (above)
is a problem; a verify that failed is a problem, in the node's own words, with
the note that nothing is retried automatically; a pass older than a day past
the node's verify interval (`FleetBackupPolicy::verify_alarm_days()`, 8 days at
the weekly default, and never less than the 9 days a weekly node's backups may
be apart) is **stale**, a problem; and never verified is information
on a healthy card ("Not yet verified restorable") for the same number of days
after the first backup from here, after which it is **"Backups never verified
restorable"**. A verify that
was skipped (not enough disk — "needs N free, has M" — or a busy machine)
records only its reason, beside the last real result.

#### Which key each node holds, and whether it can be backed up

`set_recovery_key.php --report` is asked during `check_status`, and the answer
lands on `mgn_backup_recovery_fpr` and `backup_recovery_state`. It prints
`RECOVERY_KEY=already|none|invalid`, then each backup key's kind on lines of its
own (names only, never key material): `RECOVERY_KEY_KIND=xwing|none|invalid` and
`BACKUP_SITE_KEY=xwing|none|unreadable|invalid` (the machine's own key).
`JobResultProcessor::parse_backup_keys_tokens()` folds those into the status
blob, and a node whose report lacks them is left not reported. The fleet table on
the Targets page reads the columns rather than reaching out to every node on page
load: **Recovery key on the node**, and **Backup keys**
(`RecoveryKeyFleet::keys_state()`): all post-quantum, needs attention (naming each
missing, unreadable or invalid key), or not reported.

That state decides whether the node can be backed up at all, by anyone — the
Targets page lists it as fleet coverage, and `RecoveryKeyFleet::has_own_key()` is
the one predicate every surface asks. Whose key it is is not compared against
this management node's: a node holding a key this machine has never seen is a node
whose operator holds their own recovery key, which is the intended arrangement.

It is **reported and never written**. There is no job type that can write it, and
`set_recovery_key.php` refuses `--public` outright so a stale management node finds
out rather than succeeding. A node's key is set up on that node's own Backups
page, with the possession ceremony that makes it trustworthy — the page generates
a keypair in the browser and runs the challenge in one pass.

### Disaster recovery

A lost node is rebuilt on a new machine from its offsite backups as a **copy from
backups** on its Copy tab (*A copy run from backups*, above): the new machine reads
the newest chain at its storage provider itself, its owner opens the chain's key
with the recovery key on the new machine's own page, and the copy restores it,
takes the chain's `secret_box_key` so every sealed value opens, and switches over
under the node's own id.

By hand, with no management node:

1. Fetch the archive and its envelope (`{archive}.keys.json`) from the bucket.
2. Recover the archive key on a machine holding the recovery private key:
   `php backup_envelope.php open --sidecar {archive}.keys.json --private /path/to/recovery.key --key-out /tmp/k`
3. Install a fresh site on the new machine, then restore onto it with
   `restore_project.sh --key-file /tmp/k` (or `restore_chain.sh --key-file /tmp/k
   --adopt-secret-key` for a chain, which takes the chain's `secret_box_key` so
   sealed values open). The data comes back; the code is the new machine's own
   ([Backups](../../../docs/backups.md#what-a-restore-brings-back)). Without that
   key the new machine keeps its own, so every
   sealed value from the old one is dead and is entered again
   ([Sealed Secrets](../../../docs/sealed_secrets.md#prevention--scrub-on-copy)).

On the node itself no key is needed: `restore_project.sh` finds the envelope beside
the archive and opens it with `config/backup_site_key`.

This brings back the data of a management node too — the envelopes sit in the
bucket alongside the archives, so bucket credentials plus the password-manager
private key are sufficient. No site's recovery depends on any other site being
alive.

The **agent signing key** (the fleet trust root, `config/agent_signing_key`) is in no
backup, and neither is the release signing key beside it (`release_statement_key`):
every archive opens with a key the web user can read, and the web user must never be
able to sign code (`_backup_root_only_files.sh`). Keep a copy of both offline. A
publishing box that is rebuilt gets them from there. The dashboard's trust-root
check looks only for an offsite whole-site backup of this machine that this site's
proven recovery key opens, so its silence says nothing about these two files.

## How It Works: the Plane Names a Job, the Node Runs It

A job names an operation. This management node chooses which one and with what
values; the machine's own agent holds the code that does it, and refuses
anything it does not know ([The agent channel](#the-agent-channel)). Nothing here
writes a command for a node to run.

**When an admin triggers an operation:**

1. `JobCommandBuilder::build_<operation>()` checks that this node can do it and
   returns the job's envelope. A node that cannot is refused here, with what to do
   about it: pair the node, or update its agent.
2. `ManagementJob::createFromBuild()` stores the job as `pending`.
3. The node's agent asks for work. While no other job is running for that node it
   is handed the oldest pending one, which then reads `running`
   (`AgentChannelEndpoint::claim_next_job_for()`).
4. The agent looks the name up among the primitives compiled into it, checks the
   values and the primitive's class, and runs it. A destructive one waits for the
   node's own operator to approve it on the node.
5. The agent posts one answer: `completed`, `failed` or `refused`, with the
   primitive's data and its log. `AgentChannelEndpoint::record_result()` writes it to
   the job: the data as one line of JSON, then the log.
6. `JobResultProcessor::process_<job type>()` turns the data into the job's result
   and updates the node.

**What a job looks like in the database** (`mjb_commands`):

```json
{
    "primitive": "restart_unit",
    "params": {"unit": "php-fpm"},
    "steps": [{"type": "primitive", "label": "Agent primitive: restart_unit"}]
}
```

`primitive` and `params` are what the agent is given. Nothing runs `steps`: it makes
an agent that does not know the envelope fail the job instead of reporting an empty
one as done. `params` holds at most 60 KiB (`ManagementJob::MAX_PARAMS_BYTES`), or
1020 KiB for the few primitives that carry a whole backup chain's links or a copy's
export (`CHAIN_WORDS`).

### Work this management node does itself

A **probe** job (`{"probe": "check_status"}`) is work this plane does itself, and
it is already finished by the time the row exists. `NodeHealthProbe` reads what
the machine publishes about itself over HTTP, or establishes that it answers on
its port, then folds the figures onto the node and writes the row in a terminal
state. This is how a machine that carries no agent and hosts no site is asked
about itself: the ScrollDaddy DNS servers report their own disk and memory, the
programs they run and how their updates went in their `/health` document, and so does the mail relay: it dials its own Postfix
over the loopback and answers 200 or 503, with its disk and memory. No machine
of ours dials port 25, so this plane never connects to a relay's port 25; a relay
too old to answer `/health` keeps a TCP check on 25 until its update.

[Edge versus direct](#edge-versus-direct) files the same kind of row
(`{"probe": "edge_vs_origin"}`).

`createFromBuild()` reads which of the two a builder returned, so a caller
dispatches an operation and never chooses how it travels. `ManagementJob::createJob()`
refuses anything else: a list of steps or shell commands throws, because nothing
would ever run it.

## Adding a New Job Type

A new operation has two halves: a primitive in the agent (`/home/user1/joinery-agent`),
which does the work, and a builder here, which asks for it. A builder alone reaches
no node. `restart_unit` is the example.

1. **The primitive.** Add a file under the agent's `primitives/` that registers it, and
   raise `version` in `main.go`:

```go
// primitives/operate_restart_unit.go
func init() {
	Register(Primitive{
		Name:        "restart_unit",
		Class:       ClassOperate,
		Machine:     true, // also offered on a machine with no site
		Description: "Restart one of the host's expected units ...",
		Params: []ParamSpec{
			{Name: "unit", Type: ParamEnum, Required: true, Values: restartUnitUnits},
		},
		Script: &ScriptSpec{
			Interpreter: "/bin/bash",
			ScriptPath:  restartUnitScript,
			Args:        []string{"{unit}"},
		},
		Timeout: 4 * time.Minute,
	})
}
```

   It has either a `Script`, a file of the release checked against its signed
   manifest before it runs, or a `Run` function in Go. Every parameter is declared
   with its bounds, and a destructive primitive also says what its operator is
   approving (`Describe`, or `Ceremony` when another machine's operator approves).
   `Register()` stops the agent at start when a declaration is incomplete.

2. **The builder.** Add two methods to `JobCommandBuilder`. The one ending in
   `_primitive` is what makes the operation known (`has_primitive()`); the other
   refuses a node that does not have it:

```php
public static function build_restart_unit($node, $unit) {
    if (!self::has_primitive($node, 'restart_unit')) {
        throw new Exception(
            "Node '{$node->get('mgn_slug')}' cannot restart a service. "
            . AgentVocabulary::needs_newer_agent_text($node, ['restart_unit']));
    }
    return self::build_restart_unit_primitive($node, $unit);
}

public static function build_restart_unit_primitive($node, $unit) {
    $unit = (string)$unit;
    if (!array_key_exists($unit, self::RESTART_UNIT_UNITS)) {
        throw new Exception("'" . $unit . "' is not a service the node will restart.");
    }
    return ['primitive' => 'restart_unit', 'params' => ['unit' => $unit]];
}
```

3. **The button.** On the node page, add a POST button with the action's name, a case
   in `logic/node_detail_actions_logic.php`, and the level the action needs in
   `SmActionLevels::PAGES`:

```php
case 'restart_unit': {
    $built = JobCommandBuilder::build_restart_unit($node, (string)($_POST['unit'] ?? ''));
    $job = ManagementJob::createFromBuild($node->key, 'restart_unit', $built, null, $uid);
    return self::jobUrl($job);
}
```

4. **The answer.** Add `process_<job type>()` to `JobResultProcessor` when the data
   should become a result the pages read. Without one the job keeps its output and
   shows it as it came.

5. **A long one.** An operation that may take longer than 15 minutes gets an entry in
   `ManagementJob::PRIMITIVE_CLAIM_BUDGETS`, longer than the primitive's own `Timeout`;
   `tests/primitive_transport_parity_test.php` compares the two.

6. **A question asked from outside the node page.** An `observe` primitive the API may
   ask ([Asking a node from outside the node page](#asking-a-node-from-outside-the-node-page))
   is listed in `ObserveWordAsk::WORDS`, with the parameters it takes in `KEYS`.

A node can be asked once its agent is a version that has the primitive and has
checked in. Until then the builder refuses it.

## Management API (Read-Only)

Every Joinery instance exposes a namespaced read-only HTTP surface at `/api/v1/management/*`. No job travels over it. With a node's API credential on record this management node reads two of its endpoints itself: `health`, for the API indicator on the node's API Keys tab, and `stats`, for the dashboard's status refresh and for an uptime check set to the API method (`JobCommandBuilder::probe_api_health()` and `fetch_status_via_api()`).

**Endpoints** (all under `/api/v1/management/`, all `GET`, all JSON):

| Endpoint | What it answers |
|----------|-----------------|
| `health` | That the site answers, and its version |
| `stats` | Disk, memory, load, uptime, PostgreSQL, Joinery version, databases, the backups' state: the facts `check_status` reports |
| `version` | Joinery version, schema version and each plugin's version |
| `databases` | The PostgreSQL databases the site can reach |
| `errors/recent` | The last error log lines that record a PHP error, warning or exception |
| `backups/list` | The files in the site's backup folder |

Discovery: `GET /api/v1/management` returns every endpoint with its description.

**Authentication** uses the existing API key system (`apk_api_keys` — same key headers and hashing as public CRUD; resolved by `ApiAuth::authenticate()`). The gate (`ApiAuth::authorize()`, with `requires_machine_key + min_user_permission: 10`) has **two requirements**: the key must be a **machine key** (`apk_type = machine`) — user session keys minted via `/api/v1/auth/login` get 403 here, so a superadmin logging into a phone app can't reach the management node — **and** its owning user must be a superadmin (`usr_permission >= 10`). `apk_permission` is NOT a gate here — it's the CRUD-axis capability and is orthogonal. A superadmin's machine key with `apk_permission=1` can call management endpoints; a permission-5 admin's key cannot, regardless of `apk_permission`.

**Adding a management key for a node:** on the target node, Admin → API Keys → New Key (admin-created keys are machine keys, which is what the management node requires), owner = a superadmin user, `apk_permission = 1`, IP-restrict to the management node's egress IP. Paste the public/secret pair into the node's API Keys tab on the management node's Server Manager ("API Credential" box).

> **IP restriction behind a proxy:** the restriction is checked against the address Apache resolved for the request. `host_housekeeping.sh` sets up `mod_remoteip` to take it from `X-Forwarded-For` only when the request came from Cloudflare's published ranges or, inside a container, from the host's own proxy.

**Adding a new management endpoint:** drop a file under `includes/management_api/<name>_handler.php` with `<name>_handler($request)` + `<name>_handler_api()` meta function. Nested paths mirror directories (`backups/list_handler.php` → `GET /api/v1/management/backups/list`). Parallels the action-endpoint convention in `logic/*_logic.php`. The machine-key + superadmin default applies automatically; a handler can **tighten** it (never loosen) by returning an `'auth'` block from `<name>_handler_api()` — e.g. `'auth' => ['capability' => 'delete']` for a destructive endpoint. See [docs/api.md](../../../docs/api.md#declaring-endpoint-authorization).

**TLS verification** is strict by default. The `mgn_tls_insecure` boolean on `mgn_managed_nodes` opts a single node out for dev/local instances without a cert from a trusted CA. The certificate is also what keeps a request to a node's site from reaching another machine when the site's domain points somewhere else (a buyer owns their domain), so a node opted out has no such check. The key goes to an `https://` address only (`JobCommandBuilder::api_creds_problem()`, `ServiceClient::mayCarrySecret()`): a node whose site URL is `http://` is not called, and an API uptime check on it is skipped with that reason. While a key is stored, the site URL's host and `mgn_tls_insecure` change only at the key's own level, 10, whatever saves the node (`ManagedNode::authenticate_columns()`). Audit: `SELECT mgn_slug FROM mgn_managed_nodes WHERE mgn_tls_insecure = true`.

## Data Models

### ManagedNode (`mgn_managed_nodes`)

Represents a remote Joinery instance. Key fields:

- `mgn_name` -- Display name (e.g., "Empowered Health Production")
- `mgn_slug` -- Short identifier, unique (e.g., "empoweredhealthtn")
- `mgn_host` -- SSH host (IP or hostname)
- `mgn_ssh_user`, `mgn_ssh_key_path`, `mgn_ssh_port` -- SSH connection details
- `mgn_container_name` -- Docker container name (null for bare metal)
- `mgn_web_root` -- Path to `public_html` inside the server/container. Empty means the node hosts no site (no backup, no recovery-key report). The node's agent reports it at join and in every `check_status`; a report fills an empty one (an absolute path ending `/public_html`) and never replaces a set one — a difference is logged.
- `mgn_last_status_data` -- JSON from last status check (disk, memory, load, etc.)
- `mgn_joinery_version` -- Last known version string

### CustomerCloudAccount (`cca_customer_cloud_accounts`)

A user's OAuth-linked cloud provider account (one row per user + provider).
Holds the SecretBox-encrypted token set via `storeToken()`/`getToken()`;
`cca_status` is `active`, `refresh_failed`, or `revoked` (the latter two mean
the buyer must re-connect).

### CustomerCloudProvision (`cvp_customer_cloud_provisions`)

One cloud-instance provision, request to running site. `cvp_origin` is
`buyer` (the configure page's draft; `cvp_external_order_item_id` is stamped
at activation and required from `ready` on), `order` (keyed to the getjoinery
order item — `cvp_external_order_item_id`, unique, required for this origin)
or `admin` (no order item); `cvp_status` is the state machine documented under
[Customer-Cloud Fulfillment](#customer-cloud-fulfillment), preceded for a
buyer row by `draft` and `pending_payment`; a buyer row also carries
`cvp_domain_source` (`own` | `register`), the frozen `cvp_domain_quote` /
`cvp_domain_quote_time` and the sealed `cvp_registrant_sealed`, held only
until activation copies it to the registration row; install parameters
ride on the row (`cvp_docker_mode`, `cvp_install_mode`, `cvp_source_node_id`,
`cvp_port`, `cvp_sitename`, and for install mode `copy`
the release it installs at, `cvp_release`); links to the account
(`cvp_cca_customer_cloud_account_id`), instance (`cvp_instance_id`/`_ip`), and resulting
node (`cvp_mgn_managed_node_id`).

### SiteCopy (`scp_site_copies`)

One site copied onto a new server, from its start to its discard
([Site copy](#site-copy)): the source (`scp_source_node_id`), the copy's node
row once it exists (`scp_copy_node_id`), the provision when this management
node created the server (`scp_cvp_customer_cloud_provision_id`), the release
the copy was installed at (`scp_release`), `scp_status` (`waiting`, `copying`,
`dormant`, `halted`, `discarded`, and the switch-over's `freezing`, `ready`,
`starting`, `undoing`, `switched`, `returning`, `finished`), where the copy
comes from (`scp_from`: the running `source`, or its `backups` when its server
is dead), the current or last run's
steps (`scp_steps`: op, side, an argument such as on or off, job, verdict,
reason), the chain it applied and that chain's newest run time, the census
comparison (`scp_census`), the look path, why it stopped, when it was last
copied, and the switch-over's record (`scp_switch`: the phase, how the address
moves, the zone and each record moved with its old and new address or the
swap's plan (each machine's instance, address and reverse DNS), where the
address is now, and when the site froze, the address moved and was proven,
and moved back). A
source has at most one live copy (`SiteCopy::live_for_source()`).

### RegisteredDomain (`rdm_registered_domains`)

One domain bought on a buyer's behalf. Two independent axes run along the row
and must not be conflated: `rdm_status` is fulfillment (`pending` →
`registered` → `active`, or `failed`), and `rdm_graduation_state` is custody
(`operator_managed` → `push_requested` → `push_sent` → `self_custody`). Legal
ownership belongs to neither — the buyer is the registrant from registration.

- `rdm_domain` -- the name, lowercase and unique
- `rdm_usr_user_id` -- the buyer; deletion is refused while a domain is theirs
- `rdm_external_order_item_id` -- the order item both this and the compute leg
  hang off, and the intake's idempotency key
- `rdm_mgn_managed_node_id` -- the box, resolved during fulfillment
- `rdm_registrant_sealed` -- the WHOIS contact block, SecretBox-sealed
- `rdm_dns_bootstrap_time` / `rdm_dns_mail_time` / `rdm_ptr_time` -- the
  idempotency ledger: null means outstanding, stamped means never redone
- `rdm_expiry_time`, `rdm_expiry_checked_time`, `rdm_prompt_pushed_time` --
  the countdown, its weekly refresh, and whether the buyer has been told
- `rdm_taken_time` -- stamped beside `failed` when the registrar found the
  name taken after payment; the one failure the buyer fixes themselves, by
  choosing an alternate on their sites page

### ManagementJob (`mjb_management_jobs`)

Represents a queued, running, or completed operation. Key fields:

- `mjb_mgn_managed_node_id` -- Target node (FK to mgn_managed_nodes)
- `mjb_job_type` -- Label for display/filtering (e.g., "backup_run")
- `mjb_status` -- `pending`, `running`, `completed`, `failed`, or `cancelled`
- `mjb_commands` -- JSON naming the primitive and its params, or the probe ([How It Works](#how-it-works-the-plane-names-a-job-the-node-runs-it))
- `mjb_agent_outcome` -- What the node answered: `completed`, `failed` or `refused`; `lost` when it never did
- `mjb_output` -- The node's answer: its data as one line of JSON, then the agent's log
- `mjb_result` -- Structured JSON populated by `JobResultProcessor` after completion
- `mjb_current_step` / `mjb_total_steps` -- 0 of 1 until the node has answered, then 1 of 1
- `mjb_svr_shelf_run_id` -- The broker run a backup or re-upload job took, opened when the agent claimed it

Create a job from what a builder returned:

```php
$built = JobCommandBuilder::build_restart_unit($node, 'php-fpm');
$job = ManagementJob::createFromBuild(
    $node->key,             // target node
    'restart_unit',         // job type label
    $built,                 // the builder's envelope
    null,                   // more to record with the job; the envelope's params are recorded already
    $session->get_user_id() // who triggered it
);
```

### BackupTarget (`bkt_backup_targets`)

Configured storage target for backups. Key fields:

- `bkt_name` -- Display name (e.g., "Production B2")
- `bkt_provider` -- `b2`, `s3`, or `linode`
- `bkt_bucket` -- Bucket name (required)
- `bkt_path_prefix` -- Path prefix within the bucket (default: `joinery-backups`)
- `bkt_credentials` -- JSON with the unified shape `{access_key, secret_key, region, endpoint}` for every provider; B2's region/endpoint are auto-detected at save time
- `bkt_delete_local` -- Whether to delete local backup after successful upload
- `bkt_enabled` -- Whether this target is active

### AgentHeartbeat (`ahb_agent_heartbeats`)

Single-row table tracking agent liveness. Updated every 30 seconds by the Go agent. The dashboard checks `ahb_last_heartbeat` to show online/offline status.

## Uptime Monitoring

A lightweight per-node uptime check runs on each scheduled-task tick (~15 min). It updates live state on `mgn_managed_nodes`. A site that goes down is an **incident** (`plane:site_down`, see *Incidents*): the reconciler opens it from these columns, tells the superadmins once, and clears it when the site answers again.

**Augmented `mgn_managed_nodes` fields:**

- `mgn_uptime_enabled` (bool, default true) — per-node on/off
- `mgn_uptime_check_type` (varchar, default `'http_status'`) — which check method to use (see below). `http_status` is the default because it concludes up/down for any node with a site URL and needs no setup; `api` is an opt-in that requires API keys provisioned on the node.
- `mgn_uptime_last_status` (varchar) — `'up'` / `'down'` / null (never checked)
- `mgn_uptime_consecutive_failures` (int) — streak counter for threshold logic
- `mgn_uptime_down_since` (timestamp) — when current outage started, null when up
- `mgn_uptime_down_reason` (varchar) — what the newest failing probe saw while down (the incident's evidence), null when up
- `mgn_uptime_down_answered` (bool) — whether the machine answered the newest failing probe at all (an HTTP status, or a redirect on the `api` check) or not (refused, timed out); null when up. The package fix soak reads it (see `docs/deploy_and_upgrade.md`, *Stages*)
- `mgn_cert_expiry_ts` (timestamp) — observed `notAfter` of the served TLS cert (see Certificate monitoring)
- `mgn_cert_problem` (jsonb) — the served certificate's current problem (`reason`, `title`, `not_after`, `detail`), or null; the certificate incident's evidence

"Last checked at" reuses the existing `mgn_last_status_check` — both check types update it.

**Per-node IP pinning.** `http_status` checks pin the request to the node's own `mgn_host` IP (`CURLOPT_RESOLVE`, SNI/Host preserved) when `mgn_host` is an IP literal **and** appears in the site hostname's public A records (`DnsResolver::getA()`) — the same directly-exposed guard `check_cert_expiry()` uses. A node behind a shared or round-robin hostname (e.g. two DNS servers sharing `dns.scrolldaddy.app` via dual A records) is therefore checked as *itself*, not whichever A record DNS happens to return — otherwise a single dead node hides behind its live partner. The guard matters: pinning a Cloudflare-fronted node to its origin IP would bypass the edge and hit the Apache default-vhost fallback cert, failing SNI/cert validation and reporting a false down — so nodes that aren't directly exposed are checked unpinned, through the public hostname, same as before pinning existed.

**Check types** (extensible via a single dispatch switch in `RunNodeUptimeChecks::run_check()`):

| Value | Behavior |
|-------|----------|
| `api` | Reuses `JobCommandBuilder::fetch_status_via_api($node)`. `reason='transport'` (DNS/connect/timeout) counts as down. **3xx responses also count as down** — the API endpoint should never redirect, so a 3xx means the request never reached the API handler (typical cause: infrastructure-level HTTP→HTTPS redirect, possibly looping if Cloudflare is in Flexible mode). Auth (401/403), body errors, and non-3xx non-200 statuses all mean the server responded → up. `reason='config'` (missing API keys) is a misconfiguration: logged to error log and skipped, never a false down. |
| `http_status` | Plain curl GET to `mgn_site_url`. Success = HTTP status in 2xx or 3xx. Forced when `mgn_skip_joinery_checks=true` regardless of stored check type. |

Add more types by adding a method to `RunNodeUptimeChecks` and a `case` to the dispatch — no schema change needed.

**Tick logic** (`plugins/server_manager/tasks/RunNodeUptimeChecks.php`):

1. Iterate non-deleted nodes where `mgn_enabled` and `mgn_uptime_enabled` are true and `mgn_site_url` is set.
2. Dispatch on `mgn_uptime_check_type` (with `mgn_skip_joinery_checks` overriding to `http_status`).
3. Apply state machine:
   - On success: clear the failure counter, `down_since` and `down_reason`, set status `'up'`.
   - On failure: increment `consecutive_failures`. Once it reaches `FAILURE_THRESHOLD` (default 2), keep the probe's message in `down_reason`; if prior status wasn't `'down'`, set status `'down'` and `down_since=now()`.
   - **Inconclusive**: the probe records why in `mgn_uptime_last_error` and returns without touching status, the failure counter or `down_since`, so it neither opens nor clears an incident. `mgn_uptime_last_conclusive` is deliberately left alone, so a node that can never conclude eventually surfaces as stale rather than as healthy.

Constants on the class: `TIMEOUT_SECONDS=10`, `FAILURE_THRESHOLD=2`. The cron tick interval (~15 min) is the natural rate limiter.

**A probe only concludes when it reached the node.** A failure inside the monitoring host's own name resolution is evidence about the monitoring host, not about the node, so it is inconclusive. Without this, one broken resolver on the management node fails every probe within a single tick, carries the whole fleet past the failure threshold together, and reports every site down while every site is serving traffic — an inverted signal, since the one machine actually at fault is the only one reporting nothing wrong.

`NodeMonitorHealth::is_name_resolution_failure($errno, $message)` makes the call, and all three check types route through it. It matches curl's `CURLE_COULDNT_RESOLVE_HOST`/`_PROXY` by number, and matches on message text for the two cases that carry no distinguishing number: a resolver that hangs rather than answering (curl reports the generic `CURLE_OPERATION_TIMEDOUT`, wording it "Resolving timed out after…"), and `fsockopen`, which reports getaddrinfo's text with errno 0. Everything else — refused connections, TLS failures, timeouts once dialling has begun — stays a genuine down result.

The recorded error is worded from the monitoring host's point of view (`monitoring host could not resolve <name> (…)`) so the dashboard points at the real fault, and the tick's summary line counts these as skipped with the reason attached.

**UI:**

- Node edit form (`node_detail` overview tab and `node_add`): a "Monitor uptime" checkbox and a "Check type" dropdown. When `mgn_skip_joinery_checks` is on, the runtime forces `http_status` regardless of the stored value (so picking `api` here is harmless for non-Joinery nodes).
- Node detail overview tab: a one-line uptime status under "Last checked" — `Up`, `Down since X`, `disabled`, or `not yet checked`.

### Certificate monitoring

Every enabled node also gets an **independent TLS certificate check** on each tick (`RunNodeUptimeChecks::check_cert_expiry()`), separate from the up/down probe. It finds when a certificate **the node renews itself** stops renewing — the failure mode where auto-renewal silently breaks and the certificate expires unnoticed.

It reads the **served certificate over the wire** (`stream_socket_client` on `ssl://mgn_host:443`, `capture_peer_cert`, SNI = the site hostname), so it sees whatever the cert manager actually serves — Caddy, certbot, anything. Validity is deliberately *not* verified, so the `notAfter` of an already-expired or near-expiry cert is still readable.

**The record follows a machine that moved.** When the address on record is public and the site's own machine reports other public addresses without it (moved at the provider by hand), the check takes the first reported address of the same family. `mgn_host` becomes that address, and the certificate is read there, when three things hold (`follow_moved_address()`): this management node knows the address as no other machine's (`address_is_anothers()`), the address on record no longer answers with a certificate naming the site, and the reported one answers with a certificate this server trusts and that names it. The machine's report alone never changes the record: an address decides which jobs, joins and host records are a machine's, and a site's name can be its machine's own word too. Containers, bare hosts, host names, machines that report no public address and servers a member added are left as recorded.

**Fronted nodes are watched the same as direct ones.** The probe is pinned to `mgn_host`, so a name proxied through Cloudflare is answered by the origin, not the edge. The edge renews its own certificate; the origin behind it holds another that expires on its own schedule, and on Cloudflare Full (not Strict) an expired origin certificate is accepted and invisible — right up until Strict is enabled and it is an outage. One test decides whose certificate it is: the served cert's CN/SANs must cover the hostname (`cert_covers_host()`). A certificate for some other name is not this node's to date, but it is reported (reason 4 below).

On a monitored node it stores `mgn_cert_expiry_ts` and, in `mgn_cert_problem`, the first of five reasons (`cert_alert_verdict()`, `www_gap()`, `uncovered_problem()`, `placeholder_problem()`), or null when there is none:

1. **Renewal overdue.** A standard ACME client replaces a certificate at two thirds of its life (`renewal_due_ts()`); when that date is more than a day past and the certificate on the wire is still the one that was due, renewal on the node is failing. No stored fingerprint is needed: the due date is computed from the served certificate's own dates, so a replacement carries a fresh `notBefore` and its own due date lies ahead. For a 90-day certificate this fires around day 61, nine days before the expiry threshold would.
2. **Expiry approaching.** Days remaining under `server_manager_cert_expiry_warn_days` (default **21**) — the safety net for a certificate whose issue date cannot be read.
3. **www uncovered.** When `www.<hostname>` resolves, the origin is probed again with `www.` as SNI; a certificate that does not cover it is its own reason, because a Strict flip would take the www address dark while the apex looks healthy. A www that does not resolve is not mentioned.
4. **Origin uncovered.** The origin answers TLS but with a certificate for other names — a shared fallback vhost on the host. Under Full the site serves; under Full (Strict) it goes dark. The problem names the presented names and the wanted one and the tool that fixes it (`issue_origin_cert.sh`). Nothing is stored for a foreign certificate: its expiry is not this node's.
5. **Origin on its placeholder.** The origin answers with a self-signed certificate (`is_self_signed()`: its issuer is its subject), the placeholder a site is given until its real certificate is issued. It names the site, so it covers the name, but nothing renews it and Full (Strict) or a visitor reaching the origin directly refuses it. The problem carries when it was first seen (`since`, kept across checks by `placeholder_since()`) and the fix: `setup_ssl.sh` on the site's own server, or the agent bundle's `setup_ssl.sh` on its host for a site in a container. Its ten-year expiry is not stored.

A stored problem is an incident, `plane:certificate` (`IncidentSourceCertificate`): a warning, critical once fewer than seven days remain. The placeholder is one only once it has been served for a day (`PLACEHOLDER_GRACE_SECONDS`), and never while `mgn_ssl_state` is `pending`: a new site answers with it until its name reaches it, and ProvisionPendingSsl says what a pending provision waits on. Its evidence is the diagnosis read off the served certificate (`expiry_problem()`): issue date, lifetime, renewal-due date and whether it is overdue, issuer, serial, and the www re-issue line when that is the gap. It clears when a later check finds nothing wrong. The node detail overview shows a "TLS cert: expires …" line (warning-styled under threshold) whenever `mgn_cert_expiry_ts` is set — which also surfaces certs the certbot-file SSL tile can't see (e.g. Caddy nodes).

This is distinct from `mgn_ssl_state` / the SSL tile, which track certbot **provisioning** status (does an LE cert exist on disk) — a different question from "is the served cert about to expire," and largely a different set of nodes. The two are orthogonal.

## Safety Constraints

1. **No safety copy before a restore** -- `restore_database` and `restore_project` replace the node's database (and, for `restore_project`, its project tree) with the archive, and nothing is saved of what they replace. The operator approves the destructive job on the node itself, and the approval states that anything written since the archive was taken is gone.

2. **Database restores replace** -- A database restore leaves the target equal to the snapshot. Every restore verifies the archive with `gunzip -t` before anything is destroyed, drops and recreates the `public` schema so target-only objects are removed too, and loads with `psql -v ON_ERROR_STOP=1` so the first load error fails the job instead of completing a partial restore. Dumps are plain `pg_dump` snapshots -- the restore step owns the replacement guarantee, so it holds for any file it is fed. Backup files restore onto the site that made them, where the database role matches.

3. **One job per node** -- This management node hands a node no job while another is `running` for it, and an agent asks for work only while it runs nothing. Queued jobs run in the order they were made.

4. **A job that never reports** -- It is failed as `lost` and never handed out again ([When a claim does not come back](#when-a-claim-does-not-come-back)).

5. **Time limits** -- Every primitive has its own time limit, compiled into the agent, which ends it there. This management node waits longer than that before it gives the job up (`ManagementJob::PRIMITIVE_CLAIM_BUDGETS`, 15 minutes for the rest).

6. **No commands from here** -- A job carries a primitive's name and checked values, never a command.

7. **Remote credentials at runtime** -- Database credentials for backup/copy/restore are extracted from each node's `Globalvars_site.php` at execution time, never stored on the management node.

## API Actions

The dashboard's page JS calls these `POST /api/v1/action/server_manager/{name}`
actions with the browser-session credential (superadmin only, floor 10) and
reads the response envelope's `data`. The full set: `probe_api`, `job_status`,
`backup_actions`, `refresh_node_status`.

### `server_manager/job_status`

Polled by the job detail page for live output.

Parameters:
- `job_id` (int) -- job to query
- `output_offset` (int) -- character position; only new output since this offset is returned

Response:
```json
{
    "success": true,
    "status": "completed",
    "new_output": "Restarted php8.5-fpm.service\n",
    "output_offset": 29,
    "current_step": 1,
    "total_steps": 1,
    "error_message": null
}
```

The UI polls every 2 seconds while a job is running and stops when status is `completed` or `failed`.

### `server_manager/backup_actions`

Used by the backup browser on the Backups tab.

| Action | Method | Parameters | Returns |
|--------|--------|------------|---------|
| `refresh_list` | POST | `node_id` | `{success, job_id}` -- creates a `list_backups` job |
| `delete_file` | POST | `node_id`, `target` (local/cloud/both), `local_path`, `cloud_path`, `space_id` (the storage space the listing names) | `{success, job_id}` -- the copy in backup storage is deleted at once, a standalone archive with its key file and index; a copy on the node by a `delete_backup` job, and only then is there a `job_id` |
| `upload_file` | POST | `node_id`, `local_path` | `{success, job_id}` -- pushes a local-only backup to the node's target |
| `download_file` | POST | `node_id`, `filename`, `cloud_path`, `profile` (whose folder it is in), `space_id` | `{success, job_id}` -- brings a cloud-only backup back onto the node by signed link |
| `stage_chain` | POST | `node_id`, `chain_id`, `profile`, `seq` (optional) | `{success, job_id}` -- Prepare: downloads a run's set onto the node by signed links |
| `verify_backup` | POST | `node_id`, `chain_id` with `seq` (optional), or `filename` for a standalone backup, `profile`, `level` (2 or 3), `space_id` (optional) | `{success, job_id}` -- creates a `verify_backup` job |
| `restore_objects` | POST | `node_id`, `chain_id`, `profile`, `seq` (optional), `mode` (`missing` default, or `all`) | `{success, job_id}` -- **Bring them back**: starts the `restore_objects` survey job (`FleetObjectRestore::start`); the page jobs follow from its result |
| `list_status` | POST | `node_id`, `job_id` (optional) | without a job: `{success, status, backup_list, last_scan, cloud_error}`, the files on the node as last scanned and those in backup storage; with a job id: `{success, status, job_status}`, that job's state |

## Troubleshooting

**Agent shows Offline on dashboard**
- Check the agent is running: `sudo systemctl status joinery-agent`
- Check logs: `journalctl -u joinery-agent -f`
- Verify DB credentials in `/etc/joinery-agent/joinery-agent.env` match those in `Globalvars_site.php`

**Jobs stay in `pending`**
- The node's agent is not running or cannot reach this management node: `journalctl -u joinery-agent` on the node says which
- Another job is running on the same node

**A job fails with "What it did on the node is unknown"**
- The agent or its machine restarted before it answered, or the answer never arrived ([When a claim does not come back](#when-a-claim-does-not-come-back)). Look at the node first, then use **Re-run**.

**A job fails with "Refused by the node:"**
- The node's agent would not run it, and the rest of the message says why ([Reading refusals](#reading-refusals)).

## File Reference

### Plugin (`plugins/server_manager/`)

| File | Purpose |
|------|---------|
| `plugin.json` | Plugin metadata |
| `uninstall.php` | Removes settings and menu entries on uninstall |
| `data/managed_nodes_class.php` | ManagedNode + MultiManagedNode |
| `data/management_jobs_class.php` | ManagementJob + MultiManagementJob |
| `data/agent_heartbeats_class.php` | AgentHeartbeat + MultiAgentHeartbeat |
| `data/backup_targets_class.php` | BackupTarget + MultiBackupTarget |
| `data/registered_domains_class.php` | RegisteredDomain + MultiRegisteredDomain |
| `includes/domain_registrar/DomainRegistrarProvider.php` | The registrar seam + `DomainRegistrarException` (transient vs terminal) |
| `includes/domain_registrar/DomainRegistrarRegistry.php` | Interface-based registrar discovery, plus the shared domain-name and TLD gates |
| `includes/domain_registrar/NamecheapRegistrar.php` | Namecheap: availability, pricing, registration, WHOIS privacy, expiry, custody probe |
| `includes/requirements/ManagedSiteRequirement.php` | The one answer a customer-cloud line carries: the buyer's frozen draft id, plus the domain-year line from its frozen quote |
| `includes/requirements/JoineryServiceRequirement.php` | The one answer a services line carries: the id of one of the buyer's connected site's service rows |
| `includes/fulfillment_providers/JoineryServicesFulfillment.php` | The `joinery_services` provider: the plan ladder, the checks before the charge, the date at payment, following a subscription's period end, what is on sale |
| `includes/ManagedSiteDraft.php` | The draft before payment: find, validate and freeze, unfreeze, delete, the Managed product and its price, the Continue-to-payment form |
| `includes/ManagedDomainIntake.php` | The one gate for what a domain and a registrant may be, and the live quote |
| `includes/provisioning/SweepSiteDrafts.php` | Expire old drafts, thaw old frozen ones |
| `includes/provisioning/ProvisionManagedDomains.php` | Register → web DNS → mail DNS → PTR → active |
| `includes/provisioning/ManagedDomainWatch.php` | Expiry refresh, the six-month prompt, custody detection, the node banner push |
| `logic/domain_check_logic.php` | `/api/v1/action/server_manager/domain_check` — live availability for the configure page and the taken-name alternate |
| `includes/JobCommandBuilder.php` | Builds the envelope of every job type |
| `includes/JobResultProcessor.php` | Parses completed job output into structured data |
| `includes/S3Signer.php` | AWS SigV4 signer for S3-compatible storage: requests, the one presigner, and paginated listing |
| `includes/StorageProvider.php` | The one provider catalogue: labels, endpoint patterns, region rules, addressing, console links |
| `includes/BackupTargetForm.php` | The one backup target form and save path, the same one the core Backups page draws |
| `includes/services/ServicesNudge.php` | The reminder emails to a self-hosted site's owner: 80% and 100% of an allowance, the notice window, the date, the stop, no recovery key, no backup; each once |
| `includes/services/NodeBroker.php` | A Managed node's broker runs: opened at job hand-out with a token, begin, sign, finish, abort, and the expiry pass |
| `includes/services/BrokerEndpoint.php` | `/api/v1/broker/*`: the token-authenticated HTTP shell a node's backup run calls |
| `includes/TargetTester.php` | Connection test on Save for Backup Targets |
| `includes/BackupListHelper.php` | Merges latest local list_backups job output with live cloud listing into a unified file table |
| `ajax/job_status.php` | Live job output polling |
| `ajax/backup_actions.php` | Backup browser actions (scan, delete) |
| `migrations/migrations.php` | Indexes, admin menu entries, menu consolidation |
| `views/admin/index.php` | Dashboard -- fleet overview, publish upgrade |
| `views/admin/node_detail.php` | Node detail -- tabbed page (overview/backups/database/updates/jobs) |
| `views/admin/node_add.php` | Add node -- the record a join request is approved against |
| `views/admin/targets.php` | Backup target CRUD |
| `views/admin/jobs.php` | Global job history |
| `views/admin/job_detail.php` | Single job output with live polling |
| `views/admin/domains.php` | Managed domain queue -- pending pushes, failures, the full ledger |
| `views/profile/domain.php` | The buyer's take-ownership flow (`/profile/server_manager/domain`) |
| `views/start.php` | Step 1 of a Managed site: sign in or create an account, side by side (`/server_manager/start`) |
| `views/profile/configure.php` | The buyer configures a Managed site and continues to payment (`/profile/server_manager/configure`) |
| `views/profile/index.php` | The buyer's sites: drafts, progress, the one-time password reveal, the taken-name alternate (`/profile/server_manager`) |
| `views/admin/nodes_edit.php` | Redirect stub (-> node_detail or node_add) |
| `views/admin/nodes.php` | Redirect stub (-> dashboard) |
| `views/admin/backups.php` | Redirect stub (-> dashboard or node_detail) |
| `views/admin/database.php` | Redirect stub (-> dashboard or node_detail) |
| `views/admin/updates.php` | Redirect stub (-> dashboard or node_detail) |

### Go Agent (`/home/user1/joinery-agent/`)

| File | Purpose |
|------|---------|
| `main.go` | Entry point, the agent's version, signal handling |
| `config.go` | Reads the site's config file and the environment |
| `identity.go`, `join.go`, `leave.go`, `move.go` | The node's key pair, and joining, leaving and changing its management node |
| `remote.go` | Asks the management node for work, runs one job at a time, posts the answer |
| `outbox.go` | Keeps an answer on disk until the management node has it |
| `approval.go` | Asks the node's own operator to approve a destructive job |
| `primitives/` | Every operation the agent can run, one file each, and the checks before it runs |
| `recipes/` | What the agent does on its own clock |
| `db.go` | Reads the site's own database and writes the agent's heartbeat |
| `bundle.go` | The signed scripts a machine with no site runs |
| `update.go` | Replaces the agent with a newer signed one |
| `Makefile` | build, test, release targets |
| `build_installer.sh` | Generates self-extracting installer |
| `install/joinery-agent.service` | systemd unit file |
| `config/joinery-agent.env.example` | Example configuration |
