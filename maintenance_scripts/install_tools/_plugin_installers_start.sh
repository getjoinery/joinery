#!/usr/bin/env bash
#
# _plugin_installers_start.sh - run the platform's host installers: core's
# first, then every active plugin's.
#
# Version: 2.85 - data_root_encrypt is no root request kind: a data root is encrypted with the install or never
# Version: 2.84 - a plugin's installer and remover run only from the copy the site's own release holds
#                 (verify_package.php --as-released): an earlier copy is signed too, with the faults it had.
#                 --check-package=PLUGIN answers that for whatever else starts a plugin's file as root
# Version: 2.83 - HOST_PLUGIN_INSTALLERS: the DNS server's update timer (specs/dns_servers_update_themselves.md WP3)
# Version: 2.82 - a site whose code the web user owns or can write to is no longer given back to its owner and
#                 then run as root: nothing of it runs, before a line of it is read, until a person has taken it back
#                 (--take-tree-back) and put the release's files in it. The folders above a site are held as root's.
#                 --check-tree answers the question for whatever else runs a file of a tree as root
# Version: 2.81 - a tick looks for a running upgrade in root's folder for the site as well as in uploads/
# Version: 2.80 - a run that is over gives the runner lock up itself (runner_lock_release): a program an installer
#                 left running held it for as long as it lived, and every later run waited out its ten minutes.
# Version: 2.79 - remove_theme joins the root request kinds: a deleted theme's files, removed once root has
#                 checked the row, the manifest and the site's settings (utils/root_request.php, ThemeRemoval).
# Version: 2.78 - a full run turns off the host part of a plugin that is off (switch_off_left_parts): an
#                 installer run already under way as the plugin was switched off put its part back, and
#                 nothing took it off again.
# Version: 2.77 - a permissions sweep that keeps failing is kept as a fact (permissions_failed) the site's admin
#                 notice reads; a quiet tick told only the log;
#                 the settings held on the interface the machine is reached by are held each tick too (_kernel_settings.sh)
# Version: 2.76 - a PHP-FPM version arriving or leaving converges on the next tick, not the daily run: a PHP that
#                 came back had no fence, no status listener and the packaged pool until then. A change waits
#                 for a package run under way to end: dpkg puts the program there before it sets the package up.
# Version: 2.75 - render_vhost.sh is a host installer too: a container host keeps its sites' proxy vhosts current.
# Version: 2.74 - an off carried out for a plugin leaves no converge stamp, so the next tick converges in full: the
#                 stamp named the plugin as on (the site saves its switch-off only after the answer), and a
#                 plugin back on within the minute kept its host part off until the daily run.
# Version: 2.73 - review of 2.72: a helper is killed ten seconds after its time is up (timeout -k); a request's
#                 kind is read under a clock, the file still being in the web user's folder; only a file
#                 with a request id's name counts as unseen; the listener and the editor's command take
#                 one word.
# Version: 2.72 - host_helper requests (specs/php_service_sandbox.md D3): a plugin's root helper asked for
#                 through the queue, since a PHP service that may not gain privileges has no sudo. The
#                 table of helpers and first words, and the pattern every word must match, are here. A
#                 tick carries the helper requests out first, before the hash and the converge, and every
#                 run looks at the queue again before it exits.
# Version: 2.71 - every --when-changed tick removes the temporary files PHP left in /tmp (php_temp_sweep): a
#                 request PHP ends before the page starts leaves its uploaded files there (CVE-2024-8928),
#                 and they stayed ten days, or for ever in a site container. Only a file a PHP-FPM pool's
#                 user owns, named as PHP names its own, an hour untouched and open in no process. It
#                 bounds how long /tmp stays full, not whether it can be filled
# Version: 2.70 - the dependency resolver is started with the runner lock closed (9>&-): a site script that
#                 goes on as the web server's user is never handed a descriptor on root's lock
#                 (specs/root_loads_no_plugin_class.md WP9)
# Version: 2.69 - publish_upgrade joins the root request kinds: a site managed elsewhere republishes the
#                 release it runs from its own Upgrades page (RootRequest::KINDS)
# Version: 2.68 - the refreshed copy a stale run execs into goes on under the runner lock (2.66 read its own
#                 descriptor 9 as a caller's and did nothing until the next tick)
# Version: 2.67 - every quiet tick holds the connection table (_kernel_settings.sh connection_table_hold):
#                 sized by memory, grown when 90% full, idle open connections forgotten after 6 hours
# Version: 2.66 - a run started from inside the lock's holder (a browser upgrade's installers, run by the
#                 converger's root request) exits at once saying so, instead of waiting out ten minutes it
#                 could never win
# Version: 2.65 - a full run of a site's installers (the upgrade's, run_plugin_installers, a container start)
#                 that came out clean records the converger's stamp and last run, so the next tick does
#                 not run every installer again; each installer is followed by a line saying how long it took;
#                 a converging tick records a failed permissions sweep instead of overwriting it (reviewer2 B6)
# Version: 2.64 - a quiet tick refreshes the certificate summary once it is 15 minutes old, and at once when a
#                 certificate is issued or renewed: a new site's notice said no certificate for up to a day
# Version: 2.63 - the --when-changed hash covers each site config's database user lines: a site given its own
#                 role (site_db_role.sh) converges within the minute, so root's peer sign-in follows at once
#                 rather than at the daily run (specs/postgres_superuser_peer_auth.md)
# Version: 2.62 - every tick runs _remove_refused_packages.sh before the declared packages: an extension the
#                 deployed code refuses (ImageMagick) comes off the machine (specs/imagemagick_package_removal.md WP2)
# Version: 2.61 - reconcile_composer leaves the root request kinds: a plugin ships its libraries in its own
#                 vendor/ (specs/plugin_own_vendor.md)
# Version: 2.60 - A tick puts vendor/ back when a composer prune stopped between its two renames:
#                 vendor/ missing and vendor.prune-old present is renamed back, outside the upgrade's lock
#                 (specs/email_provider_sdk_removal.md WP8)
# Version: 2.59 - the sandboxed-plugin runner's installer leaves CORE_INSTALLERS: nothing runs a sandboxed plugin's code on the box;
#                site_housekeeping.sh takes what it installed off the machine.
# Version: 2.58 - an installer that exits INSTALLER_REFUSED_EXIT (78) declined to install here: its
#                 record says refused, with its last line of output as the reason, and the converge
#                 is not marked installer-failed (a server too small for it is not a broken one)
# Version: 2.57 - the converger's old log and its rotations in the site's logs/ are removed on every run,
#                 a site migrated by 2.56 included (nothing writes them since 2.55)
# Version: 2.56 - root's state for a site lives in /var/lib/joinery/sites/SITENAME (the queue and its outcomes,
#                 transcripts, plugin installer records and logs, the stamp, last run and certificate summary),
#                 never in the site's cache/ or logs/, whose owner could rename root's folders aside and put a
#                 link under the name; the queue is the one web-writable place, sticky. Waiting requests are
#                 carried over on the first run; a container publishes host_converger.last into cache/ through
#                 noclobber and a rename for its host's observer; the carry-over runs once (a marker), the
#                 stale sweep reads running/ where it is, a request is checked again once it is root's, and
#                 the queue is cleared of anything that is not a request (specs/shell_command_audit.md D1,
#                 reviewer1 B1, B3, B4, B5, B10)
# Version: 2.55 - run_one_plugin_installer holds the plugin name to ^[a-z][a-z0-9_]{1,49}$ at every entry (the full
#                 run read it from a database row unchecked), and the upgrade hold reads uploads/.upgrade.lock
#                 only as a plain non-link file (specs/shell_command_audit.md A5, A7)
# Version: 2.54 - run_plugin_remover: a plugin uninstall whose manifest declares a host_remover is carried out
#                 here, in the request loop: the dispatcher's checks (--check), the remover through
#                 run_one_plugin_remover, then the files through the dispatcher (--remover-ran); a remover that
#                 left something keeps the directory and fails the request (specs/plugin_host_removal.md WP5)
# Version: 2.53 - --remove-site: every plugin's declared host_remover runs under the caller's lock before
#                 a site removal deletes the tree, through run_one_plugin_remover, the installer's four
#                 checks read the other way; the trust and signature definitions sit above the lock block
#                 so the mode reaches nothing that changes the host (specs/plugin_host_removal.md WP1)
# Version: 2.51 - install_unseal_daemon.sh joins CORE_INSTALLERS, after the parser jail's: every site gets its
#                 unseal daemon, supervised, at every root moment (specs/unseal_daemon.md WP3).
# Version: 2.50 - The agent runs wherever it is installed: the tick's hold no longer reads an
#                on/off marker, and the change hash no longer reads the agent_enabled setting.
# Version: 2.49 - A run that changed /etc/cron.d touches the folder in a later second before
#                it exits, so cron reloads it: cron sees a change only by whole-second mtime,
#                and a container's converger entry written in the second cron loaded was never
#                read (se1's sa ran no converge for four days, incident 10975).
# Version: 2.48 - The converge stamp covers who owns each script and its mode, which decide
#                whether it is trusted. A refused run wrote the stamp, so mending the
#                refused file changed nothing the stamp saw, and the refusal stood until
#                the daily run.
# Version: 2.47 - The record and transcript directories are root's (750 root:www-data), and every
#                file root writes there is created afresh, so a link the web user planted is
#                never followed; a failed request no longer hides the run's failed installer
#                (reviewer2 B1, B2).
# Version: 2.46 - Each plugin installer run leaves a record the Plugins page reads
#                (cache/plugin_installers/<plugin>.json, its output in
#                logs/plugin_installers/<plugin>.log), refusals included, and the
#                run_plugin_installer root request (the page's Run setup again) is
#                carried out here, copying this pass's run rather than repeating it
#                (plugin_installer_from_the_browser.md D1, D2).
# Version: 2.45 -A plugin switched off while a run works through the installers before its own is
#                skipped: the active list is read when the run begins, and an installer can take
#                minutes, so the one switched off in between was set up again after its
#                deactivate hook took it down (office_editor, 0.8.529 post-release check).
# Version: 2.44 - The quiet gate holds by the converger's tick, so a quiet site with none (a dormant copy
#                in a container: its first start is its first run, and the gate kept every installer
#                from it) has its converger's entry installed first, and nothing else. Without it the
#                copy's measures were asserted only at its start, and once its state was cleared at the
#                switch nothing converged it (no parser jail) until a restart (site_copy_final_test C9).
# Version: 2.43 - A declared package that a package run is upgrading (dpkg reads it "unpacked" for a
#           moment) is not missing: the every-minute tick read it as missing and ran apt-get update
#           mid-upgrade, and in a site container Ubuntu's docker-clean rule then deleted the upgrade's
#           downloaded packages (fleet_security_patching WP3, the lost .deb). A held package is present.
#           After installing one, the downloads are cleared.
# Version: 2.42 - Every --when-changed tick holds the agent running where its switch is on: an agent
#           stopped by hand, or a unit disabled and the machine rebooted, is started (and enabled)
#           within the minute instead of at the daily converge (agent restart audit H5).
# Version: 2.41 - A run that waited for the lock checks the site is still there before it writes
#                 anything: remove_account.sh holds the lock for a removal, and the run behind it
#                 wrote the site's cache back as a stray directory (B3).
# Version: 2.40 - A --when-changed tick with nothing to converge holds the pinned kernel settings: one the
#                running kernel no longer holds is written back within the minute, not at the next daily
#                housekeeping run (multi_tenant_host_hardening B37).
# Version: 2.39 - A --when-changed tick with nothing to converge runs site housekeeping alone once the
#                site's code check (config/code_check) is an hour old: on a host that refuses unsigned code
#                the check runs hourly, not only daily and after a change (multi_tenant_host_hardening WP7, D8).
# Version: 2.38 - Root request data_root_tpm2_off: the TPM2 chip no longer opens this server's data root (B43).
# Version: 2.37 - a container is one with /.dockerenv (Docker) or /run/.containerenv (the site container engine, specs/site_container_engine.md WP3).
# Version: 2.36 - A sandboxed plugin's manifest.json is part of what "changed" means (plugin_tiers.md WP7).
# Version: 2.35 - A site whose config/ is on the data root, found with the data root not mounted, runs the
#                 data root's tick before it waits: a plain data root that is only unmounted (an encrypt's
#                 start cut off) is mounted again by it, and the run goes on. The wait skipped the tick, so
#                 the site stayed down until someone started it by hand (B50).
# Version: 2.34 - The agent's on/off switch (agent_enabled) is part of what "changed" means: turned on from
#                 the site's Management Node page, the agent is installed and started at the next tick, not at
#                 the next release or the daily run (B24). host_swap.sh is a core and a host installer: swap
#                 is compressed memory, never the encrypted file a 1 GB machine locked up on (B32). A tick
#                 that refreshes the root copy of this runner runs the refreshed copy, so what a new release
#                 adds converges at once, not at the next daily run.
# Version: 2.33 - HOST_PLUGIN_INSTALLERS: a plugin's host installer a machine runs too, from the bundle, after
#                 the host installers: the mail gateway on a Docker host (specs/mail_apps_plugin.md § A4).
# Version: 2.32 - On a host that refuses unsigned code the publishing-box exemption never applies: every
#                 plugin's host installer waits on its signature (specs/host_restrictions.md D4).
# Version: 2.31 - Root requests data_root_encrypt, data_root_reseal and data_root_rekey (a self-hosted site's
#                 Backups page, specs/hosted_data_promise_disk_encryption.md WP4).
# Version: 2.30 - A site whose config/ is on a data root that is not mounted (an encrypted
#                 machine's, D9) is not "not initialised": said once a boot, as locked.
# Version: 2.29 - An encrypted data root waiting for its key is "data-root-locked", said once a
#                boot (specs/hosted_data_promise_disk_encryption.md D1b), not every minute.
# Version: 2.28 - The data root (specs/one_data_root.md WP1): on a host that declares one, nothing runs
#                while it is not mounted, in any mode, and the run's outcome says data-root-not-ready.
#                A root run keeps its units and grows it as it fills (joinery_data_root.sh tick).
# Version: 2.27 -A --when-changed tick does nothing while the site's upgrade holds uploads/.upgrade.lock:
#                the upgrade runs the installers itself once its tree is finished.
# Version: 2.26 - A host installer runs only out of a package that is also in the public release log
#                where the node requires it (verify_package.php's `unlogged`); the key writer it
#                calls also writes the statement and log keys and switches the requirement on
#                (release_transparency D5, D6).
# Version: 2.25 - The declared-package install waits up to five minutes for apt's lock instead of
#                failing at once while an upgrade or unattended-upgrades holds it.
# Version: 2.24 - A plugin's host installer runs when the plugin is switched on (plg_active = 1).
#                It read plg_status = 'active', and a running plugin whose status said
#                'stale' (absent from the upgrade source's manifest) never had its installer
#                converged: dev's Postfix missed every install_email.sh change.
# Version: 2.23 - The quiet gate fails closed: a quiet site whose tree lacks _site_state.sh runs
#                 nothing (review R1)
# Version: 2.22 - The quiet gate (specs/site_copy.md WP5): right after the lock, a quiet site's
#                 measures are asserted and nothing else runs; its leftovers are cleared once
#                 the state is gone. The converge record is declared ahead of it.
# Version: 2.21 - The root runner lock file is 0600, created that way and tightened if found wider:
#                 at 0644 any account could open it and hold the converger off (site_copy.md B28)
# Version: 2.20 - The re-ownership sets the mode before the owner (fix_permissions.sh 4.5): owner
#                  first left a tree file or config/*.php, between the two walks, owned by its new
#                  owner at a mode the pool could not read.
# Version: 2.19 - The release verification key is written by host_files_write_release_verify_keys
#                 in _host_files.sh, the definition _site_init.sh shares: a fresh site
#                 installs its plugin bundle before this runner first runs, and every
#                 bundle package was refused for want of the key (fleet spec B17).
# Version: 2.18 - site_housekeeping.sh joins CORE_INSTALLERS: the site's logrotate
#                 file and cron entry, written when absent (they were
#                 _site_init.sh's alone). --only-plugin=NAME runs one active
#                 plugin's declared host_installer and nothing else, through
#                 run_one_plugin_installer, the body the full run shares; a
#                 name that is not a plugin identifier, or --only-plugin beside
#                 --machine, --when-changed or --only, is refused with exit 2
#                 (specs/agent_recipes_and_vocabulary.md, run_installer).
# Version: 2.17 - --machine: the runner on a host with no site. The root is the
#                 agent's verified support bundle (/opt/joinery-agent/tree, or
#                 --site-root=), whose layout is a site root's; SITENAME is
#                 "host"; the set is HOST_INSTALLERS (host_housekeeping.sh and
#                 install_host_converger.sh, each called with --machine ROOT)
#                 and nothing a site has and a bundle does not runs: no
#                 ownership assertion, no permissions pass, no secrets, no
#                 release keys, no plugin installers, no certificate summary,
#                 no root-request queue. The --when-changed hash is the bundle
#                 stamp beside the tree; stamp and last live under
#                 /var/lib/joinery/host (root) or ROOT/cache (a fixture).
#                 --only= in this mode names a host installer only. The mode
#                 is never derived from where the copy lives: the caller says
#                 --machine, and the agent's host_converge word says it on a
#                 siteless machine (specs/agent_tier1_recipes.md item 6b).
# Version: 2.16 - A run that finds the lock held waits for it, bounded (flock -w,
#                 ten minutes), and only when the wait runs out says who holds
#                 it and exits 0. The timer's tick holds the lock for about a
#                 second every minute, so the immediate skip of 2.15 made an
#                 upgrade's installer run, or an agent's run_plugin_installers,
#                 that landed on a tick do nothing and exit 0 looking done
#                 (review R1, 2026-09-13). The wait is compiled;
#                 JOINERY_LOCK_WAIT_SECONDS shortens it for the gate and root
#                 ignores it as it ignores the other hooks.
# Version: 2.15 - One runner at a time, on every mode: the flock is taken at the
#                 top, before the ownership assertion, the entry-point refresh
#                 and the permissions sweep - before anything changes the host.
#                 A run that finds it held says who holds it (pid and start
#                 time, recorded in the lock file by the holder) and exits 0.
#                 The flock that sat inside run_root_requests is gone: the
#                 descriptor it took is already held by then. --only=NAME runs
#                 one core installer under the same lock and nothing else; a
#                 name outside CORE_INSTALLERS is refused with exit 2
#                 (specs/agent_tier1_recipes.md, the runner lock).
# Version: 2.14 - host_housekeeping.sh joins CORE_INSTALLERS: fail2ban configured
#                 and proven running, Apache logging the real client behind a
#                 known proxy, on every converge (B2); remove_plugin joins the
#                 kind list, the file half of a plugin uninstall (B1)
#                 (specs/post_release_fleet_defects.md).
# Version: 2.13 - Root ignores the test hooks (JOINERY_VERIFY_PACKAGE,
#                 JOINERY_VERIFY_KEYS, JOINERY_ACTIVE_PLUGINS) and logs that it
#                 did; only an unprivileged run - the gate - honours them
#                 (review round 2, R1).
# Version: 2.12 - A plugin's host_installer runs only out of a directory the
#                 release key signed (utils/verify_package.php says so), except
#                 on the publishing box, which trusts its own tree
#                 (specs/package_signing.md WP5). The kind list carries
#                 install_theme and install_package (WP3, WP4).
# Version: 2.11 - Writes config/release_verify_keys from the agent bundle's
#                 manifest on every tick, root:root 0644, appending a key the
#                 file lacks and never replacing one (specs/package_signing.md
#                 WP1). Root verifies every package against it before the
#                 package touches the tree.
# Version: 2.10 - When fix_permissions.sh fails, the log line carries the last
#                 lines of its stderr, not only the fact (review round 1, R4b).
# Version: 2.9 - Writes cache/certificates.json after the installers: every
#                lineage under /etc/letsencrypt/live (its names and dates,
#                the renewal conf's installer), whether certbot's timer is
#                active, and where the site's name and its www resolve. The
#                root-owned tree makes /etc/letsencrypt unreadable to the
#                pool, so this is how the admin notice and the health panel
#                learn that renewal has stopped before the site dies of it
#                (specs/implemented/tls_and_origin_trust.md WP11). Same mechanics as
#                host_converger.last: written on every run, world-readable.
# Version: 2.8 - The change hash names the templates as default_*.conf. The
#                earlier glob default_*vhost.conf matched only the proxy
#                template, so an edit to default_virtualhost.conf never
#                converged a box until something else changed.
# Version: 2.7 - The change hash covers every script in install_tools and the
#                vhost templates (incl. vhost_history/), not only install_*.sh:
#                a renderer or trust-helper change converged only at the daily
#                floor before.
#          2.6 - Runs fix_permissions.sh on a converging run. Nothing else did,
#                so on a self-hosted box that upgraded from the browser the
#                ownership model never actually arrived: the data set kept its
#                old modes and config/tree_owner was never written. The mode is
#                derived from who owns public_html AFTER the assertion, so a
#                developer box stays the developer's.
#          2.5 - Refreshes the root timer's out-of-tree entry point itself. The
#                installer used to, and the installer is found through the site,
#                so a stale copy could not reach the thing that would replace it
#                - it stayed stale for good. Only ever from a source file that
#                passes the same trust check the installers get.
#          2.4 - Resolves the installers and helpers it runs from the SITE's
#                maintenance_scripts, not from its own directory. The converger's
#                timer runs a root-owned copy of this script outside the tree
#                (install_host_converger.sh 1.1), where SCRIPT_DIR is
#                /usr/local/sbin - so every sibling tool resolved against it was
#                missing, and a converging run silently did nothing but say so
#                once about the secrets helper.
#          2.3 - Mints the per-site secrets that live in config/ (secret_box_key,
#                the backup key, the backup ledger directory) when they are
#                absent. They were minted on first use inside a web request, and
#                config/ is no longer the pool's to write.
#          2.2 - The record is trusted only when root owns it (it is written
#                root:root and by nothing else, so any other owner is a forgery),
#                and the assertion gives config/ the recorded owner rather than
#                root, which is what fix_permissions.sh gives it - the two used
#                to take that directory off each other on a developer box.
#          2.1 - The tree owner is read from {site}/config/tree_owner rather
#                than assumed to be root. The assertion fires precisely when
#                public_html is owned by www-data, which is the one state in
#                which the tree cannot say who should own it — so 2.0 assumed
#                root and took a developer checkout to root the first time it
#                ran. fix_permissions.sh records the answer; this reads it, and
#                refuses a record it cannot attribute to root or to the owner it
#                names, a name that is not an account here, or www-data (which
#                would turn the assertion into a no-op, exactly what a forged
#                record would want). Any refusal falls back to root.
#          2.0 - The read-only tree (specs/read_only_tree.md, S10). Two things
#                happen before any installer runs, in this order:
#                  1. The ownership assertion. Where public_html is still owned
#                     by www-data - a container whose start command predates the
#                     new image, a box mid-upgrade - the executable set is
#                     re-owned to root here, inline, before anything is
#                     executed out of it.
#                  2. The refusal. An installer that is not owned by the tree
#                     owner, or that any account but its owner can write, is not
#                     run. Every one of these scripts runs AS ROOT, and they live
#                     in maintenance_scripts/ and plugins/ - so before this, a
#                     process running as the web user could put ten lines in
#                     one of them and be root at the next tick.
#          1.5 - The host converger (specs/host_converger.md): --when-changed runs
#                the installers only when the deployed release, the runner or
#                the set of installers changed since the stamp in cache/, or
#                once a day; every run records cache/host_converger.last for
#                the admin notice. --site-root=DIR names the site for a test.
#                install_host_converger.sh is the third core installer.
#          1.4 - The parser jail's installer is the second core installer: the
#                launcher belongs on every Joinery instance, and this is the one
#                root moment a node has (specs/parser_jail.md).
#          1.3 - Derives its own site root and reads its own database
#                credentials. It did neither, and under the run_plugin_installers
#                primitive - which passes no argument and inherits no environment -
#                each gap alone produced a clean-looking exit 0: with no SITENAME
#                it skipped outright, and with no PGPASSWORD in the environment the
#                plugin query failed and its empty output was indistinguishable
#                from a site that simply has no active plugins. The site root is
#                two levels above this file, and the credentials are in the site
#                config, read the way install_agent.sh already reads it. SITENAME
#                stays an optional argument, so the Dockerfile CMD, install.sh and
#                upgrade.php callers are unchanged.
#          1.2 - Runs core's own host installers before the plugin loop. The
#                joinery-agent is the first of them: it belongs on every
#                Joinery instance, so gating it on a plugin being active meant
#                it never reached a managed node at all — only management nodes,
#                where server_manager happens to be turned on. What the agent
#                runs on every machine it is installed on (specs/agent_on_node_architecture.md).
#                1.1 - Also installs declared PHP extensions when running as root.
#                A plugin uploaded/installed AFTER the site image was built can
#                declare requires.extensions the image never resolved; without
#                this step its only install moment would be the next code
#                upgrade. Container start is a root moment that precedes
#                apache, so newly installed extensions are picked up.
#                1.0 - Generalized from _mail_stack_start.sh (spec
#                plugin_dependency_installation). Any plugin may declare a
#                `host_installer` path in its plugin.json; this script runs
#                each active plugin's installer at the root moments that have
#                no systemd: container start (Dockerfile CMD), site build
#                (install.sh), and node upgrade (upgrade.php).
#
# Contract for host_installer scripts (see docs/plugin_developer_guide.md):
# idempotent (this runs on EVERY container start), root, non-interactive,
# exit 0 when not-applicable.
#
# It is deliberately fail-safe - plugin absent, plugin inactive, database
# unreachable, or an installer failure all exit 0, so a broken installer can
# never block the container from starting.
#
# Usage:  _plugin_installers_start.sh [--when-changed | --only=INSTALLER | --only-plugin=PLUGIN | --remove-site] [--site-root=DIR] [SITENAME] [SITE_ROOT]
#         All optional. SITENAME names a site OTHER than the one this copy
#         of the script was delivered in; with no argument the script works on
#         its own site. Nothing is required in the environment - the database
#         credentials are read from the site config, not inherited.
#         --when-changed is the host converger's mode: run nothing unless the
#         stamp says something changed (or is a day old). --site-root=DIR is
#         the explicit site, for a gate that runs this against a temp tree.
#         --only=INSTALLER runs that one core installer (a name from
#         CORE_INSTALLERS) under the runner lock and after the ownership
#         assertion, and nothing else: no stamp, no last-run record, no PHP
#         extensions, no plugin installers, no root requests. A name outside
#         the list is a caller error, refused with exit 2 before the lock is
#         taken; an installer that fails still exits 0, as in a full run.
#         --remove-site runs every plugin's declared host_remover (every
#         plugin on disk, whatever its row says) under the CALLER's runner
#         lock, which must already be held on descriptor 9, and nothing else:
#         remove_account.sh's call before it deletes the tree. Exit 0 when
#         every remover finished, 1 when one left machine state behind (said
#         per plugin), 2 when refused before anything ran.
#
# One runner at a time. Whatever the mode, the run holds a kernel flock from
# before its first change to the host until it exits. A run that finds the
# lock held waits for it - ten minutes at most, long enough for the run ahead
# of it to finish - and then does its own work; only when the wait runs out
# does it print who holds the lock and exit 0 having changed nothing. Two
# cron ticks inside one upgrade, the timer and an agent's --only, an
# operator's sudo beside either: they run one after the other, and a holder
# that outlives the wait is named.

set -u

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Core's own installers, run before any plugin's and unconditionally: nothing
# about them is a plugin's business. Each is idempotent and decides for itself
# whether it applies here, the same contract plugin installers work under.
# This list is also the whole of what --only may name.
# The exit code a plugin's host installer uses to say it declined to install
# on this machine, with the reason as its last line of output (sysexits'
# EX_CONFIG). Recorded as refused, never as failed.
INSTALLER_REFUSED_EXIT=78

CORE_INSTALLERS="install_agent.sh install_parser_jail.sh install_unseal_daemon.sh install_host_converger.sh render_vhost.sh host_housekeeping.sh host_swap.sh site_housekeeping.sh"

# The host's own installers: what a machine with no site converges to. A
# subset of CORE_INSTALLERS by construction (each is also a site's), and the
# whole of what --only may name under --machine. The agent's bundle carries
# exactly these four plus what they read. render_vhost.sh renders the proxy
# vhosts of the machine's container sites there.
HOST_INSTALLERS="host_housekeeping.sh host_swap.sh render_vhost.sh install_host_converger.sh"

# A plugin's host installer that a machine with no site runs too, from the
# bundle (plugin/path under public_html/plugins), after the host installers.
# Only for a plugin with a part such a machine runs: the mail gateway, which a
# Docker host runs for every site in a container (specs/mail_apps_plugin.md
# § A4), and the timer that keeps a DNS server's programs current
# (specs/dns_servers_update_themselves.md WP3). Each is told --machine ROOT and
# decides for itself whether this machine is one it serves. The bundle carries
# each.
HOST_PLUGIN_INSTALLERS="mail_apps/provisioning/install_mail_gateway.sh dns_filtering/provisioning/install_dns_server.sh"

# Where a siteless machine's tree is: the support bundle the agent verified
# and unpacked (bundle.go bundleRootDefault). --site-root= overrides it for a
# fixture; nothing else does.
MACHINE_ROOT_DEFAULT="/opt/joinery-agent/tree"

WHEN_CHANGED=0
ONLY_GIVEN=0
ONLY_INSTALLER=""
ONLY_PLUGIN_GIVEN=0
ONLY_PLUGIN=""
EXPLICIT_ROOT=""
MACHINE=0
REMOVE_SITE=0
TAKE_BACK=0
CHECK_TREE=0
CHECK_PACKAGE_GIVEN=0
CHECK_PACKAGE=""
POSITIONAL=()
# As called, for a run that hands itself to a refreshed copy of this runner.
CALLED_WITH=("$@")
for arg in "$@"; do
    case "${arg}" in
        --when-changed) WHEN_CHANGED=1 ;;
        --only=*)       ONLY_GIVEN=1; ONLY_INSTALLER="${arg#--only=}" ;;
        --only-plugin=*) ONLY_PLUGIN_GIVEN=1; ONLY_PLUGIN="${arg#--only-plugin=}" ;;
        --site-root=*)  EXPLICIT_ROOT="${arg#--site-root=}" ;;
        --machine)      MACHINE=1 ;;
        --remove-site)  REMOVE_SITE=1 ;;
        --take-tree-back) TAKE_BACK=1 ;;
        --check-tree)   CHECK_TREE=1 ;;
        --check-package=*) CHECK_PACKAGE_GIVEN=1; CHECK_PACKAGE="${arg#--check-package=}" ;;
        *)              POSITIONAL+=("${arg}") ;;
    esac
done
set -- "${POSITIONAL[@]+"${POSITIONAL[@]}"}"

# A machine has no site to name: a positional argument under --machine is a
# caller that has confused the two modes, refused before anything is touched.
if [[ "${MACHINE}" == "1" && "${#POSITIONAL[@]}" -gt 0 ]]; then
    echo "host installers: --machine takes no site name (got '${POSITIONAL[0]}') - refused" >&2
    exit 2
fi

# A caller error is not an installer failure. The fail-safe exit 0 below exists
# so a broken installer cannot block a container from starting; --only never
# runs at container start, and a name that is not a core installer is refused
# here, before the lock, before anything is touched, with a code the caller
# can tell apart from "ran and failed".
if [[ "${ONLY_GIVEN}" == "1" ]]; then
    ONLY_SET="${CORE_INSTALLERS}"
    ONLY_SET_NAME="a core installer"
    if [[ "${MACHINE}" == "1" ]]; then
        ONLY_SET="${HOST_INSTALLERS}"
        ONLY_SET_NAME="a host installer"
    fi
    case " ${ONLY_SET} " in
        *" ${ONLY_INSTALLER} "*) : ;;
        *)
            echo "host installers: --only=${ONLY_INSTALLER} is not ${ONLY_SET_NAME} (one of: ${ONLY_SET}) - refused" >&2
            exit 2
            ;;
    esac
    if [[ "${WHEN_CHANGED}" == "1" ]]; then
        echo "host installers: --only and --when-changed are different modes - refused" >&2
        exit 2
    fi
fi

# --only-plugin=NAME: one active plugin's declared host_installer, and nothing
# else (the agent's run_installer plugin:NAME). A plugin identifier, never a
# path; the installer is resolved through the plugin's own plugin.json and
# passes every check a full run applies. A machine has no plugins.
if [[ "${ONLY_PLUGIN_GIVEN}" == "1" ]]; then
    if [[ ! "${ONLY_PLUGIN}" =~ ^[a-z][a-z0-9_]{1,49}$ ]]; then
        echo "host installers: --only-plugin=${ONLY_PLUGIN:0:64} is not a plugin name - refused" >&2
        exit 2
    fi
    if [[ "${MACHINE}" == "1" || "${WHEN_CHANGED}" == "1" || "${ONLY_GIVEN}" == "1" ]]; then
        echo "host installers: --only-plugin runs alone, on a site - refused" >&2
        exit 2
    fi
fi

# --remove-site SITENAME [SITE_ROOT]: every plugin's declared host_remover and
# nothing else, under the caller's lock (the mode itself is below, with what it
# needs). A mode of its own; beside any other it is refused.
if [[ "${REMOVE_SITE}" == "1" ]]; then
    if [[ "${MACHINE}" == "1" || "${WHEN_CHANGED}" == "1" || "${ONLY_GIVEN}" == "1" || "${ONLY_PLUGIN_GIVEN}" == "1" ]]; then
        echo "host installers: --remove-site runs alone, on a site - refused" >&2
        exit 2
    fi
fi

# --take-tree-back SITENAME: a person's step, never a program's (tree_refusal
# below). A mode of its own; beside any other it is refused.
if [[ "${TAKE_BACK}" == "1" ]]; then
    if [[ "${MACHINE}" == "1" || "${WHEN_CHANGED}" == "1" || "${ONLY_GIVEN}" == "1" || "${ONLY_PLUGIN_GIVEN}" == "1" || "${REMOVE_SITE}" == "1" || -z "${1:-}" ]]; then
        echo "host installers: --take-tree-back runs alone, on the site it is given - refused" >&2
        exit 2
    fi
fi

# --check-tree SITENAME [SITE_ROOT]: may root run this site's code? Exit 0 when
# it may; 1 when not, with the reason. It changes nothing and takes no lock. The
# question is asked of root's copy of this script by whatever else is about to
# run a file of the tree as root: a container's start, the timers that point
# into the tree (_tree_trust.sh, joinery_tree_condition), the agent, upgrade.php.
if [[ "${CHECK_TREE}" == "1" ]]; then
    if [[ "${TAKE_BACK}" == "1" || "${MACHINE}" == "1" || "${WHEN_CHANGED}" == "1" || "${ONLY_GIVEN}" == "1" || "${ONLY_PLUGIN_GIVEN}" == "1" || "${REMOVE_SITE}" == "1" || -z "${1:-}" ]]; then
        echo "host installers: --check-tree runs alone, on the site it is given - refused" >&2
        exit 2
    fi
fi

# --check-package=PLUGIN SITENAME [SITE_ROOT]: may root start a file of this
# plugin? --check-tree's question first, then plugin_package_verified's. The
# answer is --check-tree's, and so is who asks: the package fix runner's unit,
# and the agent before it runs a plugin's script as root.
if [[ "${CHECK_PACKAGE_GIVEN}" == "1" ]]; then
    if [[ "${CHECK_TREE}" == "1" || "${TAKE_BACK}" == "1" || "${MACHINE}" == "1" || "${WHEN_CHANGED}" == "1" || "${ONLY_GIVEN}" == "1" || "${ONLY_PLUGIN_GIVEN}" == "1" || "${REMOVE_SITE}" == "1" || -z "${1:-}" ]]; then
        echo "host installers: --check-package runs alone, on the site it is given - refused" >&2
        exit 2
    fi
    if [[ ! "${CHECK_PACKAGE}" =~ ^[a-z][a-z0-9_]{1,49}$ ]]; then
        echo "host installers: --check-package=${CHECK_PACKAGE:0:64} is not a plugin name - refused" >&2
        exit 2
    fi
fi

# Where this file LIVES is the site it belongs to: it ships inside the tree, at
# {site root}/maintenance_scripts/install_tools/. Deriving the root instead of
# being told it is what lets the script run with no arguments at all - which is
# how the run_plugin_installers primitive invokes it - and it retires the
# hardcoded /var/www/html, which is wrong on any node installed elsewhere.
DERIVED_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
# ...unless this copy does not ship inside a tree at all. The converger's timer
# runs a root-owned copy from /usr/local/sbin, and two levels above that is
# /usr, which is not a site however confidently the arithmetic says so. The unit
# always passes the site explicitly, so this only guards a bare hand-run.
[[ -d "${DERIVED_ROOT}/public_html" ]] || DERIVED_ROOT=""

# An explicit SITENAME keeps its historical meaning wherever that meaning still
# resolves, so no existing invocation changes on a standard box. It matters that
# the argument wins there: install.sh runs this from the SOURCE tree it is
# installing FROM, which can carry the same basename as the site it is building,
# and deriving would then converge the installers on the build directory instead
# of the installed site. The derived root is for the two cases the convention
# does not cover - no argument at all (how the run_plugin_installers primitive
# invokes it), and a node installed somewhere other than /var/www/html.
SITENAME="${1:-}"
if [[ "${MACHINE}" == "1" ]]; then
    # No site anywhere: the root is the bundle, and the name is the fact.
    SITE_ROOT="${EXPLICIT_ROOT:-${MACHINE_ROOT_DEFAULT}}"
    if [[ ! -d "${SITE_ROOT}/maintenance_scripts/install_tools" ]]; then
        echo "host installers: no bundle at ${SITE_ROOT} (no maintenance_scripts/install_tools) - skipping" >&2
        exit 0
    fi
elif [[ -n "${EXPLICIT_ROOT}" ]]; then
    SITE_ROOT="${EXPLICIT_ROOT}"
elif [[ -n "${2:-}" && -d "${2}" ]]; then
    # The resolved root, from a caller that already knows it (the converger's
    # unit, install.sh on an off-convention site).
    SITE_ROOT="${2}"
elif [[ -z "${SITENAME}" && -n "${DERIVED_ROOT}" ]]; then
    SITE_ROOT="${DERIVED_ROOT}"
elif [[ -z "${SITENAME}" ]]; then
    echo "plugin installers: no site named and this copy does not ship inside one - skipping" >&2
    exit 0
elif [[ -d "/var/www/html/${SITENAME}" ]]; then
    SITE_ROOT="/var/www/html/${SITENAME}"
elif [[ -n "${DERIVED_ROOT}" && "$(basename "${DERIVED_ROOT}")" == "${SITENAME}" ]]; then
    # The named site is the tree this copy ships in, installed off the
    # convention. Answering "site not initialised" here would be a lie about a
    # site that is sitting around this very script.
    SITE_ROOT="${DERIVED_ROOT}"
else
    # Nothing to work with but the convention. Keep the old answer, and with it
    # the old, legible "site not initialised yet" skip.
    SITE_ROOT="/var/www/html/${SITENAME}"
fi
SITENAME="$(basename "${SITE_ROOT}")"
[[ "${MACHINE}" == "1" ]] && SITENAME="host"

PUBLIC_HTML="${SITE_ROOT}/public_html"
CONFIG_FILE="${SITE_ROOT}/config/Globalvars_site.php"

# --- The converge record ------------------------------------------------------
# Where root keeps what it writes for a site: the request queue and its
# outcomes, the transcripts, the plugin installer records and logs, the
# converge stamp, the record of the last run and the certificate summary.
#
# Root's own directory, /var/lib/joinery/sites/SITENAME, never the site's
# cache/ or logs/. Those belong to the web user, and the owner of a directory
# can rename any entry in it: a root-owned folder there could be moved aside
# and a link put under its name, and root's next mkdir, chown or write would
# follow the link (specs/shell_command_audit.md D1). Here every parent is
# root's, so a name root uses is one only root can change. The web user needs
# exactly one place to write, the queue itself: a root-owned directory that
# holds nothing of root's (a request's outcomes live beside it, not in it), so
# there is no entry there for the web user to rename aside. The pool reads
# the rest through group www-data.
#
# A machine with no site keeps its stamp under /var/lib/joinery/host as before.
# A fixture (a run that is not root, the tests) keeps everything under
# ROOT/cache and ROOT/logs, where a scratch site can hold it. The PHP side
# (includes/RootState.php) reads the same rule: the site directory when it
# exists, the fixture layout otherwise.
SITE_STATE_DIR=""
if [[ "$(id -u)" == "0" && "${MACHINE}" == "0" ]]; then
    SITE_STATE_DIR="/var/lib/joinery/sites/${SITENAME}"
fi
if [[ -n "${SITE_STATE_DIR}" ]]; then
    STATE_DIR="${SITE_STATE_DIR}"
    QUEUE_DIR="${SITE_STATE_DIR}/root_requests"
    OUTCOME_DIR="${SITE_STATE_DIR}/root_request_outcomes"
    REQUEST_LOG_DIR="${SITE_STATE_DIR}/root_request_logs"
    PLUGIN_RECORD_DIR="${SITE_STATE_DIR}/plugin_installers"
    PLUGIN_LOG_DIR="${SITE_STATE_DIR}/plugin_installer_logs"
    CERT_SUMMARY_FILE="${SITE_STATE_DIR}/certificates.json"
elif [[ "${MACHINE}" == "1" && "$(id -u)" == "0" ]]; then
    STATE_DIR="/var/lib/joinery/host"
    QUEUE_DIR=""; OUTCOME_DIR=""; REQUEST_LOG_DIR=""; PLUGIN_RECORD_DIR=""; PLUGIN_LOG_DIR=""; CERT_SUMMARY_FILE=""
else
    STATE_DIR="${SITE_ROOT}/cache"
    QUEUE_DIR="${SITE_ROOT}/cache/root_requests"
    OUTCOME_DIR="${SITE_ROOT}/cache/root_requests"
    REQUEST_LOG_DIR="${SITE_ROOT}/logs/root_requests"
    PLUGIN_RECORD_DIR="${SITE_ROOT}/cache/plugin_installers"
    PLUGIN_LOG_DIR="${SITE_ROOT}/logs/plugin_installers"
    CERT_SUMMARY_FILE="${SITE_ROOT}/cache/certificates.json"
fi
STAMP_FILE="${STATE_DIR}/host_converger.stamp"
LAST_FILE="${STATE_DIR}/host_converger.last"
PERMISSIONS_FAILED_FILE="${STATE_DIR}/permissions_failed"
TREE_HOLD_FILE="${STATE_DIR}/tree_taken_back"

# A site in a container is watched from its host through the cache volume
# (sysadmin_tools/site_converger.sh reads host_converger.last there). Root
# publishes a copy of a state file into the site's cache for that reader,
# through a fresh file mktemp made (O_EXCL, a random name nothing can have
# planted) and a rename over the name, which replaces a planted link rather
# than following it. The temp file is made with noclobber, whose open is
# O_CREAT|O_EXCL: a name already there, a link included, refuses the write,
# so a watcher that sees the name appear cannot swap it under root (a mktemp
# name was visible to inotify the instant it was made, and the write came
# after). Its mode comes from the umask; nothing is chmod'd by path. Only in a
# container; on a host the pool reads root's directory directly.
publish_state_copy() {  # SRC NAME
    [[ -n "${SITE_STATE_DIR}" && -f "$1" ]] || return 0
    [[ -f /.dockerenv || -f /run/.containerenv ]] || return 0
    local dir="${SITE_ROOT}/cache" tmp
    [[ -d "${dir}" && ! -L "${dir}" ]] || return 0
    tmp="${dir}/.${2}.${RANDOM}${RANDOM}.$$"
    ( umask 022; set -C; cat "$1" > "${tmp}" ) 2>/dev/null || return 0
    mv -f -T "${tmp}" "${dir}/${2}" 2>/dev/null || rm -f -- "${tmp}"
}
record_last() {
    mkdir -p "${STATE_DIR}" 2>/dev/null || true
    printf '%s %s\n' "$(date -u +%s)" "$1" > "${LAST_FILE}.tmp" 2>/dev/null && chmod 644 "${LAST_FILE}.tmp" 2>/dev/null && mv -f "${LAST_FILE}.tmp" "${LAST_FILE}" 2>/dev/null || true
    publish_state_copy "${LAST_FILE}" host_converger.last
}

# While the tree cannot be held as its owner's (tree_refusal,
# apply_tree_permissions), PERMISSIONS_FAILED_FILE holds when that began (unix
# seconds): a quiet tick records no outcome of its own, so without it only the
# log would know that the web user may be able to write the site's code. The
# admin notice and the site's health check read it (HostConvergerNotice).
permissions_failed() {
    CONVERGE_OUTCOME="permissions-failed"
    [[ -f "${PERMISSIONS_FAILED_FILE}" ]] && return 0
    ( umask 022; date -u +%s > "${PERMISSIONS_FAILED_FILE}.tmp" ) 2>/dev/null \
        && mv -f -T "${PERMISSIONS_FAILED_FILE}.tmp" "${PERMISSIONS_FAILED_FILE}" 2>/dev/null || true
}

# --- Whose the tree is, before a line of it is read ----------------------------
# Everything below reads the tree or runs it, as root. A tree the web user owns,
# or can write to, holds whatever the web user put in it, and nothing here can
# say what that is. So this run, and every one after it, runs nothing of it and
# says so. It is never given back to its owner by a run of this script: the next
# line would then run it as root.
#
# Looked at: the site root and the folders above it, the config PHP includes,
# and every entry of the code (0.05 s for 14,000). One folder of it is enough:
# the permission sweep would make what the web user put there root's, and the
# next run would run it. A group that may write is refused too, unless it is
# root's or the owner's own.
# This is written here, not in a file of the tree, so it holds whichever copy of
# this script was started.
#
# The way back is a person's: --take-tree-back, from root's copy of this script,
# gives the files back to root and leaves TREE_HOLD_FILE, under which still
# nothing runs. The person puts the release's own files in place and removes
# the hold (docs/deploy_and_upgrade.md, "A site whose code the web server could
# write"). A machine's bundle is the agent's, unpacked as root.
# (JOINERY_WEB_USER names a fixture's web user, when not root.)
WEB_USER="www-data"
[[ "$(id -u)" != "0" && -n "${JOINERY_WEB_USER:-}" ]] && WEB_USER="${JOINERY_WEB_USER}"
# As numbers: find reads a name nobody has as an error, and would find nothing.
WEB_UID="$(id -u "${WEB_USER}" 2>/dev/null)" || WEB_UID=33
WEB_GID="$(id -g "${WEB_USER}" 2>/dev/null)" || WEB_GID=33

# The folders the site's code is in.
EXEC_ROOTS=()
for _d in public_html maintenance_scripts vendor; do
    [[ -d "${SITE_ROOT}/${_d}" ]] && EXEC_ROOTS+=("${SITE_ROOT}/${_d}")
done

# The folders above the site root, the outermost first, as the site is named
# and as it is reached.
folders_above() {
    local d
    for d in "${SITE_ROOT}" "$(realpath -- "${SITE_ROOT}")"; do
        while [[ "${d}" == /*/* ]]; do
            d="${d%/*}"
            printf '%s\n' "${d}"
        done
    done | sort -u
}

# Whoever owns a folder above the site, or can write to it, can put another
# folder in the site's place at any time. Those folders hold no code, so root
# takes them back by itself, the outermost first: under a folder that is root's
# already, no name can be swapped.
hold_folders_above() {
    [[ "$(id -u)" == "0" ]] || return 0
    local d
    local -a above=()
    mapfile -t above < <(folders_above)
    (( ${#above[@]} )) || return 0
    while IFS= read -r d; do
        chown -h root:root "${d}" && chmod go-w "${d}" \
            && echo "permissions: ${d} was the web user's to change, and with it the site's whole folder; it is root's"
    done < <(find -P "${above[@]}" -maxdepth 0 -type d \( -user "${WEB_UID}" -o -group "${WEB_GID}" -perm /020 -o -perm /002 ! -perm -1000 \) 2>/dev/null)
}

# The first entry find's tests pick, or nothing. A look that did not finish says
# nothing about the tree, so it is made once more (a folder an upgrade is putting
# in place is gone for a moment), and then it is an answer of its own.
tree_look() {
    local found why try
    for try in 1 2; do
        found="$(find "$@" -print -quit 2>/dev/null)" && { printf '%s' "${found}"; return 0; }
        [[ -z "${found}" ]] || { printf '%s' "${found}"; return 0; }
        [[ "${try}" == 2 ]] || sleep 1
    done
    why="$(find "$@" -print -quit 2>&1 >/dev/null | head -1 | tr -d '\000-\037' | cut -c1-200)"
    printf '%s' "${why:-find did not finish}"
    return 1
}

# Prints why nothing of the tree may run; nothing when it may.
TREE_UNREAD="its code could not be looked at"
tree_refusal() {
    local -a look=() write=()
    local d group found
    [[ "${MACHINE}" == "0" && -d "${SITE_ROOT}" ]] || return 0
    if [[ -e "${TREE_HOLD_FILE}" ]]; then
        echo "its code was taken back from the web server's account, and ${TREE_HOLD_FILE} says nobody has put the release's own files in it yet"
        return 0
    fi
    mapfile -t look < <(folders_above)
    look+=("${SITE_ROOT}" "${EXEC_ROOTS[@]}")
    for d in "${SITE_ROOT}/config" "${CONFIG_FILE}"; do
        [[ -e "${d}" ]] && look+=("${d}")
    done
    group="$(id -gn "$(stat -L -c %U "${PUBLIC_HTML}" 2>/dev/null)" 2>/dev/null)" || group="root"
    write=(-perm /002 ! -perm -1000 -o -perm /020 ! -group root ! -group "${group}")
    found="$(tree_look -H "${look[@]}" -maxdepth 0 \( -user "${WEB_UID}" -o "${write[@]}" \))" \
        || { echo "${TREE_UNREAD} (${found})"; return 0; }
    [[ -n "${found}" || ${#EXEC_ROOTS[@]} == 0 ]] || found="$(tree_look -H "${EXEC_ROOTS[@]}" -mindepth 1 -ignore_readdir_race \
        \( -user "${WEB_UID}" -o ! -type l \( "${write[@]}" \) \))" || { echo "${TREE_UNREAD} (${found})"; return 0; }
    [[ -n "${found}" ]] || return 0
    echo "the web server's account can change its code: ${found} is $(stat -L -c '%U:%G mode %a' "${found}" 2>/dev/null)"
}

# Give the site's code to root, for a person who then puts the release's files
# in it. The hold is there before the first change, so no run finds a tree that
# is root's and starts it. From the top down, each folder's owner and mode before
# its contents are listed: under a folder that is root's nothing can be swapped
# for a link. A link of the web user's is nothing a release ships and is removed.
take_tree_back() {
    local d left
    if [[ "$(id -u)" != "0" ]]; then
        echo "permissions: --take-tree-back changes who owns ${SITE_ROOT}: run it as root" >&2
        return 2
    fi
    if [[ "$(realpath -- "${BASH_SOURCE[0]}")" == "$(realpath -- "${SITE_ROOT}")"/* ]]; then
        echo "permissions: this copy of the script is one of the files in question - run root's own: sudo /usr/local/sbin/joinery-host-converger --take-tree-back ${SITENAME}" >&2
        return 2
    fi
    if [[ ! -d "${PUBLIC_HTML}" ]]; then
        echo "permissions: there is no site at ${SITE_ROOT}" >&2
        return 2
    fi
    install -d -m 755 -o root -g root "${STATE_DIR}" && date -u +%s > "${TREE_HOLD_FILE}" || return 1
    hold_folders_above
    chown -h root:root "${SITE_ROOT}" && chmod 755 "${SITE_ROOT}" || return 1
    find -P "${SITE_ROOT}" -mindepth 1 -maxdepth 1 -type f -exec chown -h root:root {} + -exec chmod 644 {} +
    for d in "${EXEC_ROOTS[@]}"; do
        [[ ! -L "${d}" ]] || continue
        find -P "${d}" -type d -exec chown -h root:root {} \; -exec chmod 755 {} \;
        find -P "${d}" -type l -user "${WEB_UID}" -printf 'permissions: removed the link %p, which was the web user'"'"'s\n' -delete
        find -P "${d}" -type f -exec chown -h root:root {} + -exec chmod 644 {} +
        find -P "${d}" -type f -name '*.sh' -exec chmod 755 {} +
    done
    d="${SITE_ROOT}/config"
    if [[ -d "${d}" && ! -L "${d}" ]]; then
        chown -h root:www-data "${d}" && chmod 750 "${d}"
        find -P "${d}" -maxdepth 1 -type f -name '*.php' ! -name db_admin.php -exec chown -h root:www-data {} + -exec chmod 640 {} +
    fi
    left="$(find -P "${EXEC_ROOTS[@]}" \( -user "${WEB_UID}" -o ! -type l -perm /022 \) -print -quit 2>/dev/null)"
    if [[ -n "${left}" ]]; then
        echo "permissions: ${left} is still the web user's to change - nothing of ${SITENAME} runs as root until it is not" >&2
        return 1
    fi
    echo "permissions: the code of ${SITENAME} is root's again, and still nothing of it runs as root: what is in it may be what the web user put there."
    echo "permissions: put the release's own files in place (docs/deploy_and_upgrade.md, 'A site whose code the web server could write'), then remove ${TREE_HOLD_FILE}"
}

if [[ "${TAKE_BACK}" == "1" ]]; then
    take_tree_back
    exit $?
fi
# The two questions change nothing. --check-package goes on from here to where
# the package is asked about.
[[ "${CHECK_TREE}${CHECK_PACKAGE_GIVEN}" != "00" ]] || hold_folders_above
TREE_REFUSAL="$(tree_refusal)"
if [[ "${CHECK_TREE}${CHECK_PACKAGE_GIVEN}" != "00" ]]; then
    if [[ -n "${TREE_REFUSAL}" ]]; then
        echo "${SITENAME}: ${TREE_REFUSAL}"
        exit 1
    fi
    [[ "${CHECK_PACKAGE_GIVEN}" == "1" ]] || exit 0
fi
if [[ -n "${TREE_REFUSAL}" ]]; then
    # No stamp: the first run after a person has settled it converges in full.
    rm -f -- "${STAMP_FILE}" 2>/dev/null
    mkdir -p "${STATE_DIR}" 2>/dev/null || true
    permissions_failed
    record_last "${CONVERGE_OUTCOME}"
    if [[ "${REMOVE_SITE}" == "1" ]]; then
        echo "plugin removers: ${SITENAME}: ${TREE_REFUSAL} - refused, nothing ran" >&2
        exit 2
    fi
    if [[ "${TREE_REFUSAL}" == "${TREE_UNREAD}"* ]]; then
        echo "permissions: ${SITENAME}: ${TREE_REFUSAL}, so this run ran nothing of it as root; the next one looks again" >&2
    else
        echo "permissions: ${SITENAME}: ${TREE_REFUSAL}. Nothing of it runs as root, no installer and no request, until a person has settled it: docs/deploy_and_upgrade.md, 'A site whose code the web server could write' (sudo /usr/local/sbin/joinery-host-converger --take-tree-back ${SITENAME})" >&2
    fi
    # A caller that named one installer is told; a container's start and the
    # timer go on, as with every other reason to run nothing.
    [[ "${ONLY_GIVEN}" == "0" && "${ONLY_PLUGIN_GIVEN}" == "0" ]] || exit 1
    exit 0
fi

# Where the installers and helpers live: the SITE's copy, not this script's
# directory. The two are the same file when the runner is invoked out of the
# tree, and are not when it is invoked from the root-owned copy the converger's
# timer runs (/usr/local/sbin/joinery-host-converger, install_host_converger.sh
# 1.1). SCRIPT_DIR is /usr/local/sbin there, and everything resolved against it
# silently went missing - the core installers skipped, the config-secret mints
# never ran, and the converge hash covered nothing. What is deliberately outside
# the tree is the ENTRY POINT, so nobody but root chooses what root starts; the
# installers it then runs are the deployed release's, and the refusal below is
# what makes running them safe.
TOOLS_DIR="${SITE_ROOT}/maintenance_scripts/install_tools"
[[ -d "${TOOLS_DIR}" ]] || TOOLS_DIR="${SCRIPT_DIR}"

# --- Who owns this tree ------------------------------------------------------
# Written by fix_permissions.sh, which is told --dev or --production and so
# knows the answer; never by anything on the web side. Read here with no
# database and without including a line of the tree.
#
# The reading itself, and the refusal below, live in _tree_trust.sh, because
# install_host_converger.sh has to reach the identical answer when it decides
# whether to refresh the root timer's entry point. Two copies would drift.
if [[ -f "${TOOLS_DIR}/_tree_trust.sh" ]]; then
    # shellcheck source=_tree_trust.sh
    . "${TOOLS_DIR}/_tree_trust.sh"
else
    # Nothing below this point is safe without it: every installer runs as root,
    # and the check that says which ones may is in that file.
    echo "plugin installers: _tree_trust.sh missing from ${TOOLS_DIR} - refusing to run anything as root" >&2
    [[ "${CHECK_PACKAGE_GIVEN}" == "0" ]] || exit 1
    exit 0
fi

TREE_OWNER_TARGET="$(joinery_tree_owner_record "${SITE_ROOT}")"

# --- An installer this box did not author is not run -------------------------
# Every script below is executed AS ROOT. The tree owner is whoever owns
# public_html — root on a node, the developer account on the developer box — and
# an installer owned by anyone else, or writable by anyone but its owner, is a
# script we cannot say where it came from. Refusing is loud: the reason goes to
# stderr and the outcome to cache/host_converger.last, so a box whose ownership
# has drifted reports it instead of running whatever it finds.
# The recorded owner is the authority where there is one. Reading it off
# public_html instead would let whoever owns the tree vouch for the scripts in
# it. A box with no record keeps the old reading, so an installer still runs on
# a site that has not been through the new fix_permissions.sh yet.
#
# Bound by bind_tree_owner, in a full run and in --remove-site. It is never the
# web user's name: such a tree was refused above (tree_refusal).
TREE_OWNER=""
bind_tree_owner() {
    if [[ -f "${SITE_ROOT}/config/tree_owner" ]]; then
        TREE_OWNER="${TREE_OWNER_TARGET}"
    else
        TREE_OWNER="$(stat -c '%U' "${PUBLIC_HTML}" 2>/dev/null || echo root)"
    fi
}

# The tree owner is whoever owns public_html - root on a node, the developer
# account on the developer box. Binding that global here keeps all the call
# sites below reading as the question they are actually asking.
installer_is_trusted() {
    joinery_file_is_trusted "$1" "${TREE_OWNER}"
}

# --- Only the release's own copy of a plugin gets a script run as root -------
# Every script below runs as root, and a plugin's host_installer is a plugin's
# own file. The ownership refusal above says root PUT it there; this says WE
# BUILT it: utils/verify_package.php checks the plugin directory against its
# signed listing and the keys in config/release_verify_keys
# (specs/package_signing.md WP5) and, on a node that requires the release log,
# finds its release statement in the public log (release_transparency D5; a
# package signed by us but not logged is `unlogged`). A plugin installed on the
# owner's acknowledgement of the unsigned or unlogged warning stays installed
# and active - it simply never has a script run as root out of its directory,
# and the log says so on every converge. So does a plugin kept from before the
# log existed that never took an upgrade: it carries no statement.
#
# And it asks for THIS copy (--as-released): a package of ours stays signed for
# good, with every fault closed in it since, so one from an earlier release is
# refused. The release the site runs names each plugin's copy in its statement,
# public_html/RELEASE_STATEMENT, which came in with the core and is root's. A
# plugin whose own update failed waits for it the same way: its files and what
# its installer set up stay, a new run does not happen.
#
# The publishing box is the one exemption: it holds the secret half of the
# release key, every plugin there is the source the archives are built from,
# and its live manifests are stale the moment a file is edited. A site on a
# host that refuses unsigned code is never the publishing box, whatever is in
# its config/ (specs/host_restrictions.md D4).
#
# JOINERY_VERIFY_PACKAGE, JOINERY_VERIFY_KEYS and JOINERY_ACTIVE_PLUGINS point
# a test at the real tool, a throwaway key and a fixture's plugin list. They
# are honoured only when this is NOT root: the gate runs unprivileged, and a
# root run - the timer, the container start, an operator's sudo - uses its own
# tool, its own key file (with the ownership guard an explicit key path skips)
# and the database's answer, whatever the environment says. Root says once
# that it ignored a hook, so a stray one is visible rather than silent.
if [[ "$(id -u)" == "0" ]]; then
    for _hook in JOINERY_VERIFY_PACKAGE JOINERY_VERIFY_KEYS JOINERY_ACTIVE_PLUGINS JOINERY_ACTIVE_PLUGINS_NOW; do
        if [[ -n "${!_hook:-}" ]]; then
            echo "plugin installers: ${_hook} is set but this is root - hook ignored" >&2
            unset "${_hook}"
        fi
    done
fi
VERIFY_TOOL="${JOINERY_VERIFY_PACKAGE:-${PUBLIC_HTML}/utils/verify_package.php}"
plugin_host_refuses_unsigned() {
    [[ -f "${TOOLS_DIR}/_host_restrictions.sh" ]] || return 1
    # shellcheck source=_host_restrictions.sh
    . "${TOOLS_DIR}/_host_restrictions.sh"
    host_restriction_on "${PUBLIC_HTML}" unsigned_packages
}
# PLUGIN [WHAT]: WHAT names the script in the refusal (host installer unless
# the caller is running the plugin's host remover).
plugin_package_verified() {
    local plugin="$1" what="${2:-host installer}"
    local dir="${PUBLIC_HTML}/plugins/${plugin}"
    if [[ -f "${SITE_ROOT}/config/agent_signing_key" ]] && ! plugin_host_refuses_unsigned; then
        return 0
    fi
    if [[ ! -f "${VERIFY_TOOL}" ]]; then
        echo "plugin installers: ${plugin}: no verify_package.php to check the package with - ${what} skipped" >&2
        return 1
    fi
    local -a keys_arg=()
    [[ -n "${JOINERY_VERIFY_KEYS:-}" ]] && keys_arg=(--keys="${JOINERY_VERIFY_KEYS}")
    local out
    if out="$(php "${VERIFY_TOOL}" "${dir}" --as-released "${keys_arg[@]+"${keys_arg[@]}"}" 2>&1)"; then
        return 0
    fi
    echo "plugin installers: ${plugin}: not the copy this site's release holds - ${what} skipped (${out##*$'\n'})" >&2
    return 1
}
if [[ "${CHECK_PACKAGE_GIVEN}" == "1" ]]; then
    plugin_package_verified "${CHECK_PACKAGE}" "what root was to run of it" 2>&1
    exit $?
fi

# --- --remove-site: every plugin's declared host remover, and nothing else -----
# A site removal (remove_account.sh) takes the plugins' machine state off before
# it deletes the tree: for every plugin ON DISK, whatever its row says
# (deactivation runs nothing on the host, so a deactivated plugin's state is
# still there), the declared host_remover is run as root through
# run_one_plugin_remover, the same four checks as the installer's (path inside
# the plugin directory, file present, trusted ownership, signed package).
#
# Under the CALLER's lock, never its own: the caller holds the host runner lock
# for the whole removal, so a run here that took it would wait out ten minutes
# and run nothing. The lock is proven held and in this process's inheritance
# line: a fresh read-only descriptor on the file must be refused the lock
# (someone holds it), and descriptor 9 must be that file (the holder is an
# ancestor; hold_host_runner_lock and this runner lock on 9). Never flock -n 9:
# on the inherited descriptor it succeeds trivially. The fresh descriptor is
# closed before any remover runs; nothing above stdio but 9 reaches a child.
#
# Nothing below the lock block is reached: no lock, no cron settle, no
# data-root tick, no stamp, no records (the tree is
# about to go), no root requests, no packages, no core installers. The
# definitions it needs sit above it.
#
# Exit 0: every declared remover exited 0 (or none declares one). 1: at least
# one left something behind, said per plugin as
# "plugin removers: NAME: left something behind (...)"; the others ran anyway.
# 2: refused before anything ran (not a directory, no site config, lock not
# proven held).
# Every declared remover reads the site's config, so it must still be here.
REMOVERS_LEFT=""
REMOVER_OUTCOME=""

# PLUGIN OUTCOME REASON: a remover that did not finish; its plugin's machine
# state is taken as still there, whatever the reason.
plugin_remover_left() {
    REMOVER_OUTCOME="$2"
    REMOVERS_LEFT="${REMOVERS_LEFT} $1"
    echo "plugin removers: $1: left something behind ($3)"
}

# One plugin's declared host_remover: resolved through its own plugin.json,
# refused when the path escapes the plugin directory, when root did not put it
# there, or when it is not the release's own copy - run_one_plugin_installer's
# checks, read the other way, and the one body --remove-site and the
# run_plugin_remover request share. Told the site name and the site root, as a
# core installer is. Always returns 0; how it went is REMOVER_OUTCOME: ok,
# failed, refused-untrusted, refused-unsigned, missing, or none (the plugin
# declares no remover), and every outcome but ok and none adds the plugin to
# REMOVERS_LEFT.
run_one_plugin_remover() {
    local PLUGIN="$1" MANIFEST REMOVER_REL REMOVER REASON rc=0
    REMOVER_OUTCOME="none"
    if [[ ! "${PLUGIN}" =~ ^[a-z][a-z0-9_]{1,49}$ ]]; then
        echo "plugin removers: '${PLUGIN:0:60}' is not a plugin name - skipped" >&2
        return 0
    fi
    MANIFEST="${PUBLIC_HTML}/plugins/${PLUGIN}/plugin.json"
    [[ -f "${MANIFEST}" ]] || return 0
    REMOVER_REL="$(php -r '
        $m = json_decode(file_get_contents($argv[1]), true);
        echo isset($m["host_remover"]) && is_string($m["host_remover"]) ? $m["host_remover"] : "";
    ' "${MANIFEST}" 2>/dev/null || true)"
    if [[ -z "${REMOVER_REL}" ]]; then
        echo "plugin removers: ${PLUGIN}: declares no host remover - skipped"
        return 0
    fi
    REMOVER="${PUBLIC_HTML}/plugins/${PLUGIN}/${REMOVER_REL}"
    case "$(realpath -m "${REMOVER}")" in
        "$(realpath -m "${PUBLIC_HTML}/plugins/${PLUGIN}")"/*) : ;;
        *)
            plugin_remover_left "${PLUGIN}" refused-untrusted "host_remover escapes plugin directory - refused"
            return 0
            ;;
    esac
    if [[ ! -f "${REMOVER}" ]]; then
        plugin_remover_left "${PLUGIN}" missing "declared remover missing: ${REMOVER_REL}"
        return 0
    fi
    if ! REASON="$(installer_is_trusted "${REMOVER}" 2>&1)"; then
        plugin_remover_left "${PLUGIN}" refused-untrusted "${REASON}"
        return 0
    fi
    if ! REASON="$(plugin_package_verified "${PLUGIN}" "host remover" 2>&1)"; then
        plugin_remover_left "${PLUGIN}" refused-unsigned "${REASON}"
        return 0
    fi
    echo "plugin removers: ${PLUGIN}: running ${REMOVER_REL}"
    bash "${REMOVER}" "${SITENAME}" "${SITE_ROOT}" || rc=$?
    if (( rc == 0 )); then
        REMOVER_OUTCOME="ok"
        echo "plugin removers: ${PLUGIN}: ok"
    else
        plugin_remover_left "${PLUGIN}" failed "exit ${rc}"
    fi
}

# Is the host runner lock LOCK_FILE held by an ancestor of this process? See
# the mode's comment: a fresh descriptor refused the lock, and descriptor 9 on
# that very file. A missing file is not held, and the read-only open creates
# nothing.
caller_holds_runner_lock() {
    local lock_file="$1" held=0
    [[ -f "${lock_file}" ]] || return 1
    exec 8< "${lock_file}" || return 1
    if ! flock -n 8 2>/dev/null && [[ /dev/fd/9 -ef "${lock_file}" ]]; then
        held=1
    fi
    exec 8<&-
    (( held == 1 ))
}

if [[ "${REMOVE_SITE}" == "1" ]]; then
    if [[ ! -d "${SITE_ROOT}" ]]; then
        echo "plugin removers: ${SITE_ROOT} is not a directory - refused, nothing ran" >&2
        exit 2
    fi
    if [[ ! -f "${CONFIG_FILE}" ]]; then
        echo "plugin removers: ${SITE_ROOT} has no config/Globalvars_site.php, which the removers read - refused, nothing ran" >&2
        exit 2
    fi
    # The two lock-file rules of the lock block below, and of hold_host_runner_lock.
    if [[ "$(id -u)" == "0" ]]; then
        REMOVE_LOCK_FILE="/run/joinery/host-installers.${SITENAME}.lock"
    else
        REMOVE_LOCK_FILE="${SITE_ROOT}/cache/host_installers.lock"
    fi
    if ! caller_holds_runner_lock "${REMOVE_LOCK_FILE}"; then
        echo "plugin removers: the host runner lock ${REMOVE_LOCK_FILE} is not held by a caller of this run - refused, nothing ran" >&2
        exit 2
    fi
    if [[ ! -d "${PUBLIC_HTML}/plugins" ]]; then
        echo "plugin removers: no plugins directory - nothing to take off the machine"
        exit 0
    fi
    bind_tree_owner
    for _pdir in "${PUBLIC_HTML}"/plugins/*/; do
        [[ -f "${_pdir}plugin.json" ]] || continue
        run_one_plugin_remover "$(basename "${_pdir}")"
    done
    if [[ -n "${REMOVERS_LEFT}" ]]; then
        echo "plugin removers: machine state left behind by:${REMOVERS_LEFT}"
        exit 1
    fi
    echo "plugin removers: every declared remover finished"
    exit 0
fi

if [[ "${MACHINE}" == "0" ]] && [[ ! -d "${PUBLIC_HTML}/plugins" ]]; then
    echo "plugin installers: no plugins directory - skipping"
    exit 0
fi
if [[ "${MACHINE}" == "0" ]] && [[ ! -f "${CONFIG_FILE}" ]]; then
    # An encrypted machine's config/ is on the data root (specs/hosted_data_promise_disk_encryption.md
    # D9): absent while the data root is not mounted, which is said once a boot, as below.
    if grep -q " ${SITE_ROOT}/config\$" /etc/joinery/data_binds 2>/dev/null \
       && ! findmnt -n --mountpoint "${SITE_ROOT}/config" >/dev/null 2>&1; then
        # The data root's tick first: a plain data root that is only unmounted
        # is mounted again by it, and this run goes on (B50); an encrypted one
        # waits for its key. Root runs it only from a root-owned tree: the tree
        # owner's record is in config/, which is not here.
        DATA_ROOT_TOOL="${TOOLS_DIR}/joinery_data_root.sh"
        if [[ "$(id -u)" == "0" && -f "${DATA_ROOT_TOOL}" && -f "${TOOLS_DIR}/_tree_trust.sh" ]]; then
            # shellcheck source=_tree_trust.sh
            . "${TOOLS_DIR}/_tree_trust.sh"
            if joinery_file_is_trusted "${DATA_ROOT_TOOL}" root 2>/dev/null; then
                bash "${DATA_ROOT_TOOL}" tick || true
            fi
        fi
        if [[ ! -f "${CONFIG_FILE}" ]]; then
            if [[ ! -e /run/joinery/converger-locked ]]; then
                if grep -q '^backing=luks-' /etc/joinery/data_root 2>/dev/null; then
                    echo "host installers: the data root is not mounted (locked, waiting for its key) - nothing runs until it opens"
                else
                    echo "host installers: the data root is not mounted - nothing runs until it is (joinery_data_root.sh status says why)"
                fi
                mkdir -p /run/joinery 2>/dev/null && : > /run/joinery/converger-locked 2>/dev/null || true
            fi
            exit 0
        fi
        rm -f /run/joinery/converger-locked
    else
        echo "plugin installers: site not initialised yet - skipping"
        exit 0
    fi
fi

# --- One runner at a time --------------------------------------------------
# Kernel-held, on every mode. Under systemd the service is a oneshot and the
# timer will not overlap it, but the cron form has no such promise, an agent's
# --only can land while the timer is mid-run, and an upgrade takes minutes.
# Two ticks inside one upgrade meant the second declared the first's live
# request abandoned while it was still running. Taken here, before the
# entry-point refresh and the permissions sweep, because those are the first
# things that change the host.
#
# A run that finds the lock held WAITS for it, bounded. Ten minutes: a full
# converge (the core installers, the PHP extensions, every plugin's installer,
# the queue) or an upgrade's installer run finishes in single-digit minutes on
# a slow node, so a run that lands beside one waits it out and then does its
# own work. The timer's tick holds the lock for about a second every minute,
# so an immediate skip would make a run that landed on a tick - an upgrade's
# installer run, an agent's run_plugin_installers - do nothing and exit 0
# looking done. Far short of the service's hour (install_host_converger.sh):
# a hung holder is killed by that timeout, and a waiter that gives up first
# names it and goes away. JOINERY_LOCK_WAIT_SECONDS shortens the wait for a
# test and is honoured only when this is NOT root: a root run - the timer,
# the container start, an operator's sudo - uses the compiled value whatever
# the environment says, and says once that it ignored the hook.
#
# The lock file is root's, in a directory only root can create in, when this
# is root: a lock the web user could take is a lock the web user could hold
# forever, and with it every permission and installer this run holds. An unprivileged run - the gate, an operator without sudo
# - changes nothing and locks in the site's cache, so a fixture tree needs no
# hook. Per site, by name, since installers converge one site.
#
# A fixed descriptor, and NO redirection on the exec itself: `exec 9>>f
# 2>/dev/null` applies that 2>/dev/null to the whole shell, permanently, and
# every later message on stderr disappears. 9 rather than a {var} allocation
# because descriptors at 10 and above are inherited by PHP subprocesses here
# and have killed a child before. Children inherit 9 on purpose: the lock is
# held while ANY part of this run is alive, so a hung installer keeps it
# until the service timeout kills the control group, and an installer that
# goes on after this process was killed keeps the next run out. It can never go
# stale - a kernel flock dies with its holders - and a run that is over does not
# leave it to a program an installer left running: it unlocks it itself
# (runner_lock_release, below). Append mode, because opening
# for write would truncate the holder's record before a busy run could read
# it.
if [[ "$(id -u)" == "0" ]]; then
    LOCK_DIR="/run/joinery"
    mkdir -p "${LOCK_DIR}" 2>/dev/null && chmod 755 "${LOCK_DIR}" 2>/dev/null
    LOCK_FILE="${LOCK_DIR}/host-installers.${SITENAME}.lock"
    # 0600, created that way and tightened if found wider. flock needs only an
    # open descriptor, so a lock file another account can read is one it can
    # hold - and every run after that waits out its ten minutes and exits 0
    # having done nothing (specs/site_copy.md B28). host_runner_lock.sh, which
    # every restore takes, creates it the same way.
    [[ -e "${LOCK_FILE}" ]] || ( umask 077; : >> "${LOCK_FILE}" ) 2>/dev/null
    chmod 600 "${LOCK_FILE}" 2>/dev/null || true
else
    LOCK_FILE="${SITE_ROOT}/cache/host_installers.lock"
    mkdir -p "${SITE_ROOT}/cache" 2>/dev/null || true
fi
# A run started from inside the run that holds the lock - an upgrade a root
# request runs under the host converger, which calls this runner - can never
# take it: the holder is waiting on this run to finish. Waiting would cost the
# whole ten minutes and then do nothing, with the page that asked showing a
# hung upgrade. Checked before descriptor 9 is reopened, while it is still the
# caller's. The converger took its stamp before the request ran, so a release
# the request changed is converged on the converger's next tick.
# The one exception is this very run: a stale copy that refreshed itself execs
# the new copy (below, "running the refreshed copy"), and exec keeps the process
# and descriptor 9 with the lock on it. It is that run when it was handed on
# (JOINERY_CONVERGER_REEXEC) and the lock's record names this process: it goes
# on, reopening the lock and taking it again below.
if caller_holds_runner_lock "${LOCK_FILE}"; then
    lock_pid=""
    { read -r lock_pid; } < "${LOCK_FILE}" 2>/dev/null || true
    if [[ -z "${JOINERY_CONVERGER_REEXEC:-}" || "${lock_pid}" != "$$" ]]; then
        echo "host installers: the run that started this one holds the runner lock, so this run does nothing; the host converger runs the installers on its next tick when the release or the installers changed"
        exit 0
    fi
fi
if ! exec 9>>"${LOCK_FILE}"; then
    echo "host installers: cannot open ${LOCK_FILE} - refusing to run unlocked" >&2
    exit 0
fi
LOCK_WAIT_SECONDS=600
if [[ -n "${JOINERY_LOCK_WAIT_SECONDS:-}" ]]; then
    if [[ "$(id -u)" == "0" ]]; then
        echo "host installers: JOINERY_LOCK_WAIT_SECONDS is set but this is root - hook ignored" >&2
    elif [[ "${JOINERY_LOCK_WAIT_SECONDS}" =~ ^[0-9]+$ ]]; then
        LOCK_WAIT_SECONDS="${JOINERY_LOCK_WAIT_SECONDS}"
    fi
fi
if ! flock -w "${LOCK_WAIT_SECONDS}" 9; then
    # Who, and since when: the two lines the holder wrote after it took the
    # lock, read after the wait so they name whoever holds it NOW. Empty (the
    # holder is between truncating and writing) or not two numbers (something
    # else wrote here) reads as unknown, never as a guess.
    holder="holder unknown"
    { read -r _pid; read -r _since; } < "${LOCK_FILE}" 2>/dev/null || true
    if [[ "${_pid:-}" =~ ^[0-9]+$ && "${_since:-}" =~ ^[0-9]+$ ]]; then
        holder="pid ${_pid} since $(date -u -d "@${_since}" '+%Y-%m-%d %H:%M:%S UTC' 2>/dev/null || echo "${_since}")"
    fi
    echo "host installers: another run holds the lock (${holder}) - waited ${LOCK_WAIT_SECONDS}s, leaving it to that one"
    exit 0
fi
# The record, written in place. Never through a temp file and mv: the flock
# is on this inode, and a rename would leave every later run locking a file
# nobody holds. flock is independent of content, so truncating is safe.
printf '%s\n%s\n' "$$" "$(date -u +%s)" > "${LOCK_FILE}" 2>/dev/null || true

# --- cron sees what this run wrote to /etc/cron.d -----------------------------
# cron reloads /etc/cron.d only when the folder's mtime, in whole seconds,
# differs from the one it saw at its last load; past that it re-reads only the
# files it already holds (cron's database.c). A file written in the same second
# as the folder's last change before a load is never read. A container's start
# writes its scheduled-task entry, starts cron, then converges, and the
# converge's own entry landed in that second: on se1 the site sa never ran its
# converger again for four days while its scheduled tasks ran on. So a run
# that changed anything there waits until the clock has passed the newest
# change and touches the folder, a later second than any load could have seen:
# cron reloads every file at its next minute. A run that changed nothing
# touches nothing. (JOINERY_CRON_D_DIR names a fixture's folder when not root.)
RUN_STARTED="$(date +%s)"
CRON_D_DIR="/etc/cron.d"
[[ "$(id -u)" != "0" && -n "${JOINERY_CRON_D_DIR:-}" ]] && CRON_D_DIR="${JOINERY_CRON_D_DIR}"
cron_d_settle() {
    [[ -d "${CRON_D_DIR}" ]] || return 0
    local newest now
    newest="$(find "${CRON_D_DIR}" -maxdepth 1 -newermt "@$((RUN_STARTED - 1))" -printf '%T@\n' 2>/dev/null | sort -n | tail -1)"
    [[ -n "${newest}" ]] || return 0
    newest="${newest%%.*}"
    now="$(date +%s)"
    while (( now <= newest )); do
        sleep 0.2
        now="$(date +%s)"
    done
    touch "${CRON_D_DIR}" 2>/dev/null || true
}

# --- The lock goes when the run does ------------------------------------------
# Every program this run starts holds the lock with it, through the descriptor
# it inherits. One that an installer leaves running (a daemon started outside
# systemd, in a site container) would hold it for as long as it lives. The
# descriptors share one lock, so unlocking it here unlocks it for all of them.
# Only a run that reached its end does that: RUN_OVER is set where no installer
# is under way any more. A run killed half way leaves the lock with the
# installer it left going, and the next run waits for that one to finish.
RUN_OVER=0
runner_lock_release() {
    (( RUN_OVER == 1 )) || return 0
    flock -u 9 2>/dev/null || true
}
trap 'cron_d_settle; runner_lock_release' EXIT

# --- Still a site ------------------------------------------------------------
# A run that found the site and then waited for the lock may have waited out
# its removal: remove_account.sh holds this lock while it takes the site away.
# Converging what is left would write the site's cache back into a folder that
# was just removed, a stray directory named like a site (B3). The code tree is
# on the root disk, so its absence means the site is gone, not that a data
# root is closed.
if [[ "${MACHINE}" == "0" && ! -d "${PUBLIC_HTML}/plugins" ]]; then
    echo "host installers: ${SITENAME} was removed while this run waited - nothing to converge"
    exit 0
fi

# --- Not while the site upgrades ---------------------------------------------
# upgrade.php holds the site's upgrade lock from before it swaps the new tree in
# until it has set the tree's permissions, run its gates and run these same
# installers itself. A tick in between converges a tree that is half done: it
# found a fresh 770 public_html, judged the parser jail unable to read it, and
# its ACL grant left public_html and vendor group-writable after
# fix_permissions.sh had finished, so the deploy gate rolled the upgrade back.
# The upgrade's own installer run is not --when-changed and never waits here
# (it holds the lock this would wait on). A clean upgrade's run records the
# stamp, so the tick after it runs nothing; one that was not clean leaves that
# tick to converge.
# Root's lock is in root's own folder for the site; a run that is not root has
# its lock in uploads/, and so does root in an earlier release. Held in either
#  place is an upgrade.
# A regular file and not a link: uploads/ is the web user's, and a FIFO or a
# link planted under this name would stall or redirect root's open
# (specs/shell_command_audit.md A5). Anything but the plain lock file the
# upgrade writes is ignored.
if [[ "${WHEN_CHANGED}" == "1" && "${MACHINE}" == "0" ]]; then
    for UPGRADE_LOCK in "/var/lib/joinery/sites/${SITENAME}/upgrade.lock" "${SITE_ROOT}/uploads/.upgrade.lock"; do
        [[ -f "${UPGRADE_LOCK}" && ! -L "${UPGRADE_LOCK}" && -r "${UPGRADE_LOCK}" ]] || continue
        if ! flock -n 8 8<"${UPGRADE_LOCK}"; then
            echo "host installers: ${SITENAME} is upgrading - leaving this tick to the upgrade"
            exit 0
        fi
    done
fi

# Make root's site directory, with its modes, and carry over what an earlier
# release left under cache/ and logs/: a request still waiting moves into the
# new queue (a regular file with a request id for a name, never a link), and
# the old root-owned folders and records go. Idempotent; a tick with nothing
# to do touches nothing.
ensure_site_state_dir() {
    [[ -n "${SITE_STATE_DIR}" ]] || return 0
    local grp="www-data"
    getent group www-data >/dev/null 2>&1 || grp="root"
    install -d -m 755 -o root -g root /var/lib/joinery /var/lib/joinery/sites 2>/dev/null || return 1
    install -d -m 755 -o root -g root "${SITE_STATE_DIR}" 2>/dev/null || return 1
    install -d -m 770 -o root -g "${grp}" "${QUEUE_DIR}" 2>/dev/null || return 1
    install -d -m 750 -o root -g "${grp}" "${OUTCOME_DIR}" "${OUTCOME_DIR}/running" "${OUTCOME_DIR}/done" \
        "${OUTCOME_DIR}/failed" "${REQUEST_LOG_DIR}" "${PLUGIN_RECORD_DIR}" "${PLUGIN_LOG_DIR}" 2>/dev/null || return 1

    # The queue holds requests and nothing else. An entry that is not a request
    # (the web user can make any name there) is removed once it is a minute old,
    # so a submit in progress (its .tmp, renamed within the second) is never
    # touched and the queue cannot fill the host's disk with debris
    # (specs/shell_command_audit.md B10). rm of a link removes the link.
    # posix-extended: find's default regex flavour reads {9,12} as literal
    # braces, under which no request name matched and every request a minute
    # old was debris (reviewer1 B11).
    find "${QUEUE_DIR}" -mindepth 1 -maxdepth 1 -mmin +1 -regextype posix-extended \
        ! -regex '.*/[0-9]{9,12}-[0-9a-f]{8}\.json' -exec rm -rf -- {} + 2>/dev/null || true

    # The carry-over from the layout before this one runs until it has run once
    # as root: a marker says so, and after it nothing here touches cache/ or
    # logs/ again, however their owner recreates the old names.
    # The converger's log and its rotations in the site's logs/, from before it
    # was root's: nothing writes them, so they go, on every run (a site migrated
    # before this line had them left). find -P does not follow a link it meets,
    # and -delete unlinks the name, whatever it now is.
    find "${SITE_ROOT}/logs" -maxdepth 1 \( -type f -o -type l \) -name 'host_converger.log*' -delete 2>/dev/null || true
    [[ -f "${SITE_STATE_DIR}/migrated" ]] && return 0
    local legacy="${SITE_ROOT}/cache/root_requests" f id
    if [[ -d "${legacy}" && ! -L "${legacy}" ]]; then
        for f in "${legacy}"/*.json; do
            [[ -f "${f}" && ! -L "${f}" ]] || continue
            id="$(basename "${f}" .json)"
            [[ "${id}" =~ ^[0-9]{9,12}-[0-9a-f]{8}$ ]] || continue
            mv -f -T "${f}" "${QUEUE_DIR}/${id}.json" 2>/dev/null \
                && echo "root request: ${id} carried over from cache/root_requests"
        done
    fi
    # Nothing of root's lives inside the queue: outcome folders an earlier layout
    # kept there go (their contents are records, kept thirty days at most).
    for f in "${QUEUE_DIR}/running" "${QUEUE_DIR}/done" "${QUEUE_DIR}/failed"; do
        [[ -d "${f}" && ! -L "${f}" ]] && rm -rf -- "${f}" 2>/dev/null
    done
    # rm on a link removes the link, never what it points at.
    for f in "${SITE_ROOT}/cache/root_requests" "${SITE_ROOT}/cache/plugin_installers" \
             "${SITE_ROOT}/logs/root_requests" "${SITE_ROOT}/logs/plugin_installers"; do
        [[ -e "${f}" || -L "${f}" ]] && rm -rf -- "${f}" 2>/dev/null
    done
    for f in "${SITE_ROOT}/cache/host_converger.stamp" "${SITE_ROOT}/cache/host_converger.last" \
             "${SITE_ROOT}/cache/certificates.json" "${SITE_ROOT}/cache/host_installers.lock"; do
        [[ -e "${f}" || -L "${f}" ]] && rm -f -- "${f}" 2>/dev/null
    done
    date -u +%s > "${SITE_STATE_DIR}/migrated" 2>/dev/null || true
    return 0
}
ensure_site_state_dir || echo "host installers: could not make ${SITE_STATE_DIR}; root requests wait" >&2

CONVERGE_MAX_AGE=86400
# The code check's own cadence (specs/multi_tenant_host_hardening.md D8, WP7). On
# a host that refuses unsigned code, site housekeeping checks the whole tree
# against what was shipped and writes config/code_check; a tick that finds it an
# hour old runs site housekeeping alone, not a converge. Measured on se1: about
# 1 s warm and 3 s cold for a 256 MB site, so fifty sites cost under a minute of
# CPU an hour; every minute would cost near a core. A site with no such file is
# on a host that does not refuse (site housekeeping removes it there) or has not
# converged yet, and neither is this tick's to start, so the tick reads one file
# date and runs no PHP.
CODE_CHECK_MAX_AGE=3600
code_check_due() {
    local f="${SITE_ROOT}/config/code_check" at
    [[ "${MACHINE}" == "0" && -f "${f}" ]] || return 1
    at="$(stat -c %Y "${f}" 2>/dev/null)" || return 1
    (( $(date -u +%s) - at >= CODE_CHECK_MAX_AGE ))
}

# The certificate summary's own cadence. A converge runs on a release or once a
# day, but a new site's name starts resolving and its certificate arrives in its
# first hour: a summary written only at install told its owner for up to a day
# that there was no certificate and the name did not resolve. A quiet tick
# rewrites it once it is CERT_SUMMARY_MAX_AGE old (two DNS lookups and an
# openssl read per lineage, every quarter hour), and at once when certbot's
# live/ directory changed after it was written (an issue or a renewal).
CERT_SUMMARY_MAX_AGE=900
cert_summary_due() {
    # Root is write_certificate_summary's own check; this only says when.
    [[ "${MACHINE}" == "0" && -n "${CERT_SUMMARY_FILE}" ]] || return 1
    local f="${CERT_SUMMARY_FILE}" at live="${JOINERY_LETSENCRYPT_DIR:-/etc/letsencrypt}/live"
    [[ -f "${f}" ]] || return 0
    at="$(stat -c %Y "${f}" 2>/dev/null)" || return 0
    (( $(date -u +%s) - at >= CERT_SUMMARY_MAX_AGE )) && return 0
    [[ -d "${live}" && "${live}" -nt "${f}" ]]
}

# --- The certificate summary (root only) -------------------------------------
# certbot records everything needed to say whether renewal is on schedule, in
# a directory the web user cannot read. Written on every converge, and on a
# quiet tick whenever cert_summary_due says so, so the admin notice
# (includes/CertificateNotice.php) and the health panel read a stored fact and
# never probe. The shape is documented in that class.
#
# JOINERY_LETSENCRYPT_DIR and JOINERY_APACHE_SITES_DIR let a test point this
# at a fixture tree; the gate does, with a self-signed certificate.
json_string() {
    # One plain string (a DNS name, an address, a word) as a JSON string.
    local v="${1:-}"
    v="${v//\\/\\\\}"; v="${v//\"/\\\"}"
    printf '"%s"' "${v}"
}
json_string_list() {
    # $@ = plain strings; echoes a JSON array of them.
    local out="" v
    for v in "$@"; do
        [[ -n "${v}" ]] || continue
        out="${out:+${out},}$(json_string "${v}")"
    done
    printf '[%s]' "${out}"
}
resolve_v4() {
    # A records for a name (through CNAMEs), one per line; nothing when it
    # does not resolve. getent rather than dig: present on every box.
    [[ -n "${1:-}" ]] || return 0
    getent ahostsv4 "$1" 2>/dev/null | awk '{print $1}' | sort -u
}
write_certificate_summary() {
    [[ "$(id -u)" == "0" ]] || return 0
    [[ "${MACHINE}" == "0" ]] || return 0            # host_report describes a machine
    local le="${JOINERY_LETSENCRYPT_DIR:-/etc/letsencrypt}"
    local sites="${JOINERY_APACHE_SITES_DIR:-/etc/apache2/sites-available}"
    local out="${CERT_SUMMARY_FILE}"
    [[ -n "${out}" ]] || return 0
    local in_container=false letsencrypt=false timer_active=false
    local site_name=""
    local -a own_a=() apex_a=() www_a=()

    if [[ -f /.dockerenv || -f /run/.containerenv ]] || grep -q docker /proc/1/cgroup 2>/dev/null; then
        in_container=true
    fi
    [[ -d "${le}" ]] && letsencrypt=true
    if systemctl is-active --quiet certbot.timer 2>/dev/null || [[ -f /etc/cron.d/certbot ]]; then
        timer_active=true
    fi

    if [[ -f "${sites}/${SITENAME}.conf" ]]; then
        site_name="$(grep -m1 -oE '^[[:space:]]*ServerName[[:space:]]+\S+' "${sites}/${SITENAME}.conf" | awk '{print $2}')"
    fi
    mapfile -t own_a < <(hostname -I 2>/dev/null | tr ' ' '\n' | grep -v '^$' | sort -u)
    if [[ -n "${site_name}" ]]; then
        mapfile -t apex_a < <(resolve_v4 "${site_name}")
        mapfile -t www_a < <(resolve_v4 "www.${site_name}")
    fi

    local lineages="" count=0 dir name cert names nb na installer
    for cert in "${le}"/live/*/cert.pem; do
        [[ -f "${cert}" ]] || continue
        dir="$(dirname "${cert}")"; name="$(basename "${dir}")"
        names="$(openssl x509 -in "${cert}" -noout -ext subjectAltName 2>/dev/null \
            | tr ',' '\n' | sed -n 's/.*DNS:[[:space:]]*//p' | sed 's/[[:space:]]*$//')"
        [[ -n "${names}" ]] || names="$(openssl x509 -in "${cert}" -noout -subject 2>/dev/null | sed -n 's/.*CN[[:space:]]*=[[:space:]]*//p')"
        nb="$(date -u -d "$(openssl x509 -in "${cert}" -noout -startdate 2>/dev/null | cut -d= -f2)" +%s 2>/dev/null || echo 0)"
        na="$(date -u -d "$(openssl x509 -in "${cert}" -noout -enddate 2>/dev/null | cut -d= -f2)" +%s 2>/dev/null || echo 0)"
        installer="$(sed -n 's/^[[:space:]]*installer[[:space:]]*=[[:space:]]*//p' "${le}/renewal/${name}.conf" 2>/dev/null | head -1)"
        local -a names_a=()
        mapfile -t names_a <<< "${names}"
        lineages="${lineages:+${lineages},}$(printf '{"name":%s,"names":%s,"not_before":%s,"not_after":%s,"renewal_installer":%s}' \
            "$(json_string "${name}")" "$(json_string_list "${names_a[@]}")" "${nb:-0}" "${na:-0}" "$(json_string "${installer:-}")")"
        count=$((count + 1))
    done

    mkdir -p "$(dirname "${out}")" 2>/dev/null || true
    printf '{"written":%s,"in_container":%s,"letsencrypt":%s,"timer_active":%s,"site":{"name":%s,"own_addresses":%s,"apex_addresses":%s,"www_addresses":%s},"lineages":[%s]}\n' \
        "$(date -u +%s)" "${in_container}" "${letsencrypt}" "${timer_active}" \
        "$(json_string "${site_name}")" "$(json_string_list "${own_a[@]}")" \
        "$(json_string_list "${apex_a[@]}")" "$(json_string_list "${www_a[@]}")" "${lineages}" \
        > "${out}.tmp" 2>/dev/null || { rm -f "${out}.tmp"; return 0; }
    # Root's file, readable by the PHP pool, which is what reads it. In a
    # fixture the pool owns the directory and the file is its.
    if [[ -n "${SITE_STATE_DIR}" ]]; then
        chmod 644 "${out}.tmp" 2>/dev/null || true
    else
        chown www-data:www-data "${out}.tmp" 2>/dev/null || true
        chmod 640 "${out}.tmp" 2>/dev/null || true
    fi
    mv -f "${out}.tmp" "${out}" 2>/dev/null || true
    echo "certificates: summary written to ${out} (${count} lineage(s))"
}

# The pinned kernel and network settings, held every tick (multi_tenant_host_hardening
# D1, B37). Host housekeeping writes them to /etc/sysctl.d and applies them, but
# it runs on a change or once a day; a setting something else loosens between
# runs would stay loose until then. Each tick reads the running kernel against
# the list (_kernel_settings.sh, about 40 file reads) and writes back only a
# setting that differs. A kernel that refuses a value costs one failed write a
# tick; host housekeeping warns of it and the host report raises it. Root on a
# machine's own kernel only: a container's /proc/sys is its host's to hold.
# (A fixture's /proc/sys, JOINERY_KERNEL_SETTINGS_PROC, counts only when this
# is not root.)
kernel_settings_hold() {
    local key got want KERNEL_SETTINGS_PROC=""
    if [[ "$(id -u)" != "0" ]]; then
        [[ -n "${JOINERY_KERNEL_SETTINGS_PROC:-}" ]] || return 0
        KERNEL_SETTINGS_PROC="${JOINERY_KERNEL_SETTINGS_PROC%/}"
    fi
    [[ -f /.dockerenv || -f /run/.containerenv ]] && return 0
    [[ -f "${TOOLS_DIR}/_kernel_settings.sh" ]] || return 0
    # shellcheck source=_kernel_settings.sh
    . "${TOOLS_DIR}/_kernel_settings.sh"
    while read -r key got want; do
        echo "host converger: $(date -u '+%Y-%m-%d %H:%M:%S') ${key} was ${got}; put back to ${want}"
    done < <(kernel_settings_put_back)
}

# The connection table, held every tick like the settings above: a table that
# fills between two housekeeping runs drops every new connection, so it is
# grown within the minute (_kernel_settings.sh connection_table_hold). Same
# rule for who may write: root on its own kernel, or a fixture
# (JOINERY_KERNEL_SETTINGS_PROC is /proc/sys, so its parent is /proc).
connection_table_tick() {
    local proc="/proc" line
    if [[ "$(id -u)" != "0" ]]; then
        [[ -n "${JOINERY_KERNEL_SETTINGS_PROC:-}" ]] || return 0
        proc="$(dirname "${JOINERY_KERNEL_SETTINGS_PROC%/}")"
    fi
    [[ -f /.dockerenv || -f /run/.containerenv ]] && return 0
    [[ -f "${TOOLS_DIR}/_kernel_settings.sh" ]] || return 0
    # shellcheck source=_kernel_settings.sh
    . "${TOOLS_DIR}/_kernel_settings.sh"
    declare -F connection_table_hold >/dev/null || return 0
    while IFS= read -r line; do
        echo "host converger: $(date -u '+%Y-%m-%d %H:%M:%S') ${line}"
    done < <(connection_table_hold "${proc}")
}

# --- Temporary files PHP left behind -------------------------------------------
# PHP writes a request's uploaded files to /tmp before the page starts and
# removes them when the request ends. A request PHP ends first (a form field
# large enough to pass memory_limit, a worker killed) leaves them, and anyone
# can send such a request: enough of them fill /tmp, which on most machines is
# memory (CVE-2024-8928). Nothing else removes them within ten days, and in a
# site container nothing removes them at all.
#
# This is the clearing up, not the cure. It does not keep /tmp from being
# filled: a few hundred such requests fill a small machine's /tmp well inside
# PHP_TEMP_MAX_AGE_MIN. What it bounds is how long the machine stays full,
# which is that long after the requests stop. Only a PHP that removes its own
# files stops them being left (upstream 8.5.14 by PHP's advisory
# GHSA-626f-5vcj-8h2p, or Ubuntu's php8.5 once it carries that fix), and a
# killed worker leaves them even then.
#
# Every tick removes each file that is nobody's any more: directly in /tmp, a
# plain file, named php and then six or more letters and digits (PHP's own
# naming, which no code of ours uses), owned by the user a PHP-FPM pool runs
# as, PHP_TEMP_MAX_AGE_MIN untouched, and open in no process. The age is a
# judgement and no setting enforces it: PHP closes an upload before the page
# starts and the page reads it by name, the pools set no
# request_terminate_timeout, and max_execution_time does not count waiting. A
# page still running an hour after its upload arrived, which Apache stopped
# waiting for after five minutes, would find the file gone.
#
# Not reached: a pool that sets its own upload_tmp_dir or runs with a private
# /tmp, and PHP run inside Apache (whose /tmp is private). The fleet's PHP is
# PHP-FPM writing to the machine's /tmp. Root on its own /tmp, a container's
# included. A fixture counts only when this is not root: JOINERY_PHP_TEMP_DIR
# is its /tmp and the directory of that name with .pools added holds its pool
# files.
PHP_TEMP_MAX_AGE_MIN=60
php_temp_sweep() {
    local dir="/tmp" users user f held n=0 kb=0 size
    local -a found=() owner_test=() pools=(/etc/php/*/fpm/pool.d/*.conf)
    if [[ "$(id -u)" != "0" ]]; then
        [[ -n "${JOINERY_PHP_TEMP_DIR:-}" ]] || return 0
        dir="${JOINERY_PHP_TEMP_DIR%/}"
        pools=("${dir}.pools"/*.conf)
    fi
    users="$(sed -nE 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*([A-Za-z0-9_][A-Za-z0-9_.-]*)[[:space:]]*$/\1/p' \
        "${pools[@]}" 2>/dev/null | sort -u)"
    [[ -d "${dir}" && ! -L "${dir}" ]] || return 0
    for user in ${users}; do
        [[ "${user}" != "root" ]] && id -u "${user}" >/dev/null 2>&1 || continue
        (( ${#owner_test[@]} )) && owner_test+=(-o)
        owner_test+=(-user "${user}")
    done
    (( ${#owner_test[@]} )) || return 0
    mapfile -d '' -t found < <(find "${dir}" -mindepth 1 -maxdepth 1 -type f -name 'php??????*' ! -name '*[!A-Za-z0-9]*' \
        \( "${owner_test[@]}" \) -mmin "+${PHP_TEMP_MAX_AGE_MIN}" -print0 2>/dev/null)
    (( ${#found[@]} )) || return 0
    # One read of every process's open files, and only on a tick that found some.
    held="$(find /proc/[0-9]*/fd -maxdepth 1 -lname "${dir}/php*" -printf '%l\n' 2>/dev/null || true)"
    for f in "${found[@]}"; do
        if [[ -n "${held}" ]] && grep -qxF -- "${f}" <<< "${held}"; then
            continue
        fi
        size="$(stat -c %s -- "${f}" 2>/dev/null)" || continue
        rm -f -- "${f}" 2>/dev/null || continue
        n=$((n + 1)); kb=$((kb + (size + 1023) / 1024))
    done
    (( n )) || return 0
    echo "host converger: $(date -u '+%Y-%m-%d %H:%M:%S') removed ${n} temporary file(s) PHP left in ${dir} (${kb} KB), each untouched for ${PHP_TEMP_MAX_AGE_MIN} minutes"
}

# --- A composer prune that stopped mid-swap ----------------------------------
# ComposerValidator::pruneUnneededPackages() swaps a pruned copy in for vendor/.
# Where mv cannot exchange the two atomically it renames vendor/ to
# vendor.prune-old and the copy to vendor/; a crash between those two renames
# leaves no vendor/ and every page fatal. Put it back. Runs on every tick,
# even one with nothing to converge, and never while the upgrade holds its
# lock (the block above), so it cannot race a prune mid-swap.
if [[ "${MACHINE}" == "0" && ! -e "${SITE_ROOT}/vendor" && -d "${SITE_ROOT}/vendor.prune-old" && ! -L "${SITE_ROOT}/vendor.prune-old" ]]; then
    if mv -T -- "${SITE_ROOT}/vendor.prune-old" "${SITE_ROOT}/vendor"; then
        echo "host installers: ${SITENAME} had no vendor/ after an interrupted prune - put vendor.prune-old back"
    else
        echo "host installers: ${SITENAME} has no vendor/ and vendor.prune-old could not be renamed back" >&2
    fi
fi

# --- The agent runs wherever it is installed (agent restart audit H5) ---------
# systemd restarts an agent that exits, and the cron keepalive starts one on a
# machine without systemd. Neither starts an agent someone stopped
# (`systemctl stop`), or one whose unit was disabled before a reboot: those
# stayed down until the daily converge ran install_agent.sh, which also skips
# when the database cannot be read. On a machine nobody logs into, that is a day
# with no way in. One systemctl call a tick when all is well. JOINERY_AGENT_HOLD_ROOT points the paths at a fixture for the gate, with
# systemctl taken from PATH.
agent_running_hold() {
    local root="" unit now
    if [[ "$(id -u)" != "0" ]]; then
        [[ -n "${JOINERY_AGENT_HOLD_ROOT:-}" ]] || return 0
        root="${JOINERY_AGENT_HOLD_ROOT%/}"
    fi
    [[ -d "${root}/run/systemd/system" ]] || return 0
    unit="${root}/etc/systemd/system/joinery-agent.service"
    [[ -f "${unit}" ]] || return 0
    now="$(date -u '+%Y-%m-%d %H:%M:%S')"
    if ! systemctl is-enabled --quiet joinery-agent 2>/dev/null; then
        if systemctl enable --quiet joinery-agent 2>/dev/null; then
            echo "host converger: ${now} joinery-agent was not enabled, so nothing would start it after a reboot; enabled"
        else
            echo "host converger: ${now} joinery-agent is not enabled and could not be enabled" >&2
        fi
    fi
    if ! systemctl is-active --quiet joinery-agent 2>/dev/null; then
        if systemctl start joinery-agent 2>/dev/null; then
            echo "host converger: ${now} joinery-agent was not running; started"
        else
            echo "host converger: ${now} joinery-agent is not running and could not be started" >&2
        fi
    fi
}

# --- A quiet site runs nothing (specs/site_copy.md WP5) -----------------------
# While /etc/joinery/sites/<site>/state exists the site is a dormant copy or a
# source frozen for a switch-over. This is the one place the runner reads it,
# and it reads it first, whatever mode it was given: the quiet measures are
# asserted (_site_state.sh: the firewall rule, the web drop-in, no cron file,
# certbot's timer off, Postfix deferring) and nothing else runs - no installer,
# core or plugin, and no root request. Every minute the timer ticks, so a
# measure undone by hand is back within the minute. Once the state is gone, a
# run that finds its measures still in place clears them and converges as on
# any site. A machine has no site to be quiet.
#
# The tick is the converger's own entry, which install_host_converger.sh writes
# on a converging run. A site born quiet has never had one: a dormant copy in a
# container, whose first start is its first run (a machine's timer is made with
# the machine, before any site). So a quiet run that finds no entry installs it,
# from a root-owned file, and runs nothing else.
#
# The state file is looked for before the helper, and a quiet site whose tree
# lacks the helper (a copy restored from an older release, a damaged tree) runs
# nothing: the gate fails closed. Its home is the tree a copy's restore
# replaces, so a missing file must never read as a live site.
# (A fixture's /etc, JOINERY_SITE_STATE_ROOT, counts only when this is not root.)
QUIET_ETC="/etc"
[[ "$(id -u)" != "0" && -n "${JOINERY_SITE_STATE_ROOT:-}" ]] && QUIET_ETC="${JOINERY_SITE_STATE_ROOT%/}/etc"
if [[ "${MACHINE}" == "0" && ! -f "${TOOLS_DIR}/_site_state.sh" ]] \
   && [[ -e "${QUIET_ETC}/joinery/sites/${SITENAME}/state" ]]; then
    echo "host converger: ${SITENAME} is quiet, and ${TOOLS_DIR}/_site_state.sh is missing - nothing runs" >&2
    record_last "quiet-no-helper"
    exit 0
fi
if [[ "${MACHINE}" == "0" && -f "${TOOLS_DIR}/_site_state.sh" ]]; then
    # shellcheck source=_site_state.sh
    . "${TOOLS_DIR}/_site_state.sh"
    if site_state_init "${SITENAME}"; then
        QUIET_REASON="$(site_state_read)"
        if [[ -n "${QUIET_REASON}" ]]; then
            # No stamp while quiet: the first run after the state clears then
            # converges in full, with nothing about the release having changed.
            rm -f "${STAMP_FILE}" 2>/dev/null
            if [[ ! -e "${QUIET_ETC}/cron.d/joinery-host-converger" && ! -e "${QUIET_ETC}/systemd/system/joinery-host-converger.timer" ]]; then
                echo "host converger: ${SITENAME} is quiet and nothing ticks for it - installing its converger, and nothing else"
                if [[ "$(id -u)" != "0" ]] || { . "${TOOLS_DIR}/_tree_trust.sh" && joinery_file_is_trusted "${TOOLS_DIR}/install_host_converger.sh" root; }; then
                    bash "${TOOLS_DIR}/install_host_converger.sh" "${SITENAME}" "${SITE_ROOT}" || true
                fi
            fi
            if site_state_assert "${QUIET_REASON}"; then
                record_last "quiet-${QUIET_REASON}"
            else
                echo "host converger: ${SITENAME} is quiet (${QUIET_REASON}) and a measure did not hold - retried next run" >&2
                record_last "quiet-${QUIET_REASON}-incomplete"
            fi
            RUN_OVER=1
            exit 0
        elif site_state_leftovers; then
            echo "host converger: ${SITENAME} is no longer quiet - putting back what the quiet state held"
            site_state_clear || echo "host converger: WARNING - not everything came back; retried next run" >&2
        fi
    fi
fi

bind_tree_owner

# --- The data root (specs/one_data_root.md D3, D7) ---------------------------
# On a host that has one, everything that is data lives under /srv/joinery,
# and every installer below writes to services that keep their data there.
# While it is not mounted nothing runs, in any mode: a converge onto a missing
# data root restarts services on an empty directory of the root disk. A root
# run also keeps the data root's units and grows it when it is filling, which
# costs one df. A host with no data root (exit 2) carries on as it always has;
# a site container has none, its data being its volumes on the host's.
#
# The tool runs as root, so it must pass the check every installer does. One
# that does not, on a host that declares a data root, stops the run: the gate
# cannot be read without it.
DATA_ROOT_TOOL="${TOOLS_DIR}/joinery_data_root.sh"
DATA_ROOT_RC=2
if [[ -f "${DATA_ROOT_TOOL}" ]]; then
    if [[ "$(id -u)" != "0" ]]; then
        DATA_ROOT_RC=0
        bash "${DATA_ROOT_TOOL}" check >/dev/null || DATA_ROOT_RC=$?
    elif installer_is_trusted "${DATA_ROOT_TOOL}"; then
        DATA_ROOT_RC=0
        bash "${DATA_ROOT_TOOL}" tick || DATA_ROOT_RC=$?
    elif [[ -e /etc/joinery/data_root ]]; then
        echo "data root: ${DATA_ROOT_TOOL} is not a file this box would run, and this host has a data root - nothing runs" >&2
        DATA_ROOT_RC=1
    fi
fi
if [[ "${DATA_ROOT_RC}" == "1" ]]; then
    # An encrypted data root waiting for its key (specs/hosted_data_promise_disk_encryption.md
    # D1b) is said once a boot, not every minute: the unlock unit says the rest,
    # and the machine reports itself locked.
    if grep -q '^backing=luks-' /etc/joinery/data_root 2>/dev/null && [[ ! -e /dev/mapper/joinery-data ]]; then
        if [[ ! -e /run/joinery/converger-locked ]]; then
            echo "host installers: the data root is locked, waiting for its key - nothing runs until it opens"
            mkdir -p /run/joinery 2>/dev/null && : > /run/joinery/converger-locked 2>/dev/null || true
        fi
        record_last "data-root-locked"
        RUN_OVER=1
        exit 0
    fi
    echo "host installers: the data root is not ready - nothing runs until it is (joinery_data_root.sh status says why)" >&2
    record_last "data-root-not-ready"
    RUN_OVER=1
    exit 0
fi

# --- How long one installer took ---------------------------------------------
# Each installer is followed by a line of its own saying how long it took
# ("core installers: host_housekeeping.sh took 14.2s"), so a transcript says
# where a slow converge went without anyone timing it by hand. A line of its
# own, never added to the ok or WARNING line: the plane (JobResultProcessor)
# and every agent already out there (recipes/fail2ban.go) match those lines
# whole.
installer_clock() { date +%s.%N; }
installer_elapsed() {  # START (from installer_clock)
    awk -v a="$1" -v b="$(date +%s.%N)" 'BEGIN { d = b - a; if (d < 0) d = 0; printf "%.1fs", d }'
}

# --- One core installer, as the full run runs it -----------------------------
# The one body both the core loop and --only run, so the two cannot drift: the
# same refusal, the same two arguments (the name for an older installer that
# only reads argument one, the resolved root for one that can use it - an
# off-convention site is only correct if the second survives the call), the
# same transcript lines, and the same contract that a failing installer is
# reported and never turns into a non-zero exit.
run_core_installer() {
    local name="$1" path="${TOOLS_DIR}/$1"
    if [[ ! -f "${path}" ]]; then
        echo "core installers: ${name} missing - skipping" >&2
        return 0
    fi
    if ! installer_is_trusted "${path}"; then
        CONVERGE_OUTCOME="installer-refused"
        return 0
    fi
    echo "core installers: running ${name}"
    local -a installer_args=("${SITENAME}" "${SITE_ROOT}")
    # A host installer is told the mode, not a site name: --machine ROOT.
    [[ "${MACHINE}" == "0" ]] || installer_args=(--machine "${SITE_ROOT}")
    local t0
    t0="$(installer_clock)"
    if bash "${path}" "${installer_args[@]}"; then
        echo "core installers: ${name}: ok"
    else
        echo "core installers: WARNING - ${name} failed" >&2
        CONVERGE_OUTCOME="installer-failed"
    fi
    echo "core installers: ${name} took $(installer_elapsed "${t0}")"
}

# --- --only: that installer, and nothing else --------------------------------
# The lock is held and the tree is the owner's; that is all a single installer
# needs. No stamp and no last-run record, because neither describes a run
# that converged the host; no entry-point refresh, no permissions sweep, no
# secrets, no key file, no plugin installers, no root requests. The caller
# (an agent word with a compiled constant for the name) reads the transcript
# and verifies the aspect it asked for, never this exit code.
read_active_plugins() {
    php -r '
        $config = file_get_contents($argv[1]);
        $val = function ($key) use ($config) {
            return preg_match("/settings\[.".$key.".\]\s*=\s*.([^\x27\"]*)/", $config, $m) ? $m[1] : "";
        };
        $name = $val("dbname");
        $user = $val("dbusername");
        $pass = $val("dbpassword");
        $host = $val("dbhost") ?: "localhost";
        if ($name === "" || $user === "") { fwrite(STDERR, "no-db-config\n"); exit(3); }
        try {
            $pdo = new PDO("pgsql:host={$host};dbname={$name}", $user, $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
            // plg_active is the switch every loader reads; plg_status is a
            // lifecycle note that can say "stale" while the plugin runs.
            $q = $pdo->query("SELECT plg_name FROM plg_plugins WHERE plg_active = 1 ORDER BY plg_name");
            foreach ($q->fetchAll(PDO::FETCH_NUM) as $row) {
                echo $row[0] . "\n";
            }
        } catch (Exception $e) {
            fwrite(STDERR, "db-unreachable\n");
            exit(3);
        }
    ' "${CONFIG_FILE}" 2>/dev/null
}

# One plugin's declared host_installer: resolved through its own plugin.json,
# refused when the path escapes the plugin directory, when root did not put it
# there, or when it is not the release's own copy. The one body the full run and
# --only-plugin share, so the two cannot drift.
# Is PLUGIN still active? Asked just before its installer runs, since the list
# the run works through was read when it began. A gate's fixture tree has no
# database: it names what is active now in JOINERY_ACTIVE_PLUGINS_NOW, or
# leaves the run's list standing. A database that cannot be read now leaves
# the run's list standing too.
plugin_still_active() {
    local now
    if [[ -n "${JOINERY_ACTIVE_PLUGINS_NOW:-}" ]]; then
        now="${JOINERY_ACTIVE_PLUGINS_NOW}"
    elif [[ -n "${JOINERY_ACTIVE_PLUGINS:-}" ]]; then
        return 0
    elif ! now="$(read_active_plugins)"; then
        return 0
    fi
    grep -qxF -- "$1" <<< "${now}"
}

# --- The record of each plugin's last install run ----------------------------
# The Plugins page says, per plugin, what its installer did last time and
# shows the output (plugin_installer_from_the_browser.md D2):
# cache/plugin_installers/<plugin>.json and logs/plugin_installers/<plugin>.log,
# root writes and the pool reads, the arrangement of root-request transcripts.
# Every run writes them, however it was started. The log is written as .tmp and
# moved into place, so a daemon the last run left holding its descriptor writes
# into the old file, never at an offset in the new one.
# PLUGIN_RECORD_DIR and PLUGIN_LOG_DIR are declared with the site state directory above.

# The names this pass ran, and how each went: a root request for one of them
# copies that run instead of installing a second time.
declare -A PASS_OUTCOME=()

# Root's directories (fix_permissions.sh pins them out of the data-set sweep).
# A box that ran before the pin may have left them the web user's, and a link
# planted at a .tmp name would have root write, chown and chmod through it; so
# they are taken back first, and every .tmp is removed before it is written
# (plugin_record_tmp). Once the directory is root's 750, nothing else can put
# a name in it.
plugin_record_dirs() {
    [[ -n "${PLUGIN_RECORD_DIR}" && -n "${PLUGIN_LOG_DIR}" ]] || return 1
    mkdir -p "${PLUGIN_RECORD_DIR}" "${PLUGIN_LOG_DIR}" 2>/dev/null || return 1
    if [[ -z "${SITE_STATE_DIR}" ]]; then
        # A fixture's directories; root's were made with their modes by ensure_site_state_dir.
        chown root:www-data "${PLUGIN_RECORD_DIR}" "${PLUGIN_LOG_DIR}" 2>/dev/null || true
        chmod 750 "${PLUGIN_RECORD_DIR}" "${PLUGIN_LOG_DIR}" 2>/dev/null || true
    fi
}

# A fresh .tmp: whatever is at the name (a planted link) is removed, never
# followed.
plugin_record_tmp() {
    rm -f -- "$1" 2>/dev/null
    : > "$1" 2>/dev/null
}

plugin_record_publish() {
    chown root:www-data "$1" 2>/dev/null || true
    chmod 640 "$1" 2>/dev/null || true
    mv -f "$1" "$2" 2>/dev/null || true
}

# PLUGIN INSTALLER_REL STARTED OUTCOME EXIT_CODE [REASON] - after the log is in place.
plugin_record_write() {
    local rec="${PLUGIN_RECORD_DIR}/$1.json"
    plugin_record_tmp "${rec}.tmp" || return 0
    php -r '
        echo json_encode([
            "plugin" => $argv[1], "installer" => $argv[2],
            "started_at" => $argv[3], "finished_at" => gmdate("Y-m-d\TH:i:s\Z"),
            "outcome" => $argv[4], "exit_code" => (int)$argv[5],
            "release" => trim((string)@file_get_contents($argv[6])),
            "reason" => mb_substr(trim((string)($argv[7] ?? "")), 0, 240),
        ], JSON_UNESCAPED_SLASHES) . "\n";
    ' "$1" "$2" "$3" "$4" "$5" "${PUBLIC_HTML}/VERSION" "${6:-}" > "${rec}.tmp" 2>/dev/null \
        || { rm -f "${rec}.tmp"; return 0; }
    plugin_record_publish "${rec}.tmp" "${rec}"
}

# A run that stopped before its installer: the reason goes to stderr, as it
# always has, and into the log, so the page and a request's transcript say why.
# PLUGIN INSTALLER_REL STARTED OUTCOME REASON
plugin_record_refusal() {
    INSTALLER_OUTCOME="$4"
    PASS_OUTCOME["$1"]="$4"
    [[ -n "$5" ]] && printf '%s\n' "$5" >&2
    [[ "${MACHINE}" == "0" ]] || return 0
    plugin_record_dirs || return 0
    local log="${PLUGIN_LOG_DIR}/$1.log"
    plugin_record_tmp "${log}.tmp" || return 0
    printf '%s\n' "${5:-plugin installers: $1: $4}" > "${log}.tmp" 2>/dev/null || return 0
    plugin_record_publish "${log}.tmp" "${log}"
    plugin_record_write "$1" "$2" "$3" "$4" 2
}

# Always returns 0, so a full run never exits non-zero for one plugin; how the
# run went is INSTALLER_OUTCOME: ok, failed, refused-untrusted,
# refused-unsigned, missing, or inactive (switched off since the run began),
# and empty when the plugin declares no installer at all.
run_one_plugin_installer() {
    local PLUGIN="$1" MANIFEST INSTALLER_REL INSTALLER STARTED REASON LOG
    INSTALLER_OUTCOME=""
    # The name is a path segment below. The full run reads it from a database
    # row (plg_name), which the web user writes, so it is held to the same
    # shape here as at the other two entry points, whoever called
    # (specs/shell_command_audit.md A7).
    if [[ ! "${PLUGIN}" =~ ^[a-z][a-z0-9_]{1,49}$ ]]; then
        echo "plugin installers: '${PLUGIN:0:60}' is not a plugin name - skipped" >&2
        return 0
    fi
    MANIFEST="${PUBLIC_HTML}/plugins/${PLUGIN}/plugin.json"
    [[ -f "${MANIFEST}" ]] || return 0

    # Extract the host_installer path; php-cli is always present on a
    # Joinery host and is the only reliable JSON parser we can assume.
    INSTALLER_REL="$(php -r '
        $m = json_decode(file_get_contents($argv[1]), true);
        echo isset($m["host_installer"]) && is_string($m["host_installer"]) ? $m["host_installer"] : "";
    ' "${MANIFEST}" 2>/dev/null || true)"
    [[ -n "${INSTALLER_REL}" ]] || return 0

    INSTALLER="${PUBLIC_HTML}/plugins/${PLUGIN}/${INSTALLER_REL}"
    STARTED="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

    # Refuse path escapes (host_installer must stay inside the plugin dir).
    case "$(realpath -m "${INSTALLER}")" in
        "$(realpath -m "${PUBLIC_HTML}/plugins/${PLUGIN}")"/*) : ;;
        *)
            plugin_record_refusal "${PLUGIN}" "${INSTALLER_REL}" "${STARTED}" refused-untrusted \
                "plugin installers: ${PLUGIN}: host_installer escapes plugin directory - refused"
            return 0
            ;;
    esac

    if [[ ! -f "${INSTALLER}" ]]; then
        plugin_record_refusal "${PLUGIN}" "${INSTALLER_REL}" "${STARTED}" missing \
            "plugin installers: ${PLUGIN}: declared installer missing (${INSTALLER_REL}) - skipping"
        return 0
    fi

    if ! REASON="$(installer_is_trusted "${INSTALLER}" 2>&1)"; then
        CONVERGE_OUTCOME="installer-refused"
        plugin_record_refusal "${PLUGIN}" "${INSTALLER_REL}" "${STARTED}" refused-untrusted "${REASON}"
        return 0
    fi

    # Who built it. Ownership says root put it there; the signature says we
    # did. An unsigned plugin (installed on the owner's acknowledgement) keeps
    # its files and its row, and never gets a script run as root out of it.
    if ! REASON="$(plugin_package_verified "${PLUGIN}" 2>&1)"; then
        plugin_record_refusal "${PLUGIN}" "${INSTALLER_REL}" "${STARTED}" refused-unsigned "${REASON}"
        return 0
    fi

    if ! plugin_still_active "${PLUGIN}"; then
        echo "plugin installers: ${PLUGIN}: switched off since this run began - skipped"
        INSTALLER_OUTCOME="inactive"
        PASS_OUTCOME["${PLUGIN}"]="inactive"
        return 0
    fi

    echo "plugin installers: ${PLUGIN}: running ${INSTALLER_REL}"
    # To a file, never through a pipe: an installer may leave a daemon holding
    # stdout, and a pipe it holds never closes. The file is then put in place
    # and copied to this run's stdout, where its lines always appeared.
    LOG="/dev/null"
    if [[ "${MACHINE}" == "0" ]] && plugin_record_dirs; then
        LOG="${PLUGIN_LOG_DIR}/${PLUGIN}.log"
        plugin_record_tmp "${LOG}.tmp" || LOG="/dev/null"
    fi
    local rc=0 t0
    t0="$(installer_clock)"
    if [[ "${LOG}" == "/dev/null" ]]; then
        bash "${INSTALLER}" || rc=$?
    else
        bash "${INSTALLER}" > "${LOG}.tmp" 2>&1 || rc=$?
        plugin_record_publish "${LOG}.tmp" "${LOG}"
        cat "${LOG}" 2>/dev/null || true
    fi
    local REFUSAL="" took
    took="$(installer_elapsed "${t0}")"
    if (( rc == 0 )); then
        INSTALLER_OUTCOME="ok"
        echo "plugin installers: ${PLUGIN}: ok"
    elif (( rc == INSTALLER_REFUSED_EXIT )); then
        # The installer declined to install here (a server too small for it,
        # a site it does not serve) and said why on its last line. Not a
        # failure of the converge: the plugin is simply not available here.
        INSTALLER_OUTCOME="refused"
        if [[ "${LOG}" != "/dev/null" ]]; then
            REFUSAL="$(grep -v '^[[:space:]]*$' "${LOG}" 2>/dev/null | tail -n 1 | cut -c1-240)"
        fi
        echo "plugin installers: ${PLUGIN}: refused here${REFUSAL:+ - ${REFUSAL}}"
    else
        INSTALLER_OUTCOME="failed"
        echo "plugin installers: WARNING - ${PLUGIN} installer failed; its services may be down." >&2
        CONVERGE_OUTCOME="installer-failed"
    fi
    echo "plugin installers: ${PLUGIN} took ${took}"
    PASS_OUTCOME["${PLUGIN}"]="${INSTALLER_OUTCOME}"
    [[ "${LOG}" == "/dev/null" ]] || plugin_record_write "${PLUGIN}" "${INSTALLER_REL}" "${STARTED}" "${INSTALLER_OUTCOME}" "${rc}" "${REFUSAL}"
}

if [[ -n "${ONLY_INSTALLER}" ]]; then
    run_core_installer "${ONLY_INSTALLER}"
    RUN_OVER=1
    exit 0
fi

# --- --only-plugin: that plugin's installer, and nothing else -----------------
if [[ -n "${ONLY_PLUGIN}" ]]; then
    if [[ -n "${JOINERY_ACTIVE_PLUGINS:-}" ]]; then
        ACTIVE_PLUGINS="${JOINERY_ACTIVE_PLUGINS}"
    elif ! ACTIVE_PLUGINS="$(read_active_plugins)"; then
        echo "plugin installers: could not read the site database - skipping" >&2
        exit 0
    fi
    if ! printf '%s\n' ${ACTIVE_PLUGINS} | grep -qxF "${ONLY_PLUGIN}"; then
        echo "plugin installers: ${ONLY_PLUGIN}: not an active plugin here - refused" >&2
        exit 0
    fi
    # The declared value, resolved once, the way run_one_plugin_installer
    # reads it: a key with an empty value declares nothing (review B12).
    ONLY_REL=""
    if [[ -f "${PUBLIC_HTML}/plugins/${ONLY_PLUGIN}/plugin.json" ]]; then
        ONLY_REL="$(php -r '
            $m = json_decode(file_get_contents($argv[1]), true);
            echo isset($m["host_installer"]) && is_string($m["host_installer"]) ? $m["host_installer"] : "";
        ' "${PUBLIC_HTML}/plugins/${ONLY_PLUGIN}/plugin.json" 2>/dev/null || true)"
    fi
    if [[ -z "${ONLY_REL}" ]]; then
        echo "plugin installers: ${ONLY_PLUGIN}: declares no host_installer - refused" >&2
        exit 0
    fi
    run_one_plugin_installer "${ONLY_PLUGIN}"
    RUN_OVER=1
    exit 0
fi

# --- Keep the root timer's entry point current -------------------------------
# The converger's timer runs a root-owned copy of this script from
# /usr/local/sbin, so that nobody who can write the tree can choose what root
# starts (specs/read_only_tree.md). Something has to carry a new release's
# runner into that copy, and it has to be something that works from a copy that
# is already stale - which rules out the installer, since the copy finds the
# installer through the site and a copy that cannot do that cannot repair
# itself. This is that something, and it is not reached with a tree the web user
# could have written (tree_refusal).
refresh_converger_entry() {
    # Overridable for a test only; the timer's unit names the real path and
    # nothing in the environment of a root timer sets this.
    local entry="${JOINERY_CONVERGER_ENTRY:-/usr/local/sbin/joinery-host-converger}"
    local source="${TOOLS_DIR}/_plugin_installers_start.sh"

    [[ "$(id -u)" == "0" ]] || return 0
    [[ -f "${source}" ]] || return 0
    [[ -x "${entry}" ]] || return 0          # first install is the installer's job
    cmp -s "${source}" "${entry}" && return 0

    # Only from a file this box would be willing to run. Refusing here is the
    # difference between "root runs the deployed release" and "root runs
    # whatever last landed in the tree".
    installer_is_trusted "${source}" || {
        echo "converger entry: refusing to refresh from an untrusted ${source}" >&2
        return 0
    }

    if install -o root -g root -m 755 "${source}" "${entry}" 2>/dev/null; then
        echo "converger entry: refreshed ${entry} from the deployed release"
        CONVERGER_ENTRY_REFRESHED="${entry}"
    else
        echo "converger entry: WARNING - could not refresh ${entry}" >&2
    fi
}

# --- The permissions the deployed release expects -----------------------------
# The rollout depends on this: a self-hosted box takes the new code through the
# browser upgrade, still as the web user, and the ownership model only arrives
# when something runs fix_permissions.sh as root. Without it the data set keeps
# whatever modes it had (uploads readable by every local account), and
# config/tree_owner is never written, so the root actor has no recorded answer
# to who owns this tree.
#
# On every tick, quiet or converging, before the stamp decides anything else:
# this is what holds the tree and the data set at their modes and owners within
# a minute of anything changing them. It costs a find over the tree, and it
# corrects only what is already wrong.
#
# The mode is derived, not assumed. Reading it off public_html is safe here,
# since a tree the web user owns never gets this far (tree_refusal): on a node
# that means root, and --production; on a developer box it is the developer's
# account, and --dev keeps it there. Guessing --production on a developer box
# would hand the whole checkout to root, which is exactly what happened the
# first time this was tried.
apply_tree_permissions() {
    [[ "${WHEN_CHANGED}" == "1" ]] || return 0
    [[ "${MACHINE}" == "0" ]] || return 0            # a bundle has no tree to permission
    [[ "$(id -u)" == "0" ]] || return 0

    local script="${TOOLS_DIR}/fix_permissions.sh"
    [[ -f "${script}" ]] || return 0
    if ! installer_is_trusted "${script}"; then
        echo "permissions: WARNING - fix_permissions.sh was refused (see 'installer refused' above), so nothing holds the tree; it may be writable by the web user" >&2
        permissions_failed
        return 0
    fi

    local owner mode
    owner="$(stat -c '%U' "${PUBLIC_HTML}" 2>/dev/null || echo root)"
    if [[ "${owner}" == "root" ]]; then
        mode="--production"
    else
        mode="--dev"
    fi

    local why
    if why="$(bash "${script}" "${SITENAME}" "${mode}" 2>&1 >/dev/null)"; then
        echo "permissions: applied ${mode} (tree owner ${owner})"
        rm -f -- "${PERMISSIONS_FAILED_FILE}" 2>/dev/null || true
    else
        # The reason, not only the fact: the last lines of the script's stderr.
        why="$(printf '%s' "${why}" | tail -3 | tr '\n' ' ')"
        echo "permissions: WARNING - fix_permissions.sh ${mode} failed; the tree may still be writable by the web user${why:+ - ${why}}" >&2
        permissions_failed
    fi
}

# --- The per-site secrets that live in config/ -------------------------------
# config/ belongs to the tree owner: the pool reads what it needs and creates
# nothing there, because directory write is enough to unlink Globalvars_site.php
# and leave a different one in its place. So the first-use mints that used to
# happen inside a web request happen here, as root
# (specs/read_only_tree.md). Each is idempotent and refuses to overwrite - a key
# that already exists is the one this site's data was encrypted with.
if [[ "${MACHINE}" == "1" ]]; then
    : # a machine with no site has no site secrets to mint
elif [[ -f "${TOOLS_DIR}/_config_secrets.sh" ]]; then
    # shellcheck source=_config_secrets.sh
    . "${TOOLS_DIR}/_config_secrets.sh"
    if [[ "$(id -u)" == "0" ]]; then
        joinery_mint_site_secrets "${SITE_ROOT}"
    fi
else
    echo "config secrets: _config_secrets.sh missing - keys will not be minted" >&2
fi

# --- The release verification key (specs/package_signing.md WP1) -------------
# Every tick, because it is one file read. The writer is shared with
# _site_init.sh, which needs the key before a fresh site installs its plugin
# bundle. A machine has no config/; the agent holds the key there.
if [[ "${MACHINE}" == "0" ]]; then
    if [[ -f "${TOOLS_DIR}/_host_files.sh" ]]; then
        # shellcheck source=_host_files.sh
        . "${TOOLS_DIR}/_host_files.sh"
        host_files_write_release_verify_keys "${SITE_ROOT}"
    else
        echo "release key: _host_files.sh missing from ${TOOLS_DIR} - config/release_verify_keys not checked" >&2
    fi
fi

# Only here, below installer_is_trusted() and below bind_tree_owner. Bash resolves a function at CALL
# time, so calling this above the definition was `command not found` — rc 127,
# which the guard read as "untrusted", and the copy never refreshed. A stale
# copy then stayed stale for good.
refresh_converger_entry
# This run is the copy just replaced: the rest of it is the old release's,
# and the stamp below would mark the new release converged by the old one's
# installer list, so an installer the new release adds would wait for the
# daily run. The new copy runs instead, once, with the same arguments.
if [[ -n "${CONVERGER_ENTRY_REFRESHED:-}" && -z "${JOINERY_CONVERGER_REEXEC:-}" ]] \
   && [[ "$(readlink -f "${BASH_SOURCE[0]}")" == "$(readlink -f "${CONVERGER_ENTRY_REFRESHED}")" ]]; then
    echo "converger entry: running the refreshed copy"
    JOINERY_CONVERGER_REEXEC=1 exec /bin/bash "${CONVERGER_ENTRY_REFRESHED}" "${CALLED_WITH[@]+"${CALLED_WITH[@]}"}"
fi
apply_tree_permissions

# --- The host converger's stamp (--when-changed) ------------------------------
# What a run converges is a function of the deployed release, this runner and
# the installers it ships, and which plugins are active. Hash those; when the
# hash matches the last run's and that run is under a day old, there is
# nothing to do and the tick costs a few file reads. Where the stamp lives is
# declared with the converge record, above.

# The active plugins as the hash reads them, one per line: the list a gate's
# fixture names (JOINERY_ACTIVE_PLUGINS, as the plugin loop reads it; nothing in
# a root timer's environment sets it), otherwise the site database's.
active_plugins_for_hash() {
    if [[ -n "${JOINERY_ACTIVE_PLUGINS:-}" ]]; then
        printf '%s\n' ${JOINERY_ACTIVE_PLUGINS}
    else
        read_active_plugins
    fi
}

# Which PHP-FPM versions are on this machine, by the two paths housekeeping's
# php_fpm_here reads. JOINERY_PHP_ROOT is a gate's fixture; nothing in a root
# timer's environment sets it.
php_fpm_versions_for_hash() {
    ls -d "${JOINERY_PHP_ROOT:-}"/usr/sbin/php-fpm* "${JOINERY_PHP_ROOT:-}"/usr/lib/systemd/system/php*-fpm.service 2>/dev/null \
        | grep -E '/(php-fpm[0-9]+\.[0-9]+|php[0-9]+\.[0-9]+-fpm\.service)$' || true
}

# Is apt or dpkg at work on this machine? unattended-upgrade is found by its
# command line: its process name, cut to 15 characters, is also that of its
# shutdown helper, which always runs. JOINERY_PACKAGE_RUN (yes or no) is a
# gate's fixture; nothing in a root timer's environment sets it.
package_run_under_way() {
    case "${JOINERY_PACKAGE_RUN:-}" in yes) return 0 ;; no) return 1 ;; esac
    pgrep -x 'apt-get|apt|dpkg|aptitude' >/dev/null 2>&1 \
        || pgrep -f 'unattended-upgrade( |$)' >/dev/null 2>&1
}

converge_hash() {
    {
        # What "the release changed" means here: a site's VERSION, or the
        # bundle's stamp beside the tree (bundle.go bundleStampPath).
        if [[ "${MACHINE}" == "1" ]]; then
            cat "${SITE_ROOT}.version" 2>/dev/null
        else
            cat "${PUBLIC_HTML}/VERSION" 2>/dev/null
        fi
        # Every script this runner executes or sources, and the vhost
        # templates render_vhost.sh applies: a change to any of them is a
        # reason to converge, not something to wait a day for.
        cat "${TOOLS_DIR}"/*.sh "${TOOLS_DIR}"/default_*.conf "${TOOLS_DIR}"/vhost_history/*.conf 2>/dev/null
        # Owner and mode decide whether a script is trusted to run at all
        # (installer_is_trusted): mending a refused one is a reason to run.
        stat -c '%U %a %n' "${TOOLS_DIR}"/*.sh 2>/dev/null
        for m in "${PUBLIC_HTML}"/plugins/*/plugin.json; do [[ -f "${m}" ]] && cat "${m}"; done
        # A sandboxed plugin's manifest: one arriving or leaving is a change.
        for m in "${PUBLIC_HTML}"/plugins/*/manifest.json; do [[ -f "${m}" ]] && cat "${m}"; done
        echo "${ACTIVE_PLUGINS_FOR_HASH:-}"
        # A PHP installed, removed or put back: housekeeping writes its fence,
        # pool size and status listener, or takes ours out of what it left.
        php_fpm_versions_for_hash
        # Which database user each site here signs in as: a site moved off
        # postgres (site_db_role.sh) is what lets host housekeeping switch root
        # to peer sign-in (_pg_admin.sh), so that edit converges within the
        # minute. The user lines only, never a password.
        grep -h "settings\['dbusername" /var/www/html/*/config/Globalvars_site.php 2>/dev/null
    } | sha256sum | cut -d' ' -f1
}

# --- Declared PHP extensions (root only) -------------------------------------
# Covers plugins installed after the site image was built, whose
# requires.extensions the image-build resolver never saw. Cheap when nothing
# is missing: dpkg checks only, no apt update.
#
# A package dpkg wants installed is present unless it is absent: installed, or
# in the middle of a package run that is changing it (unpacked, half-configured,
# half-installed, triggers-*), or held. One being upgraded reads "unpacked" for
# a moment and is not missing; reading it as missing ran apt-get update in the
# middle of that upgrade (fleet_security_patching WP3, the lost .deb). Absent is
# not-installed, or removed with its config left (config-files): `dpkg -s` exits
# 0 for that one though its files are gone.
pkg_installed() {
    [[ -n "${1:-}" ]] || return 1
    dpkg-query -W -f='${Status}' "$1" 2>/dev/null \
        | grep -Eq '^(install|hold) [a-z]+ (installed|unpacked|half-configured|half-installed|triggers-awaited|triggers-pending)$'
}

RESOLVER="${PUBLIC_HTML}/utils/list_dependencies.php"
if [[ -f "${RESOLVER}" ]] && [[ "$(id -u)" == "0" ]] && command -v php >/dev/null 2>&1; then
    # What the deployed code refuses comes off first (ImageMagick): this tick is
    # how a node that already had it loses it, within a minute of the new code
    # (specs/imagemagick_package_removal.md WP2).
    if [[ -f "${TOOLS_DIR}/_remove_refused_packages.sh" ]]; then
        bash "${TOOLS_DIR}/_remove_refused_packages.sh" "${PUBLIC_HTML}" 2>&1 | sed 's/^/plugin installers: /' || true
    fi
    APT_UPDATED=0
    while read -r SPEC; do
        [[ -n "${SPEC}" ]] || continue
        PRIMARY="${SPEC%%|*}"
        FALLBACK="${SPEC##*|}"
        if pkg_installed "${PRIMARY}" || pkg_installed "${FALLBACK}"; then
            continue
        fi
        # apt waits for the package lock rather than failing at once: an upgrade
        # and this converger run apt-get at the same moment (_install_declared_dependencies.sh).
        if [[ "${APT_UPDATED}" == "0" ]]; then
            apt-get -o DPkg::Lock::Timeout=300 update -qq >/dev/null 2>&1 || true
            APT_UPDATED=1
        fi
        if apt-get -o DPkg::Lock::Timeout=300 install -y "${PRIMARY}" >/dev/null 2>&1 \
            || apt-get -o DPkg::Lock::Timeout=300 install -y "${FALLBACK}" >/dev/null 2>&1; then
            echo "plugin installers: installed declared package ${PRIMARY}"
        else
            echo "plugin installers: WARNING - could not install ${PRIMARY} (or ${FALLBACK})" >&2
        fi
    # 9>&-: the resolver is a site script, and one that loads the site goes on
    # as the web server's user (RootEntry), who is never handed the runner lock.
    done < <(php "${RESOLVER}" --apt 2>/dev/null 9>&- || true)
    # The downloads are spent; nothing else clears them in a site container,
    # whose image runs no daily apt job (Dockerfile.template).
    [[ "${APT_UPDATED}" == "0" ]] || apt-get -q clean >/dev/null 2>&1 || true
fi

# --- Carry out queued root requests ------------------------------------------
# The PHP pool cannot write the code tree, so the operator actions that used to
# do so from inside a web request - the upgrade, plugin and theme installs, the
# agent-files and docs editors - are queued as small JSON files and carried out
# here (specs/read_only_tree.md).
#
# What crosses is a NAME. `kind` is matched against a fixed list below; the
# arguments stay in the file and are read by the PHP that acts on them, so
# nothing a web request wrote becomes a shell word - with three exceptions,
# run_plugin_installer, run_plugin_remover and host_helper, the kinds this
# loop carries out itself. host_helper is described at run_host_helper_request.
# Each of the first two reads exactly one field, `plugin`, and uses it only after it
# matches ^[a-z][a-z0-9_]{1,49}$ and names, for the installer, an active
# plugin with a host_installer, or, for the remover, a plugin whose row the
# dispatcher reads as uninstalled; it is then one quoted word, and everything
# else (the script, its trust, its signature) comes from the root-owned tree,
# as in the daily pass. A forged request can make an install happen sooner, or
# ask for a removal the dispatcher refuses; it cannot change what runs.
# (plugin_installer_from_the_browser.md D1; plugin_host_removal.md D6.)
#
# One at a time, oldest first: these are installs and upgrades, and two of them
# at once on one machine is not a thing anybody wants to debug.
# The exit code recorded against a request no run ever finished. 75 is
# EX_TEMPFAIL: it is not an exit code any handler produces, and it is a number,
# which is what the page reads.
REQUEST_ABANDONED_CODE=75

# The one field a run_plugin_installer request is read for. Empty when the
# file is not a request or the field is not a string.
plugin_request_name() {
    php -r '
        $r = json_decode(file_get_contents($argv[1]), true);
        $a = is_array($r) && isset($r["args"]) && is_array($r["args"]) ? $r["args"] : [];
        echo isset($a["plugin"]) && is_string($a["plugin"]) ? $a["plugin"] : "";
    ' "$1" 2>/dev/null || true
}

# Carries out one run_plugin_installer request, its output going to the
# request's transcript. ACTIVE is the active set, already read. Returns the
# request's exit code: 0 ok, 1 the installer failed, 2 nothing ran.
# This pass's plugin loop has almost always run the installer already (a
# queued request is what started the pass); then the run is copied, not
# repeated, so one click never restarts a plugin's services twice.
run_plugin_installer_request() {
    local name="$1" active="$2" rel
    if [[ ! "${name}" =~ ^[a-z][a-z0-9_]{1,49}$ ]]; then
        echo "run_plugin_installer: the request names no plugin this box could have - refused"
        return 2
    fi
    if ! grep -qxF -- "${name}" <<< "${active}"; then
        echo "run_plugin_installer: ${name} is not an active plugin here - nothing ran"
        return 2
    fi
    rel=""
    if [[ -f "${PUBLIC_HTML}/plugins/${name}/plugin.json" ]]; then
        rel="$(php -r '
            $m = json_decode(file_get_contents($argv[1]), true);
            echo isset($m["host_installer"]) && is_string($m["host_installer"]) ? $m["host_installer"] : "";
        ' "${PUBLIC_HTML}/plugins/${name}/plugin.json" 2>/dev/null || true)"
    fi
    if [[ -z "${rel}" ]]; then
        echo "run_plugin_installer: ${name} declares no host_installer - nothing ran"
        return 2
    fi

    if [[ -n "${PASS_OUTCOME[${name}]+set}" ]]; then
        INSTALLER_OUTCOME="${PASS_OUTCOME[${name}]}"
        echo "run_plugin_installer: ${name}'s installer ran in this pass of the host converger; its output:"
        if [[ -s "${PLUGIN_LOG_DIR}/${name}.log" ]]; then
            cat "${PLUGIN_LOG_DIR}/${name}.log"
        else
            echo "(the installer printed nothing)"
        fi
    else
        run_one_plugin_installer "${name}" 2>&1
    fi
    case "${INSTALLER_OUTCOME}" in
        ok)     return 0 ;;
        failed) return 1 ;;
        *)      echo "run_plugin_installer: ${name}: ${INSTALLER_OUTCOME:-nothing ran}"; return 2 ;;
    esac
}

# Carries out one run_plugin_remover request (plugin_host_removal.md D6): the
# uninstall moment of a plugin that declares a host_remover. The dispatcher is
# asked first whether the plugin may be removed at all (--check: the row says
# uninstalled and not active, the manifest not is_system, a real directory
# under plugins/; the same checks remove_plugin asks, so the two kinds cannot
# drift); then the declared remover runs through run_one_plugin_remover, under
# the installer's trust and signature checks; then the directory goes through
# the dispatcher again (--remover-ran), the path remove_plugin takes. A remover
# that left something keeps the directory, so Run removal again can finish the
# job once the cause is fixed. Returns the request's exit code: 0 done, 1 the
# remover or the removal failed, 2 refused with nothing run.
run_plugin_remover_request() {
    local name="$1" id="$2" rc=0
    if [[ ! "${name}" =~ ^[a-z][a-z0-9_]{1,49}$ ]]; then
        echo "run_plugin_remover: the request names no plugin this box could have - refused"
        return 2
    fi
    php "${PUBLIC_HTML}/utils/root_request.php" run_plugin_remover "--request=${id}" --check 2>&1 || rc=$?
    case "${rc}" in
        0) ;;
        3) echo "run_plugin_remover: plugins/${name} is already gone - done"; return 0 ;;
        *) echo "run_plugin_remover: ${name}: refused before anything ran (above)"; return 2 ;;
    esac
    REMOVERS_LEFT=""
    run_one_plugin_remover "${name}" 2>&1
    case "${REMOVER_OUTCOME}" in
        ok)   ;;
        none) echo "run_plugin_remover: ${name} declares no host remover; its files go" ;;
        *)
            echo "run_plugin_remover: ${name}: the remover left something behind (${REMOVER_OUTCOME}); plugins/${name} is kept so the removal can be run again"
            return 1
            ;;
    esac
    rc=0
    php "${PUBLIC_HTML}/utils/root_request.php" run_plugin_remover "--request=${id}" --remover-ran 2>&1 || rc=$?
    (( rc == 0 )) || return 1
    return 0
}

# --- host_helper: one of the plugins' root helpers, run for the web side -------
# (specs/php_service_sandbox.md D3.) A PHP service that may not gain
# privileges cannot use sudo, so the few root helpers a plugin's pages call
# are asked for here. The request names a helper, gives its words, and may
# carry text for its standard input.
#
# Root decides what that means. The table below is the whole list: which
# helpers, and which first word each may be given. It is what the helpers'
# sudo rules held, without `remove` (a removal is run_plugin_remover's). A
# helper not in the table, a first word not in its list, or any word outside
# the pattern is refused with exit 2 and nothing run. The pattern is a letter
# or digit first, then letters, digits and . _ : , - only: no word can be an
# option, a path or shell syntax, and each becomes one quoted argument. The
# helpers check their arguments again themselves, as they always have.
#
# The helper runs from /usr/local/sbin, and only when the file there is
# root's own and nobody else's to write. Its output is the request's
# transcript, which the web user reads: a helper prints nothing secret (a
# public key, a certificate request, status lines).
HOST_HELPER_DIR="${JOINERY_HOST_HELPER_DIR:-/usr/local/sbin}"
HOST_HELPER_WORD_RE='^[A-Za-z0-9][A-Za-z0-9._:,-]{0,252}$'
HOST_HELPER_MAX_WORDS=8
HOST_HELPER_MAX_STDIN=65536
HOST_HELPER_TIMEOUT=600
# The helpers whose verb is followed by more words; every other takes one word.
HOST_HELPER_MORE_WORDS="joinery-mail-gateway"

# The first words a helper may be given, or "-" for a helper that takes no
# verb and exactly one word (a domain). Fails for a helper not in the table.
host_helper_verbs() {
    case "$1" in
        joinery-dkim-add|joinery-dkim-remove) echo "-" ;;
        joinery-mail-listener)                echo "on off" ;;
        joinery-mail-gateway)                 echo "on off status csr install-cert" ;;
        office-editor-ctl)                    echo "off" ;;
        *) return 1 ;;
    esac
}

# Carries out one host_helper request, its output going to the request's
# transcript. FILE is the request, already root's (in running/). Returns the
# helper's own exit code, or 2 when the request was refused and nothing ran.
#
# HELPER_SWITCHED_OFF: this run carried out the off a plugin sends as it is
# switched off, whose host part its installer puts back (HELPERS_OFF_WITH_PLUGIN).
# Not the mail listener's or the mail gateway's: each follows a switch of its
# own, which no installer turns on again. The site saves that the plugin is off
# only after it has the answer, and an off that waited behind an upgrade can run
# after the plugin is back on, so what this run knows of which plugins are on may
# be wrong either way. It ends without a stamp (stamp_after_off): the next tick
# converges in full, with the plugins as they are by then. This run starts no
# converge for it.
# Each is written plugin:helper.
HELPERS_OFF_WITH_PLUGIN="office_editor:office-editor-ctl"
HELPER_SWITCHED_OFF=0
stamp_after_off() {
    [[ "${HELPER_SWITCHED_OFF}" == "0" ]] || rm -f -- "${STAMP_FILE:?}" 2>/dev/null || true
}

# Whether HELPER may run: root's own file, in root's own folder. One somebody
# else could write is not run. No fixture has root's files, so the owner is
# asked only of a run that is root. Says why when it may not.
host_helper_is_roots() {
    local path="${HOST_HELPER_DIR}/$1"
    if [[ -L "${path}" || ! -f "${path}" || ! -x "${path}" ]]; then
        echo "host_helper: $1 is not installed on this server - nothing ran"
        return 1
    fi
    if [[ "$(id -u)" == "0" && "$(stat -c '%u' "${path}" 2>/dev/null)" != "0" ]] \
       || [[ -n "$(find "${path}" -maxdepth 0 -perm /022 2>/dev/null)" ]]; then
        echo "host_helper: ${path} is not root's own file - nothing ran"
        return 1
    fi
}

# HELPER WORDS... on this call's standard input. -k: a helper that ignores the
# first signal is killed ten seconds later, so none can hold the runner's lock
# past its time.
run_host_helper() {
    local helper="$1" rc=0
    shift
    timeout -k 10 "${HOST_HELPER_TIMEOUT}" "${HOST_HELPER_DIR}/${helper}" "$@" 2>&1 || rc=$?
    if (( rc == 124 )); then
        echo "host_helper: ${helper} was stopped after ${HOST_HELPER_TIMEOUT} seconds"
    fi
    return "${rc}"
}

# Whether HELPER's host part is on, on this server, for this site. A server can
# carry several sites, and the part belongs to the one its installer wrote in.
host_part_is_on_here() {
    local etc="${JOINERY_HOST_PART_ETC:-/etc}"
    case "$1" in
        office-editor-ctl)
            grep -qxF -- "PathChanged=${SITE_ROOT}/cache/office_editor_start" \
                "${etc}/systemd/system/joinery-office-editor-start.path" 2>/dev/null || return 1
            # Its off takes all three away; an installer that stopped half way
            # leaves some of them.
            [[ -e "${etc}/joinery/office_editor/installed" \
                || -e "${etc}/apache2/conf-enabled/joinery-office-editor.conf" \
                || -e "${etc}/systemd/system/multi-user.target.wants/joinery-office-editor-start.path" ]]
            ;;
        *) return 1 ;;
    esac
}

# A full run, once it has read which plugins are on: the host part of a plugin
# that is off goes off. The off a switch-off asks for can be followed by an
# installer that was already running, or by a run that had read the plugin as
# on. One that fails is said here and tried again at the next full run; it does
# not fail this one.
switch_off_left_parts() {
    local pair plugin helper rc
    for pair in ${HELPERS_OFF_WITH_PLUGIN}; do
        plugin="${pair%%:*}"; helper="${pair#*:}"
        printf '%s\n' ${ACTIVE_PLUGINS} | grep -qxF -- "${plugin}" && continue
        host_part_is_on_here "${helper}" || continue
        # Asked again: one switched on since, or a database that does not
        # answer now, leaves the part alone.
        plugin_still_active "${plugin}" && continue
        echo "plugin installers: ${plugin} is off and its host part is on - turning it off"
        host_helper_is_roots "${helper}" || continue
        rc=0
        run_host_helper "${helper}" off < /dev/null || rc=$?
        (( rc == 0 )) || echo "plugin installers: ${plugin}: ${helper} off ended with ${rc}" >&2
    done
}

run_host_helper_request() {
    local file="$1" helper verbs word input rc=0 found=0
    local -a words=()
    input="$(mktemp "${OUTCOME_DIR}/running/.helper-input.XXXXXX" 2>/dev/null)" || {
        echo "host_helper: could not make a file for the helper's input - nothing ran"
        return 2
    }
    # The request is read once, by PHP, which prints the helper's name and
    # then one word a line, and writes the input text to INPUT. It prints
    # nothing unless every part has the right type and size, and the words
    # are checked again below, in the process that runs them.
    mapfile -t words < <(php -r '
        $r = json_decode((string)file_get_contents($argv[1]), true);
        $a = is_array($r) && isset($r["args"]) && is_array($r["args"]) ? $r["args"] : null;
        if ($a === null || !isset($a["helper"]) || !is_string($a["helper"])) { exit(3); }
        $w = isset($a["argv"]) ? $a["argv"] : array();
        if (!is_array($w) || count($w) > (int)$argv[3]) { exit(3); }
        foreach ($w as $x) { if (!is_string($x) || strpbrk($x, "\r\n\0") !== false) { exit(3); } }
        $in = isset($a["stdin"]) ? $a["stdin"] : "";
        if (!is_string($in) || strlen($in) > (int)$argv[4]) { exit(3); }
        if (file_put_contents($argv[2], $in) === false) { exit(3); }
        echo $a["helper"], "\n";
        foreach (array_values($w) as $x) { echo $x, "\n"; }
    ' "${file}" "${input}" "${HOST_HELPER_MAX_WORDS}" "${HOST_HELPER_MAX_STDIN}" 2>/dev/null)
    if (( ${#words[@]} == 0 )); then
        rm -f -- "${input}"
        echo "host_helper: the request names no helper, or its words or input are not what a helper takes - refused"
        return 2
    fi
    helper="${words[0]}"
    words=("${words[@]:1}")
    if ! verbs="$(host_helper_verbs "${helper}")"; then
        rm -f -- "${input}"
        echo "host_helper: no helper of that name may be asked for - refused"
        return 2
    fi
    if (( ${#words[@]} > HOST_HELPER_MAX_WORDS )); then
        rm -f -- "${input}"
        echo "host_helper: ${helper}: too many words - refused"
        return 2
    fi
    for word in "${words[@]+"${words[@]}"}"; do
        if [[ ! "${word}" =~ ${HOST_HELPER_WORD_RE} ]]; then
            rm -f -- "${input}"
            echo "host_helper: ${helper}: a word is not letters, digits and . _ : , - with a letter or digit first - refused"
            return 2
        fi
    done
    if [[ "${verbs}" == "-" ]]; then
        if (( ${#words[@]} != 1 )); then
            rm -f -- "${input}"
            echo "host_helper: ${helper} takes exactly one word - refused"
            return 2
        fi
    else
        for word in ${verbs}; do
            [[ "${words[0]:-}" == "${word}" ]] && found=1
        done
        if (( found == 0 )); then
            rm -f -- "${input}"
            echo "host_helper: ${helper} may be asked for: ${verbs} - refused"
            return 2
        fi
        # A verb and nothing after it, except for the one helper whose verbs
        # take a site, a name and addresses.
        if [[ " ${HOST_HELPER_MORE_WORDS} " != *" ${helper} "* ]] && (( ${#words[@]} != 1 )); then
            rm -f -- "${input}"
            echo "host_helper: ${helper} takes exactly one word - refused"
            return 2
        fi
    fi
    if ! host_helper_is_roots "${helper}"; then
        rm -f -- "${input}"
        return 2
    fi
    if [[ "${words[0]}" == "off" && " ${HELPERS_OFF_WITH_PLUGIN} " == *":${helper} "* ]]; then
        HELPER_SWITCHED_OFF=1
    fi
    run_host_helper "${helper}" "${words[@]}" < "${input}" || rc=$?
    rm -f -- "${input}"
    return "${rc}"
}

# Requests this run looked at and left in the queue (one that waits for the
# database), so the second look does not go round on them.
declare -A REQUEST_LEFT=()

# True when the queue holds a request this run has not looked at.
requests_unseen() {
    local f
    [[ "${MACHINE}" == "0" && -n "${QUEUE_DIR}" ]] || return 1
    for f in "${QUEUE_DIR}"/*.json; do
        [[ -f "${f}" && ! -L "${f}" ]] || continue
        # Only what the loop would take: a name that is not a request id
        # stays in the queue for good and must not count as unseen.
        [[ "$(basename "${f}" .json)" =~ ^[0-9]{9,12}-[0-9a-f]{8}$ ]] || continue
        [[ -n "${REQUEST_LEFT[$(basename "${f}" .json)]+set}" ]] || return 0
    done
    return 1
}

# run_root_requests [helpers]: with `helpers`, only host_helper requests are
# carried out and every other request is left where it is. That is the pass
# made first thing in a tick, before the converge: a helper request is a
# button somebody is watching, and it needs nothing the converge provides.
run_root_requests() {
    local only="${1:-}"
    [[ "${MACHINE}" == "0" ]] || return 0            # no web user queues anything on a machine
    local queue="${QUEUE_DIR}"
    local outcomes="${OUTCOME_DIR}"
    local logs="${REQUEST_LOG_DIR}"
    [[ -n "${queue}" && -d "${queue}" ]] || return 0
    [[ "$(id -u)" == "0" ]] || return 0

    # Root's directories, made with their modes by ensure_site_state_dir: the
    # queue is the one place the web user writes; running/, done/, failed/ and
    # the transcripts are root's, read by the pool through the group. A fixture
    # makes them here, inside its queue.
    if [[ -z "${SITE_STATE_DIR}" ]]; then
        mkdir -p "${outcomes}/running" "${outcomes}/done" "${outcomes}/failed" "${logs}" 2>/dev/null || true
        chown root:www-data "${logs}" 2>/dev/null || true
        chmod 750 "${logs}" 2>/dev/null || true
    fi

    # No lock of its own: the runner lock on descriptor 9, taken at the top
    # before anything changed the host, is still held here and covers the
    # queue. Two ticks inside one upgrade is what it exists to prevent.

    # A request left in running/ by a killed run. Retrying it blindly could
    # repeat a half-finished install, so it is reported and set aside instead.
    #
    # Aged by the mtime of the file IN running/, which is set when it is moved
    # there — mv preserves the original mtime, which is submission time, so
    # ageing on that made a request that waited an hour before starting look
    # abandoned the moment it began.
    local now stamp
    now="$(date -u +%s)"
    [[ "${only}" == "helpers" ]] || for stale in "${outcomes}"/running/*.json; do
        [[ -f "${stale}" && ! -L "${stale}" ]] || continue
        [[ "$(basename "${stale}" .json)" =~ ^[0-9]{9,12}-[0-9a-f]{8}$ ]] || continue
        stamp="$(stat -c '%Y' "${stale}" 2>/dev/null || echo "${now}")"
        if (( now - stamp > 3600 )); then
            echo "root request: $(basename "${stale}" .json) abandoned (a run was killed while it held it)" >&2
            # A number, because status() reads this as an exit code: the word
            # `abandoned` cast to 0 and the page said "Failed - exit 0".
            printf '%s\n' "${REQUEST_ABANDONED_CODE}" > "${stale%.json}.exit" 2>/dev/null || true
            mv -f "${stale}" "${outcomes}/failed/" 2>/dev/null || true
            mv -f "${stale%.json}.exit" "${outcomes}/failed/" 2>/dev/null || true
        fi
    done

    # Carried-out requests and their transcripts are kept for thirty days and
    # then removed. They are the record an operator reads to find out what the
    # Upgrade button actually did, so they are not deleted on the way out - but
    # a site that upgrades weekly and saves a doc daily accumulates them
    # forever otherwise, in a directory every queue scan walks.
    if [[ "${only}" != "helpers" ]]; then
        find "${outcomes}/done" "${outcomes}/failed" -maxdepth 1 -type f -mtime +30 -delete 2>/dev/null || true
        find "${logs}" -maxdepth 1 -type f -name '*.log' -mtime +30 -delete 2>/dev/null || true
    fi

    local req id kind rc
    for req in $(ls -1 "${queue}"/*.json 2>/dev/null | sort); do
        # A regular file, never a link: the queue is the web user's to write,
        # and a link under a request's name would be read by root through it.
        if [[ -L "${req}" ]]; then
            echo "root request: $(basename "${req}" .json) is a link - removed, not read" >&2
            rm -f -- "${req}" 2>/dev/null
            continue
        fi
        [[ -f "${req}" ]] || continue
        id="$(basename "${req}" .json)"

        # The id shape is fixed by RootRequest::submit. Anything else in this
        # directory was not put there by the platform.
        if [[ ! "${id}" =~ ^[0-9]{9,12}-[0-9a-f]{8}$ ]]; then
            echo "root request: ignoring ${id} (not a request id)" >&2
            continue
        fi

        # Under a clock: the file is still in the web user's folder, and one
        # swapped for a pipe would hold this read, and the lock, for good.
        kind="$(timeout -k 2 5 php -r '
            $r = json_decode(file_get_contents($argv[1]), true);
            echo is_array($r) && isset($r["kind"]) && is_string($r["kind"]) ? $r["kind"] : "";
        ' "${req}" 2>/dev/null || true)"

        # The first pass of a tick takes the helper requests and nothing else.
        # What it leaves is not marked as looked at: the full pass takes it.
        if [[ "${only}" == "helpers" && "${kind}" != "host_helper" ]]; then
            continue
        fi

        case "${kind}" in
            # The same sixteen as RootRequest::KINDS, and no more. install_package
            # installs a staged upload only after root has verified it against
            # the release key, or on the owner's acknowledgement checked
            # against the second-factor marker (RootRequest::PACKAGE_KIND).
            # remove_plugin deletes plugins/<name> only after root has read the
            # row as uninstalled and the manifest as not is_system (PluginRemoval);
            # run_plugin_remover runs the plugin's host_remover first, then the same.
            # remove_theme deletes theme/<name> on the same checks, and only a theme
            # that is neither active nor the applied look (ThemeRemoval).
            upgrade|install_plugin|install_theme|install_package|\
            write_agent_files|save_doc|set_receives_upgrades|remove_plugin|\
            remove_theme|data_root_reseal|data_root_rekey|data_root_tpm2_off|\
            run_plugin_installer|run_plugin_remover|publish_upgrade|host_helper) : ;;
            *)
                echo "root request: ${id} names no known kind - refused" >&2
                printf '2\n' > "${outcomes}/failed/${id}.exit" 2>/dev/null || true
                mv -f "${req}" "${outcomes}/failed/" 2>/dev/null || true
                continue
                ;;
        esac

        # A run_plugin_installer request needs the active set. When the
        # database cannot say, the request waits where it is: the pass dropped
        # its stamp, so the next tick tries again and carries it out.
        local req_active=""
        if [[ "${kind}" == "run_plugin_installer" ]]; then
            if [[ -n "${JOINERY_ACTIVE_PLUGINS:-}" ]]; then
                req_active="$(printf '%s\n' ${JOINERY_ACTIVE_PLUGINS})"
            elif ! req_active="$(read_active_plugins)"; then
                echo "root request: ${id} (${kind}) waits - the site database could not be read" >&2
                REQUEST_LEFT["${id}"]=1
                continue
            fi
        fi

        echo "root request: ${id} (${kind})"
        mv -f -T "${req}" "${outcomes}/running/${id}.json" || { REQUEST_LEFT["${id}"]=1; continue; }
        # Checked again where nothing but root can change it: a link swapped in
        # between the check above and the move is a link in running/ now, and is
        # set aside unread, never touched or opened through.
        if [[ -L "${outcomes}/running/${id}.json" || ! -f "${outcomes}/running/${id}.json" ]]; then
            echo "root request: ${id} became a link before it was taken - refused" >&2
            printf '2\n' > "${outcomes}/failed/${id}.exit" 2>/dev/null || true
            mv -f -T "${outcomes}/running/${id}.json" "${outcomes}/failed/${id}.json" 2>/dev/null || true
            continue
        fi
        # mv keeps the submission mtime; the stale sweep above ages by when a
        # request STARTED, so stamp it now.
        touch "${outcomes}/running/${id}.json" 2>/dev/null || true

        # The transcript is what the admin page polls, so it is written as the
        # run goes rather than collected at the end.
        rm -f -- "${logs}/${id}.log" 2>/dev/null
        : > "${logs}/${id}.log"
        chmod 640 "${logs}/${id}.log" 2>/dev/null || true
        chown root:www-data "${logs}/${id}.log" 2>/dev/null || true

        if [[ "${kind}" == "run_plugin_installer" ]]; then
            # Here, not through utils/root_request.php: a second runner started
            # from a request would wait on this run's own lock and report
            # success with nothing run.
            rc=0
            run_plugin_installer_request "$(plugin_request_name "${outcomes}/running/${id}.json")" "${req_active}" \
                >> "${logs}/${id}.log" 2>&1 || rc=$?
        elif [[ "${kind}" == "run_plugin_remover" ]]; then
            # Here too: the remover runs under this run's lock, and the
            # dispatcher is asked only for the checks and the files.
            rc=0
            run_plugin_remover_request "$(plugin_request_name "${outcomes}/running/${id}.json")" "${id}" \
                >> "${logs}/${id}.log" 2>&1 || rc=$?
        elif [[ "${kind}" == "host_helper" ]]; then
            # Here: the helper is root's own program and the table of what
            # may be asked of it is this script's.
            rc=0
            run_host_helper_request "${outcomes}/running/${id}.json" \
                >> "${logs}/${id}.log" 2>&1 || rc=$?
        else
            php "${PUBLIC_HTML}/utils/root_request.php" "${kind}" "--request=${id}" \
                >> "${logs}/${id}.log" 2>&1
            rc=$?
        fi

        printf '%s\n' "${rc}" > "${outcomes}/running/${id}.exit" 2>/dev/null || true
        if (( rc == 0 )); then
            mv -f "${outcomes}/running/${id}.json" "${outcomes}/done/" 2>/dev/null || true
            mv -f "${outcomes}/running/${id}.exit" "${outcomes}/done/" 2>/dev/null || true
            echo "root request: ${id} done"
        else
            mv -f "${outcomes}/running/${id}.json" "${outcomes}/failed/" 2>/dev/null || true
            mv -f "${outcomes}/running/${id}.exit" "${outcomes}/failed/" 2>/dev/null || true
            echo "root request: ${id} failed (exit ${rc})" >&2
            # A run that already reported a failed or refused installer keeps
            # saying so: a Run setup again on a failing installer is exactly
            # that case, and the notice reads the installer outcome. A helper
            # that answered no is not the converge failing.
            [[ "${kind}" != "host_helper" && "${CONVERGE_OUTCOME:-}" == "converged" ]] && CONVERGE_OUTCOME="request-failed"
        fi
    done
}


# --- Converge only when something changed (--when-changed) -------------------
if [[ "${WHEN_CHANGED}" == "1" ]]; then
    # Before anything else the tick decides: the agent is how this machine is
    # reached, whatever else this tick does or skips.
    agent_running_hold
    php_temp_sweep
    # Helper requests first: before the hash, and before a converge that can
    # take twenty seconds (specs/php_service_sandbox.md D3).
    run_root_requests helpers
    ACTIVE_PLUGINS_FOR_HASH="$(active_plugins_for_hash 2>/dev/null || echo "db-unreachable")"
    CONVERGE_NOW_HASH="$(converge_hash)"
    last_hash="$(cat "${STAMP_FILE}" 2>/dev/null || true)"
    last_time="$(cut -d' ' -f1 "${LAST_FILE}" 2>/dev/null || echo 0)"
    now="$(date -u +%s)"
    # A queued root request is its own reason to run, and it must be checked
    # BEFORE the stamp: the hash covers the release, this runner and the
    # installers, and none of those change when somebody presses Upgrade. Behind
    # the stamp a request on a healthy box sat at Queued until the next release
    # or the daily tick — including under the .path unit, which fires this very
    # script the moment a request lands.
    REQUESTS_WAITING=0
    if [[ "${MACHINE}" == "0" ]]; then
        for _req in "${QUEUE_DIR}"/*.json; do
            # Only a request: a file under any other name is never taken, and
            # must not start a converge every minute.
            [[ -f "${_req}" && "$(basename "${_req}" .json)" =~ ^[0-9]{9,12}-[0-9a-f]{8}$ ]] && { REQUESTS_WAITING=1; break; }
        done
    fi
    mkdir -p "${STATE_DIR}" 2>/dev/null || true
    # A change waits while a package run is under way: a PHP just unpacked is
    # not set up yet, and an installer that needs apt would find it locked and
    # not be tried again for a day. The stamp stays as it was, so the next tick
    # asks again; a run that is a day old, or never was, does not wait.
    CHANGE_WAITS=0
    if [[ "${REQUESTS_WAITING}" == "0" ]] \
       && [[ "${last_hash}" != "${CONVERGE_NOW_HASH}" ]] \
       && (( now - ${last_time:-0} < CONVERGE_MAX_AGE )) \
       && package_run_under_way; then
        CHANGE_WAITS=1
        echo "host converger: $(date -u '+%Y-%m-%d %H:%M:%S') ${SITENAME} has a change to converge; it waits for the package run under way to end"
    fi

    if [[ "${REQUESTS_WAITING}" == "0" ]] \
       && [[ "${last_hash}" == "${CONVERGE_NOW_HASH}" || "${CHANGE_WAITS}" == "1" ]] \
       && (( now - ${last_time:-0} < CONVERGE_MAX_AGE )); then
        # Nothing changed, nothing queued, the last run is fresh, or a change waits: this tick
        # costs a hash, one directory read and the kernel settings read, the
        # certificate summary when it is due, and the code check once an hour.
        kernel_settings_hold
        connection_table_tick
        if cert_summary_due; then
            write_certificate_summary >/dev/null
        fi
        if code_check_due; then
            echo "host converger: $(date -u '+%Y-%m-%d %H:%M:%S') checking ${SITENAME}'s code (hourly)"
            run_core_installer site_housekeeping.sh
        fi
        # A helper request that landed while this tick ran: systemd does not
        # start a running service again, so it would wait a minute.
        requests_unseen && run_root_requests helpers
        stamp_after_off
        RUN_OVER=1
        exit 0
    fi
    if [[ "${REQUESTS_WAITING}" == "1" ]]; then
        CONVERGE_REASON="a root request is queued"
    elif [[ "${last_hash}" == "${CONVERGE_NOW_HASH}" ]]; then
        CONVERGE_REASON="daily"
    else
        CONVERGE_REASON="release or installers changed"
    fi
    echo "host converger: $(date -u '+%Y-%m-%d %H:%M:%S') converging ${SITENAME} (${CONVERGE_REASON})"
    # Written up front so a run that dies mid-way is not retried every tick
    # for a day; the record on exit says what happened.
    printf '%s\n' "${CONVERGE_NOW_HASH}" > "${STAMP_FILE}" 2>/dev/null || true
    record_last "running"
    # A permissions sweep that failed this tick (apply_tree_permissions, above)
    # is what this run records, not overwritten by the converge that follows.
    [[ "${CONVERGE_OUTCOME:-}" == "permissions-failed" ]] || CONVERGE_OUTCOME="converged"
    trap 'record_last "${CONVERGE_OUTCOME}"; stamp_after_off; cron_d_settle; runner_lock_release' EXIT
fi

# --- A full run of a site's installers is a converge ------------------------
# The upgrade (and the agent's run_plugin_installers, and a container's start)
# runs every installer without --when-changed. It records the same stamp and
# last-run time a converging tick would, so the tick after it finds nothing
# changed instead of running every installer a second time - which on a site
# with its own mail server restarted Postfix twice for one upgrade. The hash is
# taken before anything runs, as the tick takes it, so a run that changes what
# the hash covers leaves the tick to converge again. Only when the run was
# clean: a failed or refused installer, an unreachable database or a failed
# request writes nothing, and the next tick converges as before. The stamp is
# the one STATE_DIR names, so a run without root (a browser upgrade, which
# skipped root's half) writes the fixture layout under the site's cache/, and
# root's tick, which reads /var/lib/joinery/sites/NAME, never sees it.
FULL_RUN_HASH=""
if [[ "${WHEN_CHANGED}" == "0" && "${MACHINE}" == "0" ]]; then
    if ACTIVE_PLUGINS_FOR_HASH="$(active_plugins_for_hash 2>/dev/null)"; then
        FULL_RUN_HASH="$(converge_hash)"
        CONVERGE_OUTCOME="converged"
    fi
fi

# --- Core host installers ----------------------------------------------------
# CORE_INSTALLERS is declared at the top, beside the --only check that reads
# it. Every one of them, through the body --only shares.
INSTALLER_SET="${CORE_INSTALLERS}"
[[ "${MACHINE}" == "0" ]] || INSTALLER_SET="${HOST_INSTALLERS}"
for CORE_INSTALLER in ${INSTALLER_SET}; do
    run_core_installer "${CORE_INSTALLER}"
done
if [[ "${MACHINE}" == "1" ]]; then
    for HOST_PLUGIN_INSTALLER in ${HOST_PLUGIN_INSTALLERS}; do
        HOST_PLUGIN_PATH="${SITE_ROOT}/public_html/plugins/${HOST_PLUGIN_INSTALLER}"
        if [[ ! -f "${HOST_PLUGIN_PATH}" ]]; then
            echo "host plugin installers: ${HOST_PLUGIN_INSTALLER} is not in this bundle - skipping"
            continue
        fi
        if ! installer_is_trusted "${HOST_PLUGIN_PATH}"; then
            CONVERGE_OUTCOME="installer-refused"
            continue
        fi
        echo "host plugin installers: running ${HOST_PLUGIN_INSTALLER}"
        HOST_RC=0
        bash "${HOST_PLUGIN_PATH}" --machine "${SITE_ROOT}" || HOST_RC=$?
        if (( HOST_RC == 0 )); then
            echo "host plugin installers: ${HOST_PLUGIN_INSTALLER}: ok"
        elif (( HOST_RC == INSTALLER_REFUSED_EXIT )); then
            echo "host plugin installers: ${HOST_PLUGIN_INSTALLER}: refused here"
        else
            echo "host plugin installers: WARNING - ${HOST_PLUGIN_INSTALLER} failed" >&2
            CONVERGE_OUTCOME="installer-failed"
        fi
    done
fi

# The database is the only persistent signal of which plugins are active:
# after a rebuild /etc carries base defaults, but the database (on the config
# volume) still knows.
#
# Its credentials come out of the site config, read exactly the way
# install_agent.sh reads it, and the connection is PDO rather than psql. This
# script inherits NOTHING. It used to grep out the database name and then run
# `psql -U postgres` on a PGPASSWORD it hoped was in the environment: true under
# the container CMD, false under every other caller, and the failure was silent
# because an authentication error and a site with no active plugins both produce
# no output. PDO also drops the assumption that a psql client is installed at
# all, which on a node whose database is elsewhere it need not be.
#
# The two outcomes are now reported separately. "Could not reach the database"
# and "there is nothing to run" are different facts about a machine, and reading
# the first as the second is how a partial run looks like a clean one.

# Wrapped in a function so that "nothing to run here" returns rather than ends
# the script: the queued root requests below are a separate job, and a site with
# no active plugins is still a site that can have asked for an upgrade.
run_plugin_installers() {
if [[ "${MACHINE}" == "1" ]]; then
    echo "plugin installers: none on a machine with no site"
    return 0
fi
if ! command -v php >/dev/null 2>&1; then
    echo "plugin installers: php-cli not available - skipping" >&2
    CONVERGE_OUTCOME="no-php"
    return 0
fi

if [[ -n "${JOINERY_ACTIVE_PLUGINS:-}" ]]; then
    # A gate's fixture tree has no database; it names the plugins whose
    # installers it expects to see run or skipped. Nothing in a root timer's
    # environment sets this.
    ACTIVE_PLUGINS="${JOINERY_ACTIVE_PLUGINS}"
elif ! ACTIVE_PLUGINS="$(read_active_plugins)"; then
    echo "plugin installers: could not read the site database - skipping" >&2
    CONVERGE_OUTCOME="db-unreachable"
    # Transient: drop the stamp so the next tick tries again rather than
    # waiting a day with the plugin installers unrun.
    [[ "${WHEN_CHANGED}" == "1" ]] && rm -f "${STAMP_FILE}"
    return 0
fi
switch_off_left_parts
if [[ -z "${ACTIVE_PLUGINS}" ]]; then
    echo "plugin installers: no active plugins - nothing to run"
    return 0
fi

for PLUGIN in ${ACTIVE_PLUGINS}; do
    run_one_plugin_installer "${PLUGIN}"
done
}

run_plugin_installers

# --- The certificate summary, on a converge --------------------------------
# (defined above, beside the quiet tick that also refreshes it)
write_certificate_summary

# --- Carry out queued root requests ------------------------------------------
# (run_root_requests is defined above the converge decision, which calls it
# first for the helper requests alone.)
run_root_requests
# A second look: a request that landed while this pass ran is carried out now
# and not at the next tick. Bounded, so a queue being filled cannot hold the
# runner for ever; what is left then is the next tick's.
for _look in 1 2 3; do
    requests_unseen || break
    run_root_requests
done

if [[ -n "${FULL_RUN_HASH}" && "${CONVERGE_OUTCOME:-}" == "converged" ]]; then
    mkdir -p "${STATE_DIR}" 2>/dev/null || true
    printf '%s\n' "${FULL_RUN_HASH}" > "${STAMP_FILE}" 2>/dev/null || true
    record_last "converged"
fi
stamp_after_off

RUN_OVER=1
exit 0
