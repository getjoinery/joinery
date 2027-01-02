#!/usr/bin/env bash
#
# host_housekeeping.sh - keep the guard in front of this host correct: fail2ban
# configured and RUNNING, and Apache logging the real client, so that a ban
# lands on an attacker and never on a proxy.
#
# Version: 1.83 - a container trusts its own gateway and not the image's wider list of site networks
# Version: 1.82 - the bad bot jail has a pattern of ours that reads a line in one pass (Ubuntu's took 40 s over
#                 an 8 KB request made for it, and fail2ban banned nobody meanwhile), and fail2ban starts again
#                 when a site has logs it does not read (one installed after it started)
# Version: 1.81 - each section's time is taken from bash's own clock: a date and an awk for each of forty sections
#               took more than half of a run that had nothing to do
# Version: 1.80 - one process of PostgreSQL, Postfix, PHP or the agent ended for want of memory no longer stops the
#               whole service, and PostgreSQL and Postfix start again when they do go down (section 10g, B619)
# Version: 1.79 - a list is read whole before it is searched: a loop or search that stopped at its answer left the
#               list's writer with a broken pipe, said on every run under systemd (B187). The answers were right.
#               A site with no folder of root's is said, not taken for a site called 'housekeeping:' and asked (B188)
# Version: 1.78 - the interface the machine is reached by refuses redirects itself (_kernel_settings.sh INTERFACE_SETTINGS);
#                a multi-tenant host's walls and update settings are this release's (multi_tenant_host.sh refresh)
# Version: 1.77 - what no site uses is off: Apache modules and settings (section 1c), PHP extensions for web
#               requests (4a1); a stalled visitor is dropped after 2 minutes. Nothing in a site's folder beside
#               public_html and static_files is served, whichever website of the machine is asked, and Ubuntu's
#               default site is off (1d): it served dev's keys and logs to whoever asked by address (B182). A
#               file is replaced by a rename (replace_file), and a run with no room for its temporary files
#               changes nothing. PostgreSQL's access list is no longer left behind in /tmp (B184). PHP's max_memory_limit is back at -1 (_host_files.sh 1.12, B183)
# Version: 1.76 - section 1b: Apache receives a whole upload before PHP is asked, so a slow one holds no PHP worker,
#               and refuses one over 64 MB or of no stated length; what waits has a ceiling, in a /tmp of Apache's own
# Version: 1.75 - every standalone machine is fenced: whose code tree it holds no longer keeps the PHP fence,
#               start-up binding or the PostgreSQL fence off it. A machine opts out with its .off files alone;
#               the .on files are not read
# Version: 1.74 - why there is no PostgreSQL fence: a stopped cluster's line no longer takes the place of a running
#               one's
# Version: 1.72 - the list of PostgreSQL clusters is read whole before it is searched: with two clusters every run
#               printed a broken pipe
# Version: 1.71 - a PHP version is here only while its PHP-FPM is (php_fpm_here): the settings folder an OS upgrade
#               leaves behind was tuned, fenced and named on every run. The platform's own files in such a folder
#               are removed, and the folder when that empties it (php_sweep_gone); anyone else's stay
# Version: 1.70 - section 12: a site's config/backup-ledger is among the folders PHP may write (a backup started
#               from the Backups page runs inside the fence and could not record what it uploaded), and the fence
#               settings of a PHP version no longer here are removed; section 5: a cluster with no connection
#               logging file gets one (_host_files.sh 1.11), as a cluster made by pg_upgradecluster has none.
#               A file in a cluster's conf.d (the listen pin, the logging file, the query compiler's) is
#               and its pg_hba.conf are read and written as the folder's owner, never by root through a
#               folder the database user owns. Section 14: a cluster that does not start without the fence
#               either leaves no failed mark, so it is fenced again by the first run that finds it running;
#               a fenced cluster that checkpoints has passed, and a compiler setting turned on is warned
#               of, never a reason to take the fence back
# Version: 1.69 - allow_url_fopen = Off in each PHP-FPM php.ini on every converge (_host_files.sh 1.10;
#               specs/php_service_sandbox.md D13): a file function of web PHP opens no web address; a conf.d or pool
#               file that turns it back on is named in a warning
# Version: 1.68 - section 14: PostgreSQL runs inside a fence (specs/php_service_sandbox.md D9): one systemd settings
#               file per cluster it has named, the query compiler off per cluster, one restart of the clusters
#               that were running, proven by a checkpoint and taken back when one does not answer; it waits
#               for a running backup; the reason is kept for the host report
# Version: 1.67 - sections 12 and 13: the reason says what was seen (a site with no proof page; a sealing class
#               that does not hand off); the start-up class has no source where a tree's owner record cannot
#               be read
# Version: 1.66 - sections 12 and 13: a site on a release from before the fence holds both off the server (read from
#               its tree); a site silent when a change was made is asked again by each later run; a broken
#               start-up class is put back with a warning; why binding is not start-up only is kept for the
#               host report
# Version: 1.65 - section 13: web PHP binds system libraries only at start-up (specs/php_service_sandbox.md D10):
#               ffi.enable=preload with a root-kept copy of the sealing class, proven by every site and taken
#               back when sealing does not work
# Version: 1.64 - section 12: the PHP service's fence (specs/php_service_sandbox.md D1, D8, D11): one systemd
#               settings file per PHP-FPM service, written when sudo gives the web user nothing and the jail's
#               daemon answers, proven by every site after the restart and taken back when it is not
# Version: 1.63 - section 4d: at Hetzner, cloud-init takes the network settings once, for a new server, not at
#               every boot: its refresh races the network card's renaming and left cloud-init units failed; on another
#               provider's server the file is taken away again
# Version: 1.62 - section 4 writes and enables zz-joinery-banner.conf on every converge (_host_files.sh 1.9):
#               only the first install wrote it, so a server installed earlier still named its Apache
#               version and operating system
# Version: 1.61 - A host of site containers without the proxy's default site (not --multi-tenant) gets the
#               proxy's sandbox too (proxy_default_site.sh sandbox). pg_peer_converge skips a cluster that is
#               down and proves an online one on its own port (_pg_admin.sh 1.3).
# Version: 1.60 - the list of modules the kernel never loads is RARE_MODULES in _kernel_settings.sh (1.2), which
#                the host report reads too (never_load); a bundle without that file fails the run and writes
#                no module list
# Version: 1.59 - the modules the kernel never loads include tls (TLS done in the kernel for a socket that
#                asks for it): any process could make the kernel load it, and nothing here asks. Apache,
#                Postfix and PHP do TLS in their own code (CVE-2026-145930). Drivers for some network
#                cards are built on tls (mlx5_core, bonding, nfp, cxgb4, funeth), so a machine where a
#                loaded module holds it keeps it off its list: refused there, the next boot could not
#                load the card's driver
# Version: 1.58 - section 6, on a Docker host: live-restore on (read back from the daemon), the engine pinned to
#                its installed series (preferences.d/joinery-docker-series.pref), and then Docker's origin in
#                51joinery-platform-repos, so the night's updates take Docker, containerd and runc fixes
# Version: 1.57 - every converge holds session.gc_maxlifetime at 7200 in each PHP-FPM php.ini (_host_files.sh
#                1.8): Ubuntu's session cleaner read 1440 there and signed people out after half an hour idle
# Version: 1.56 - section 6a writes /etc/needrestart/conf.d/joinery-agent.conf: an automatic update never
#                 restarts the agent, whose jobs run as its children and were lost to it
# Version: 1.55 - section 11 holds the connection table (connection_table_hold): sized by memory, grown when
#                 90% full, an idle open connection forgotten after 6 hours instead of the kernel's 5 days
# Version: 1.54 - section 4c names the machine after its site in one label (jeremytunnell-com), never the site's
#                 domain itself: the machine's own resolver answers its hostname locally, so MX, TXT and NS
#                 for the domain read empty there (jeremytunnell-vps's Mailbox said it had no MX record);
#                 a machine 1.51 named with the bare domain is renamed
# Version: 1.53 - each section is followed by a line saying how long it took (housekeeping: NAME took N.Ns),
#                 the package fixes converge on one of its own
# Version: 1.52 - section 4c restarts rsyslog after naming the machine, which reads the name only at start
# Version: 1.51 - section 4c: a server with a site still named localhost (the image's default) takes its site's
#                domain as its hostname, in /etc/hosts as 127.0.1.1, and cloud-init keeps it (jeremytunnell-vps)
# Version: 1.50 - 10f also removes an init script an upgrade left obsolete and never edited, with its rc.d links:
#                24.04's /etc/init.d/grub-common raced grub2-common.service over /boot/grub/grubenv at boot
#                (jeremytunnell-vps, 2026-11-27), and a grub2-common failure it left is cleared
# Version: 1.49 - fail2ban is installed only where it has something to watch (sshd or Apache): the mail relay, whose
#                first boot removes sshd, gets none (specs/security_fixes_on_relay_and_dns.md B5); section 10d1: an
#                unjoined machine with no site gets the daily unjoined_refresh.sh timer, removed once it joins (WP5)
# Version: 1.48 - 10d2 loads _tree_trust.sh itself: on a box holding the release signing key sck_developer_tree
#                answered before loading it, the owner lookup failed silently and the developer's map line went
# Version: 1.47 - root signs in to PostgreSQL by peer (section 10d2, _pg_admin.sh, specs/postgres_superuser_peer_auth.md):
#                the joinery_admin map, the local postgres line switched once no site still signs in as postgres,
#                then the role's password cleared and db_admin.php and the root password record removed
# Version: 1.46 - joinery-http2.conf sets H2WindowSize 1048576. Under Apache's 64 KB default an upload over HTTP/2
#                moved one window per round trip: 20 MB took 5.2 s over a 9 ms link against 0.6 s over HTTP/1.1
# Version: 1.45 - The Apache visitors reach answers HTTP/2 over TLS (section 1a): conf-available/joinery-http2.conf,
#                written and enabled with mod_http2 wherever Apache runs the event worker model, never in a site
#                container (the host's proxy speaks HTTP/1.1 to it). Apache's verdict and its reload are one
#                function each, shared with section 1 (specs/apache_http2.md)
# Version: 1.44 - session.upload_progress.enabled = Off on every converge (_host_files.sh 1.7): the way in for
#                CVE-2026-115560, and nothing on the platform reads upload progress
# Version: 1.43 - the hourly security check is installed on a developer's box too (security_check.sh 1.4 trusts the
#                recorded tree owner, as the converger does); a refusal there is said, not counted
# Version: 1.42 - Package fixes ahead of Ubuntu (section 6): install_package_fixes.sh converge runs on every
#                machine, a developer's box included
# Version: 1.41 - The PHP-FPM pool drop-in sets rlimit_core = 0, so a crashing worker never writes its memory
#                (an open vault window's key included) to a core file. A site container inherits Docker's
#                unlimited core limit, which the host's DefaultLimitCORE=0 never reaches.
# Version: 1.40 - A firewall rule opening PostgreSQL (5432) to the world, which bare-metal installs before
#                install.sh 2.23 added, is deleted; a rule for a named source is left as someone's choice.
# Version: 1.39 - In a container, a standalone server's listen pin (conf.d/99-joinery-local-only.conf) an
#                earlier run left is removed and PostgreSQL restarted: housekeeping before 1.19 took a Podman
#                container for a standalone server, and its host could not reach the site's database.
# Version: 1.38 - kexec stays locked on every machine; where root wrote /etc/joinery/kdump_allowed (localdev only,
#                to catch its freezes) boot leaves it open until kdump-tools loads the crash kernel, then
#                joinery-kexec-lock.service locks it. Without the file nothing changes and the unit is removed
# Version: 1.37 - Every FPM php.ini is held at ffi.enable = On on every converge, not only an untouched one
#                (specs/post_quantum_sealing.md R4); a php.ini change restarts FPM through restart_php_fpm():
#                systemd try-restart (a stopped PHP stays stopped), or USR2 in a site container
# Version: 1.36 - A logrotate file an OS upgrade left obsolete and nobody edited is removed: 26.04's
#                cloud-init-base beside 24.04's cloud-init made logrotate refuse every night
# Version: 1.35 - A machine run from the bundle is never a developer's box, and reads nothing to say so:
#                a host's restrictions file with no reader in the bundle printed a line every run (reviewer2 N1);
#                a directory stat cannot read no longer passes for the publishing box's
# Version: 1.34 - A developer's box (config/tree_owner names the account the tree belongs to, not root) does
#                not install the hourly security check and does not count it a failure; the exemption
#                read the release signing key, which only the publishing box holds, so a workstation
#                serving its working tree failed every converge
# Version: 1.33 - joinery-remoteip.conf tells PHP whether the connection came from a proxy it trusts
#                (JOINERY_FORWARDER_KNOWN / JOINERY_FORWARDER_TRUSTED), so a client's own X-Forwarded-Proto
#                is no longer believed (LibraryFunctions::forwarded_headers_trusted())
# Version: 1.32 - Every run on a machine that is its own site sizes PHP-FPM's workers and PostgreSQL's memory
#                from the machine (tune_php_fpm.sh, tune_postgres_memory.sh --reload: _memory_plan.sh's
#                host reserve and 8 workers a CPU). PHP-FPM is reloaded; PostgreSQL is reloaded, never
#                restarted, and a changed shared_buffers waits for the next restart
#                (specs/php_fpm_sizing_bare_metal.md WP4).
# Version: 1.31 - PHP-FPM answers its status page on a listener of its own (pm.status_listen at
#                /run/php/joinery-fpm-status.sock, pm.status_path /fpm-status) in the PHP version Apache
#                hands PHP to, and gives a request in flight 10 s to finish on a reload
#                (process_control_timeout, which was 0: a reload cut every request). The site vhost
#                (2.10) answers /fpm-status from it over loopback for the web_workers word
#                (specs/slow_request_diagnosis_words.md WP3).
# Version: 1.30 - The publishing box (its own release signing key and a tree that is not root's) does not
#                install the hourly security check and says so, instead of failing every run: a security
#                check refused there made every converge on dev read installer-failed (B24).
# Version: 1.29 - On a virtual machine fwupd-refresh is masked and a failure it left is cleared: a VM has no
#                firmware to refresh, and a slow LVFS failed the run on every VM at once, each opening an
#                incident (B30)
# Version: 1.28 - The kernel settings file is 99-zz-joinery-kernel.conf, applied after every file the
#                distribution ships: as 90-joinery-kernel.conf, Ubuntu's 99-protect-links.conf set
#                fs.protected_fifos back to 1 at every boot (site_copy_final_test C5, B34)
# Version: 1.27 - Every machine installs the hourly security check (security_check.sh install:
#                joinery-security-check.timer), which records the security fixes it is waiting for
#                (fleet_security_patching.md WP1, Q3).
# Version: 1.26 - The nightly replacement of site containers is installed on a Docker host too, not only on
#                one with the site container engine: docker-prod's six sites were never patched
#                (fleet_security_patching.md WP4, B10).
# Version: 1.25 - The pinned kernel and network settings are written into UFW's own sysctl file too, which
#                set log_martians back to 0 at every firewall start (every boot) until the next converger run
# Version: 1.24 - Every run drops any forwarder past its end (trust_forwarder.sh expire), so a trust a
#                switch-over never took back ends on time (specs/site_copy_anything_to_anything.md D1)
# Version: 1.23 - On a host with the site container engine, every run installs the nightly replacement of
#                its site containers (site_refresh.sh install: joinery-site-refresh.timer), which replaces
#                them when Ubuntu ships a security fix (specs/multi_tenant_host_hardening.md D9).
# Version: 1.22 - The kernel and network settings come from _kernel_settings.sh, the one list the host
#                report and multi_tenant_host.sh check read too (specs/multi_tenant_host_hardening.md WP1); a
#                bundle without it fails the run and writes no settings file.
# Version: 1.21 - On a host with the site container engine, every run converges it onto this release's
#                engine and site system call filter (install_site_engine.sh converge): only install.sh
#                ran it, so a host kept the engine and filter it was installed with
#                (specs/site_container_engine.md B32).
# Version: 1.20 - On a machine that runs site containers, every run installs this release's
#                site_quiet_host.sh (the copy the site container engine's hook runs) and asserts
#                every quiet site's table in its own network namespace, so one removed by hand
#                or lost to a restart Docker gave no hook is back within the run
#                (specs/site_container_engine.md D9).
# Version: 1.19 - a container is one with /.dockerenv (Docker) or /run/.containerenv (the site container engine, specs/site_container_engine.md WP3); a Podman site's Apache trusted no gateway and
#                 logged every visitor as its host's proxy.
# Version: 1.18 - Every machine pins the kernel settings that keep its surface small for an unprivileged
#                process (kernel pointers, BPF JIT hardening, perf, ptrace, kexec, unprivileged user
#                namespaces, links and files in shared directories, ASLR) and raises inotify instances,
#                which every site's www-data shares on a host that remaps user ids; and writes the
#                network settings install.sh wrote on a server only (99-security.conf), so a Docker host
#                has them too (multi_tenant_host_hardening D1, D4).
# Version: 1.17 - The module list is joinery-rare-modules.conf, a file of its own. 1.16 wrote it over
#                blacklist-rare-network.conf, which is kmod's (install.sh appended to it before), and
#                apt holds back a kmod update that would change a config file changed here; every run
#                puts kmod's file back as the package shipped it where what changed it was ours (B6).
# Version: 1.16 - Every machine, a Docker host as much as a server, keeps the kernel from loading
#                rare protocol modules any process could make it load (a site's web user loaded
#                sctp, can and can_raw on a shared host) and unloads one loaded and unused; and
#                sets dev.tty.ldisc_autoload=0, unprivileged BPF off, the kernel log and
#                userfaultfd kept from unprivileged processes (gvisor_site_sandbox_trial.md
#                B2). install.sh wrote the module list on a server only, appending each time.
# Version: 1.15 - On a machine with the outbound limits installed, every run brings the installed
#                joinery-limits up to this release's outbound_limits.sh (and the run spec helper
#                beside it), and runs the unit when it changed: an upgrade delivers the limits'
#                new behaviour without a reinstall (specs/node_outbound_and_transfer.md WP5).
# Version: 1.14 - On a host whose proxy has the default site (proxy_default_site.sh), every run
#                installs it again, so it stays the default for a name no site claims: Ubuntu's
#                000-default turned back on is turned off, and a site that loads ahead of it
#                fails the run (specs/multi_tenant_docker_hosts.md WP8).
# Version: 1.13 - In a container, the internal proxy Apache trusts is the container's own
#                gateway, IPv4 and IPv6, read from its routes: a site on a network of its own
#                (specs/node_outbound_and_transfer.md WP2) is reached from that network's
#                gateway, not Docker's default bridge, and every visitor was logged as it.
#                A container's /etc/gai.conf labels a private IPv6 source like a global one,
#                so the container uses IPv6 where a destination has it: glibc's default table
#                puts IPv4 first from an fd00::/8 address.
# Version: 1.12 - Postfix's queue exists wherever Postfix is installed. A container's Postfix
#                never started, so it had none, and every sendmail call (cron mailing a
#                job's output) waited forever: one stuck cron, sendmail and postdrop per
#                container per day on docker-prod.
# Version: 1.11 - Automatic updates reach the ondrej PHP and apt.postgresql.org repositories
#                when the box carries them: a drop-in names their origins beside Ubuntu's
#                own (specs/standalone_boxes_ubuntu_2604.md B1).
# Version: 1.10 - A container's pg_hba admits loopback and its gateway, and nothing else: the
#                declared lines are gone (specs/dns_resolvers_read_over_https.md WP7).
#                scrolldaddy's DNS resolvers read the site over HTTPS, so no machine reads
#                a Joinery database over the network. A leftover config/postgres_access.conf
#                gets one warning that it is not read.
# Version: 1.9 - Every certbot lineage the machine renews through Apache is healed at every
#                converge (host_files_heal_renewal_confs): installer = None and a reload
#                hook, so a renewal never edits a rendered vhost. render_vhost.sh healed
#                only its own vhost's name and never ran for a Docker host's proxy
#                vhosts (specs/fleet_ubuntu_2604_postgres_upgrade.md B23).
# Version: 1.8 - A `publish <address>` line in config/postgres_access.conf is passed over: it
#                tells install.sh where the host publishes the database port, and is no
#                pg_hba line.
# Version: 1.7 - PostgreSQL answers only locally, enforced on every converge and at every
#                container start. pg_hba.conf keeps its local and loopback rules and
#                loses every rule admitting a network address. A container adds one
#                rule for the Docker host (its gateway, which reaches the site's
#                loopback-published port) and the lines its site declares in
#                config/postgres_access.conf, each checked. A standalone server's
#                listen_addresses is pinned to localhost by a conf.d drop-in.
# Version: 1.6 - An FPM php.ini that enables pdo_pgsql or pgsql while its conf.d already
#                loads that module has the line commented back out. The platform's
#                tuning wrote those lines on every install until _host_files.sh 1.1;
#                each loaded a module twice (pdo_pgsql before PDO), a startup warning
#                on every PHP start. Only those two lines, only when conf.d loads the
#                module; the rest of the file is left as it is.
# Version: 1.5 - a php.ini byte-identical to its php.ini-production is tuned too:
#                it is the untouched copy a PHP package installs, so a new PHP
#                version on the box gets the platform's settings. Any php.ini that
#                differs from the template is still never touched.
# Version: 1.4 - review 2026-09-23: the journal cap counts as present when any
#                drop-in already sets SystemMaxUse (B7); a PHP directory with no
#                php.ini-production is named and no longer fails the run.
# Version: 1.3 - Host files written when absent (_host_files.sh, shared with
#                install.sh): the event MPM's sizing, the journal's cap, and
#                PHP-FPM's php.ini rebuilt from php.ini-production. Absent-only,
#                so an owner's tuning survives; moving a file aside is the reset
#                (specs/agent_recipes_and_vocabulary.md, reclaim_managed_file).
# Version: 1.2 - `--machine ROOT`: the call the runner makes on a host with no
#                site (runner 2.17 --machine). ROOT is the agent's support
#                bundle, laid out as a site root, so the Cloudflare range list
#                is where it always is; nothing else about the run differs,
#                since fail2ban and Apache are the host's whichever tree
#                described them.
# Version: 1.1 - jail.local is ours when its head is jail.conf and the rest only
#                enables jails and sets a ban policy - whichever hand appended
#                it (docker-prod's tail is not install.sh's text); the Apache
#                jails are written only when Apache logs the real client, since
#                a jail on a log that names the peer bans the edge in front of
#                us; the proxy vhosts' logs are watched (review R1-R3).
# Version: 1.0 - The one implementation of "fail2ban is configured"
#                (specs/post_release_fleet_defects.md B2). install.sh used to
#                copy jail.conf to jail.local and append a second [sshd]
#                section; fail2ban 1.0.2 (Ubuntu 24.04) refuses a repeated
#                section, so the service had been failed since install day on
#                every 24.04 host we built, while jeremytunnell took SSH
#                password guesses with nothing in front of them.
#
# What it leaves behind, every time it runs:
#   - /etc/fail2ban/jail.d/joinery-sshd.local and, where Apache is installed
#     AND logs the real client (the remoteip step below succeeded),
#     jail.d/joinery-apache.local - written whole (tee, never tee -a), so a
#     re-run cannot append a second section. Without remoteip an Apache log
#     names the peer, and behind Cloudflare the peer is an edge: an Apache
#     jail there would ban the edge, so the drop-in is removed instead;
#   - no /etc/fail2ban/jail.local when the one on disk is jail.conf followed by
#     nothing but section headers, `enabled`, `bantime`, `findtime`,
#     `maxretry`, comments and blank lines, naming only jails the drop-ins
#     carry - the shape every hand that "enabled fail2ban" by copy-and-append
#     left behind (install.sh's block, docker-prod's hardening block). That file is the defect: its repeated
#     [sshd] is what fail2ban 1.0.2 refuses, and the drop-ins carry everything
#     it enabled. One with any other content is somebody's work: it is left
#     alone and named in the transcript, with a warning when it repeats a
#     section, because then fail2ban cannot start until a hand removes it;
#   - fail2ban enabled and active, PROVEN: the script exits 1 when the unit is
#     not active after its work, with the journal's last lines in the transcript;
#   - /etc/apache2/conf-available/joinery-remoteip.conf, enabled: mod_remoteip
#     trusts X-Forwarded-For only from Cloudflare's published edge ranges
#     (includes/cloudflare_ip_ranges.txt, the same list PHP trusts a
#     CF-Connecting-IP from) and, inside a container, from the host's reverse
#     proxy; and the `combined` / `vhost_combined` log formats record that
#     client (%a) rather than the peer (%h). A jail bans what the log names,
#     so the log must name the client - and must name it ONLY when every hop
#     is a proxy we know. A forged header on a direct connection is never
#     believed, so a ban can never be steered onto a third party;
#   - /etc/apache2/conf-available/joinery-http2.conf, enabled with mod_http2,
#     on a machine whose Apache visitors reach (not a site container) and
#     which runs the event worker model: HTTP/2 over TLS only, twenty
#     requests at once per connection, a 1 MB upload window.
#
# Three callers, one implementation: install.sh (host_housekeeping), the host
# timer (_plugin_installers_start.sh, CORE_INSTALLERS) on every converge, and
# the agent's fail2ban recipe (specs/agent_tier1_recipes.md). It reports sshd
# posture (password authentication, root login) and changes neither: a
# customer's authentication settings are theirs; the guard in front of them is
# ours to keep running.
#
# Contract (docs/plugin_developer_guide.md): idempotent, root, non-interactive,
# exit 0 when not applicable. Exit 1 means fail2ban should be running here and
# is not, or Apache refused the configuration (which is then put back).
#
# Usage:  host_housekeeping.sh [SITENAME] [SITE_ROOT]
#         host_housekeeping.sh --machine ROOT      (a host with no site; ROOT
#                                                   is the support bundle)
#
# Test hooks, honoured only when this is NOT root (a root run uses the real
# machine whatever the environment says, and says once that it ignored them):
#   JOINERY_HOUSEKEEPING_ROOT=<dir>      treat <dir> as / : <dir>/etc/fail2ban and
#                                        <dir>/etc/apache2 are read and written, no
#                                        system command runs (apt, systemctl,
#                                        a2enmod, fail2ban-client). <dir>/.dockerenv
#                                        or <dir>/run/.containerenv makes the run
#                                        believe it is in a container.
#   JOINERY_HOUSEKEEPING_NO_SYSTEMCTL=1  the real /etc, but no system command.

set -u

# How long each section below took, on a line of its own as the next one
# starts ("housekeeping: 2. fail2ban took 1.9s"), so an upgrade's transcript
# says where this installer's time goes. section_mark NAME ends the section
# running and starts NAME; an empty NAME only ends it.
# The clock is bash's own, in microseconds, and no program is started: there
# are some forty marks, and a date and an awk for each took more than half of a
# run that had nothing to do.
SECTION_NAME=""
SECTION_T0="${EPOCHREALTIME/[!0-9]/}"
section_mark() {
    local now="${EPOCHREALTIME/[!0-9]/}" tenths
    if [[ -n "${SECTION_NAME}" ]]; then
        tenths=$(( (now - SECTION_T0 + 50000) / 100000 ))
        (( tenths >= 0 )) || tenths=0      # the clock was set back meanwhile
        echo "housekeeping: ${SECTION_NAME} took $((tenths / 10)).$((tenths % 10))s"
    fi
    SECTION_NAME="${1:-}"
    SECTION_T0="${now}"
}

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
say()  { echo "housekeeping: $*"; }
warn() { echo "housekeeping: WARNING - $*" >&2; }

# A PHP version's php.ini changed: make its FPM read it. Under systemd,
# try-restart, so a version installed but stopped (an older PHP left behind by an
# OS upgrade) stays stopped. In a site container there is no systemd and the
# supervisor runs PHP-FPM: USR2 to its master is PHP-FPM's own graceful reload,
# which re-reads php.ini. $1 the PHP version, $2 what waits for the next start.
restart_php_fpm() {
    local ver="$1" what="$2"
    [[ "${RUN_SYSTEM}" == 1 ]] || return 0
    if [[ "${HAVE_SYSTEMD}" == 1 ]]; then
        systemctl try-restart "php${ver}-fpm" >/dev/null 2>&1 \
            || warn "php${ver}-fpm could not be restarted - ${what} at its next start"
    elif [[ -s "/run/php/php${ver}-fpm.pid" ]]; then
        kill -USR2 "$(cat "/run/php/php${ver}-fpm.pid")" 2>/dev/null \
            || warn "php${ver}-fpm could not be reloaded - ${what} at its next start"
    fi
}

# The graceful one: requests in progress finish first, and the new settings and
# extensions are read all the same. $1 and $2 as above.
reload_php_fpm() {
    local ver="$1" what="$2"
    [[ "${RUN_SYSTEM}" == 1 ]] || return 0
    if [[ "${HAVE_SYSTEMD}" == 1 ]]; then
        systemctl is-active --quiet "php${ver}-fpm" || return 0
        systemctl reload "php${ver}-fpm" >/dev/null 2>&1 \
            || warn "php${ver}-fpm could not be reloaded - ${what} at its next start"
    elif [[ -s "/run/php/php${ver}-fpm.pid" ]]; then
        # A site container: no systemd, the supervisor runs PHP-FPM.
        kill -USR2 "$(cat "/run/php/php${ver}-fpm.pid")" 2>/dev/null \
            || warn "php${ver}-fpm could not be reloaded - ${what} at its next start"
    fi
}

MACHINE=0
if [[ "${1:-}" == "--machine" ]]; then
    MACHINE=1
    SITE_ROOT="${2:-}"
    [[ -n "${SITE_ROOT}" && -d "${SITE_ROOT}" ]] || { warn "--machine needs the bundle root as its argument - skipping"; exit 0; }
else
    SITE_ROOT="${2:-}"
    if [[ -z "${SITE_ROOT}" ]]; then
        SITENAME="${1:-}"
        if [[ -n "${SITENAME}" && -d "/var/www/html/${SITENAME}" ]]; then
            SITE_ROOT="/var/www/html/${SITENAME}"
        else
            SITE_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
        fi
    fi
fi
RANGES_FILE="${SITE_ROOT}/public_html/includes/cloudflare_ip_ranges.txt"

section_mark "mode"
# --- mode --------------------------------------------------------------------
FS_ROOT=""
RUN_SYSTEM=1
if [[ "$(id -u)" == "0" ]]; then
    for _hook in JOINERY_HOUSEKEEPING_ROOT JOINERY_HOUSEKEEPING_NO_SYSTEMCTL JOINERY_HOUSEKEEPING_SANDBOX; do
        if [[ -n "${!_hook:-}" ]]; then
            say "${_hook} is set but this is root - hook ignored"
            unset "${_hook}"
        fi
    done
else
    if [[ -n "${JOINERY_HOUSEKEEPING_ROOT:-}" ]]; then
        FS_ROOT="${JOINERY_HOUSEKEEPING_ROOT%/}"
        RUN_SYSTEM=0
        say "override mode: /etc is ${FS_ROOT}/etc, no system command runs"
    elif [[ -n "${JOINERY_HOUSEKEEPING_NO_SYSTEMCTL:-}" ]]; then
        RUN_SYSTEM=0
        say "no-systemctl mode: files only"
    else
        say "not root - skipping (run: sudo bash ${SCRIPT_DIR}/host_housekeeping.sh)"
        exit 0
    fi
fi

F2B_DIR="${FS_ROOT}/etc/fail2ban"
APACHE_DIR="${FS_ROOT}/etc/apache2"

IN_CONTAINER=0
[[ -f "${FS_ROOT}/.dockerenv" || -f "${FS_ROOT}/run/.containerenv" ]] && IN_CONTAINER=1

HAVE_SYSTEMD=0
if [[ "${RUN_SYSTEM}" == 1 ]] && [[ -d /run/systemd/system ]] && command -v systemctl >/dev/null 2>&1; then
    HAVE_SYSTEMD=1
fi

# Every section writes what it means to put in place to a temporary file first.
# A run that has no room for those would work from cut-off text.
ROOM="$(mktemp)" && head -c 1048576 /dev/zero > "${ROOM}" 2>/dev/null && rm -f -- "${ROOM:?}" || {
    [[ -z "${ROOM}" ]] || rm -f -- "${ROOM}"
    warn "no room for temporary files in ${TMPDIR:-/tmp} - nothing changed"
    exit 1
}

FAILED=0
APACHE_CHANGED=0
F2B_CHANGED=0
# 1 once joinery-remoteip.conf is written, enabled and accepted by Apache: the
# logs name the real client, and only then may a jail read them.
REMOTEIP_OK=0

# Install $2 at $1 only when the content differs; echoes 1 when it wrote.
install_file() {
    local dest="$1" src="$2"
    if [[ -f "${dest}" ]] && cmp -s "${src}" "${dest}"; then
        return 1
    fi
    mkdir -p "$(dirname "${dest}")"
    replace_file "${dest}" "${src}" || return 1
    chmod 644 "${dest}"
    return 0
}

# DEST becomes SRC's text in one step: written beside it, under a name no
# program reads, then renamed over it. A run stopped half way leaves the old
# file whole; written in place, it would leave Apache's main file empty and
# Apache unable to start. A link is followed, and owner and mode are kept.
replace_file() {
    local dest src="$2" tmp
    dest="$(readlink -f -- "$1")" && tmp="$(mktemp "$(dirname "${dest}")/.$(basename "${dest}").XXXXXX")" \
        || { warn "could not write $1"; return 1; }
    if cat "${src}" > "${tmp}" && chmod --reference="$([[ -e "${dest}" ]] && echo "${dest}" || echo "${src}")" "${tmp}" \
        && { [[ ! -e "${dest}" ]] || chown --reference="${dest}" "${tmp}"; } && mv -f -- "${tmp}" "${dest}"; then
        return 0
    fi
    rm -f -- "${tmp}"
    warn "could not write $1"
    return 1
}

# Apache's verdict on the configuration as it now stands: 0 when it parses.
# When it does not, Apache's own words are said and the caller puts back what
# it changed: a configuration that does not parse stops every site on the
# machine at the next reload.
apache_accepts() {
    local parse_out
    parse_out="$(apache2ctl -t 2>&1)" && return 0
    warn "Apache refuses the configuration; putting the previous one back"
    warn "  $(printf '%s' "${parse_out}" | grep -viE 'AH00558|Syntax' | head -3 | tr '\n' ' ')"
    return 1
}

# Make a running Apache read the configuration. At a container's start Apache
# is not up yet and reads it when it comes up.
apache_reload() {
    if pidof apache2 >/dev/null 2>&1; then
        if systemctl reload apache2 >/dev/null 2>&1 || apache2ctl graceful >/dev/null 2>&1; then
            say "Apache reloaded"
        else
            warn "Apache could not be reloaded - the configuration applies at its next restart"
        fi
    else
        say "Apache is not running here yet - the configuration is read when it starts"
    fi
}

# A package's installed version from dpkg's own record (under FS_ROOT in
# override mode), or nothing where it is not installed.
dpkg_installed_version() {
    awk -v want="$1" 'BEGIN { RS = ""; FS = "\n" }
        { p = ""; st = ""; v = ""
          for (i = 1; i <= NF; i++) {
              if ($i ~ /^Package: /) p = substr($i, 10)
              else if ($i ~ /^Status: /) st = substr($i, 9)
              else if ($i ~ /^Version: /) v = substr($i, 10)
          }
          if (p == want && st ~ / installed$/) { print v; exit } }' "${FS_ROOT}/var/lib/dpkg/status" 2>/dev/null
}

# Docker keeps its containers running while it restarts: live-restore in
# daemon.json (merged as JSON, _docker_daemon_json.sh), which the daemon takes
# on a reload, and read back from the running daemon. 0 when it is on.
docker_live_restore_on() {
    local live
    if [[ ! -f "${SCRIPT_DIR}/_docker_daemon_json.sh" ]]; then
        warn "Docker's live-restore: _docker_daemon_json.sh is missing beside this script"
        return 1
    fi
    # shellcheck source=_docker_daemon_json.sh
    . "${SCRIPT_DIR}/_docker_daemon_json.sh"
    export DOCKER_DAEMON_JSON="${FS_ROOT}/etc/docker/daemon.json"
    if [[ "$(docker_daemon_json_get live-restore)" != "true" ]]; then
        if ! docker_daemon_json_set live-restore true; then
            warn "Docker's live-restore could not be written to ${DOCKER_DAEMON_JSON}"
            return 1
        fi
        say "wrote live-restore to ${DOCKER_DAEMON_JSON}: Docker keeps its containers running while it restarts"
        if [[ "${HAVE_SYSTEMD}" == 1 ]] && ! systemctl reload docker >/dev/null 2>&1; then
            warn "Docker did not reload; live-restore applies at its next start"
        fi
    fi
    [[ "${RUN_SYSTEM}" == 1 ]] || return 0
    live="$(timeout 20 docker info --format '{{.LiveRestoreEnabled}}' 2>/dev/null)"
    if [[ "${live}" != "true" ]]; then
        warn "Docker does not report live-restore on (docker info: ${live:-no answer}); its automatic updates stay off"
        return 1
    fi
    return 0
}

section_mark "1. Apache: log the real client, and only when every hop is known"
# --- 1. Apache: log the real client, and only when every hop is known --------
#
# Applicable wherever /etc/apache2 exists: a bare-metal node, the Docker host
# whose Apache proxies to the containers, and the container itself (this runs
# at container start, before Apache, so a reload is skipped there and the
# configuration is read when Apache comes up).
APACHE_CONF="${APACHE_DIR}/conf-available/joinery-remoteip.conf"
if [[ -d "${APACHE_DIR}" ]]; then
    if [[ ! -f "${RANGES_FILE}" ]]; then
        warn "no Cloudflare range list at ${RANGES_FILE} - Apache logging left as it is"
        FAILED=1
    else
        RANGES="$(grep -vE '^[[:space:]]*(#|$)' "${RANGES_FILE}" | tr -d '[:blank:]')"
        if [[ -z "${RANGES}" ]]; then
            warn "${RANGES_FILE} names no range - Apache logging left as it is"
            FAILED=1
        fi
    fi
fi
# A container's gateways, the addresses the host's proxy reaches it from: the
# next hop of its IPv4 and of its IPv6 default route. A site on a network of
# its own has that network's gateways, not Docker's default bridge.
container_gateway4() {
    local hex
    hex="$(awk 'NR > 1 && $2 == "00000000" { print $3; exit }' "${FS_ROOT}/proc/net/route" 2>/dev/null)"
    [[ "${hex}" =~ ^[0-9A-Fa-f]{8}$ && "${hex}" != 00000000 ]] || return 1
    printf '%d.%d.%d.%d' "0x${hex:6:2}" "0x${hex:4:2}" "0x${hex:2:2}" "0x${hex:0:2}"
}
container_gateway6() {
    local hex
    hex="$(awk '$1 == "00000000000000000000000000000000" && $2 == "00" && $5 != "00000000000000000000000000000000" && $10 != "lo" { print $5; exit }' \
        "${FS_ROOT}/proc/net/ipv6_route" 2>/dev/null)"
    [[ "${hex}" =~ ^[0-9a-fA-F]{32}$ ]] || return 1
    printf '%s:%s:%s:%s:%s:%s:%s:%s' "${hex:0:4}" "${hex:4:4}" "${hex:8:4}" "${hex:12:4}" "${hex:16:4}" "${hex:20:4}" "${hex:24:4}" "${hex:28:4}" \
        | sed -E 's/(^|:)0{1,3}([0-9a-fA-F])/\1\2/g'
}
GATEWAYS=""
if [[ "${IN_CONTAINER}" == 1 ]]; then
    GATEWAYS="$(container_gateway4) $(container_gateway6)"
    GATEWAYS="$(echo ${GATEWAYS})"
    [[ -n "${GATEWAYS}" ]] || warn "no default route in ${FS_ROOT}/proc/net/route or ipv6_route, so no proxy in front of this container is trusted and Apache logs the proxy"
fi

if [[ -d "${APACHE_DIR}" && "${FAILED}" == 0 ]]; then
    CANDIDATE="$(mktemp)"
    {
        echo "# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive."
        echo "#"
        echo "# Apache records the real client, not the proxy in front of it, and does so"
        echo "# only when every hop between the client and this server is a proxy we know:"
        echo "# Cloudflare's published edge ranges (public_html/includes/cloudflare_ip_ranges.txt,"
        echo "# the list PHP trusts a CF-Connecting-IP from) and, inside a container, the"
        echo "# host's reverse proxy. A forwarding header on a direct connection is never"
        echo "# believed. fail2ban bans what these logs name, so this is what keeps a ban"
        echo "# on an attacker and off a proxy or a third party."
        echo "<IfModule remoteip_module>"
        echo "RemoteIPHeader X-Forwarded-For"
        if [[ "${IN_CONTAINER}" == 1 ]]; then
            echo "# The host's proxy reaches this container from its network's gateway."
            for gw in ${GATEWAYS}; do
                echo "RemoteIPInternalProxy ${gw}"
            done
            echo "RemoteIPInternalProxy 127.0.0.1"
        fi
        while IFS= read -r range; do
            [[ -n "${range}" ]] && echo "RemoteIPTrustedProxy ${range}"
        done <<< "${RANGES}"
        echo "</IfModule>"
        echo "# PHP believes a proxy's X-Forwarded-Proto only from a proxy this file trusts"
        echo "# (LibraryFunctions::forwarded_headers_trusted()). It cannot see the peer once"
        echo "# mod_remoteip has put the client in REMOTE_ADDR, so Apache says it here:"
        echo "# KNOWN on every request, TRUSTED when the connection's address is not the"
        echo "# client's, which only a proxy trusted above can bring about. A client cannot"
        echo "# set an environment variable."
        echo "<IfModule setenvif_module>"
        echo 'SetEnvIfExpr "true" JOINERY_FORWARDER_KNOWN=1'
        echo 'SetEnvIfExpr "%{CONN_REMOTE_ADDR} != %{REMOTE_ADDR}" JOINERY_FORWARDER_TRUSTED=1'
        echo "</IfModule>"
        echo "# The stock formats with %a (the client mod_remoteip resolved) for %h (the peer)."
        echo 'LogFormat "%v:%p %a %l %u %t \"%r\" %>s %O \"%{Referer}i\" \"%{User-Agent}i\"" vhost_combined'
        echo 'LogFormat "%a %l %u %t \"%r\" %>s %O \"%{Referer}i\" \"%{User-Agent}i\"" combined'
    } > "${CANDIDATE}"

    PREVIOUS=""
    if [[ -f "${APACHE_CONF}" ]]; then
        PREVIOUS="$(mktemp)"
        cp "${APACHE_CONF}" "${PREVIOUS}"
    fi
    if install_file "${APACHE_CONF}" "${CANDIDATE}"; then
        APACHE_CHANGED=1
        say "wrote ${APACHE_CONF} ($(grep -c '^RemoteIPTrustedProxy' "${APACHE_CONF}") trusted edge ranges$([[ "${IN_CONTAINER}" == 1 ]] && echo ", gateway ${GATEWAYS:-none} internal"))"
    fi
    rm -f "${CANDIDATE}"

    if [[ "${RUN_SYSTEM}" == 1 ]]; then
        if command -v a2enmod >/dev/null 2>&1; then
            if [[ ! -e "${APACHE_DIR}/mods-enabled/remoteip.load" ]]; then
                a2enmod -q remoteip >/dev/null 2>&1 && APACHE_CHANGED=1 && say "enabled mod_remoteip"
            fi
            if [[ ! -e "${APACHE_DIR}/conf-enabled/joinery-remoteip.conf" ]]; then
                a2enconf -q joinery-remoteip >/dev/null 2>&1 && APACHE_CHANGED=1 && say "enabled joinery-remoteip.conf"
            fi
        fi
        if [[ "${APACHE_CHANGED}" == 1 ]] && command -v apache2ctl >/dev/null 2>&1; then
            if ! apache_accepts; then
                if [[ -n "${PREVIOUS}" ]]; then
                    cat "${PREVIOUS}" > "${APACHE_CONF}"
                else
                    rm -f "${APACHE_CONF}" "${APACHE_DIR}/conf-enabled/joinery-remoteip.conf"
                fi
                FAILED=1
            else
                apache_reload
            fi
        fi
        # Accepted = the module and the conf are both enabled and nothing above
        # put the previous configuration back.
        if [[ "${FAILED}" == 0 && -e "${APACHE_DIR}/mods-enabled/remoteip.load" && -e "${APACHE_DIR}/conf-enabled/joinery-remoteip.conf" ]]; then
            REMOTEIP_OK=1
        elif [[ "${FAILED}" == 0 ]]; then
            warn "mod_remoteip or joinery-remoteip.conf could not be enabled - Apache logs the peer"
            FAILED=1
        fi
    else
        # Override mode stands in for a2enconf so a second run has nothing to do.
        if [[ ! -e "${APACHE_DIR}/conf-enabled/joinery-remoteip.conf" ]]; then
            mkdir -p "${APACHE_DIR}/conf-enabled"
            ln -s ../conf-available/joinery-remoteip.conf "${APACHE_DIR}/conf-enabled/joinery-remoteip.conf"
            APACHE_CHANGED=1
            say "would run: a2enmod remoteip; a2enconf joinery-remoteip"
        fi
        REMOTEIP_OK=1
    fi
    [[ -n "${PREVIOUS}" ]] && rm -f "${PREVIOUS}"
else
    [[ -d "${APACHE_DIR}" ]] || say "no Apache on this machine - remoteip step skipped"
fi
# A container's image carries a list of its own (Dockerfile.template), wide
# enough for a start without this script: every site network of a host. Apache
# adds the two lists up, so once the one above is in force with this container's
# own gateway, the image's is emptied. Only the image's text is: a list somebody
# wrote stays. The host's proxy comes over IPv4, so that gateway has to be known.
IMAGE_LIST="${APACHE_DIR}/mods-available/remoteip.conf"
if [[ "${IN_CONTAINER}" == 1 && "${REMOTEIP_OK}" == 1 && -f "${IMAGE_LIST}" ]] && container_gateway4 >/dev/null \
    && grep -q '^RemoteIPInternalProxy ' "${IMAGE_LIST}" \
    && ! grep -qvxE '(RemoteIPHeader X-Forwarded-For|RemoteIPInternalProxy (10\.250\.0\.0/16|fd00:250::/32|172\.17\.0\.0/16|127\.0\.0\.1))?' "${IMAGE_LIST}"; then
    CANDIDATE="$(mktemp)"; PREVIOUS="$(mktemp)"
    echo "# The proxies this container trusts are in conf-available/joinery-remoteip.conf (host_housekeeping.sh)." > "${CANDIDATE}"
    if [[ -s "${CANDIDATE}" ]] && cp "${IMAGE_LIST}" "${PREVIOUS}" && install_file "${IMAGE_LIST}" "${CANDIDATE}"; then
        if [[ "${RUN_SYSTEM}" == 1 ]] && command -v apache2ctl >/dev/null 2>&1 && ! apache_accepts; then
            cat "${PREVIOUS}" > "${IMAGE_LIST}"
            FAILED=1
        else
            say "emptied ${IMAGE_LIST}: this container trusts its own gateway, not every site network"
            [[ "${RUN_SYSTEM}" == 0 ]] || apache_reload
        fi
    fi
    rm -f "${CANDIDATE}" "${PREVIOUS}"
fi

section_mark "1a. Apache: HTTP/2 for the visitors who reach it"
# --- 1a. Apache: HTTP/2 for the visitors who reach it -------------------------
#
# A browser fetches a page's ten to twenty files over one connection at once
# instead of six that take turns (specs/apache_http2.md). Server-wide, so a
# single site's vhost and a container host's proxy vhosts are both covered and
# no vhost is rendered again.
#
#   - Over TLS only. Ubuntu's own mods-available/http2.conf also offers h2c,
#     HTTP/2 without TLS, and a2enmod links it beside the module. That link is
#     removed on every run, so the Protocols line here is the only one.
#   - Twenty requests at once per connection: every page fits or nearly does,
#     and a request past it waits in the browser. Each one holds a PHP worker.
#   - An upload window of 1 MB a request. A browser may send only that much
#     before Apache says it has room for more, so an upload moves one window
#     per round trip: Apache's 64 KB default held a 9 ms link to 4 MB a second,
#     and would hold a 100 ms one to 650 KB. 1 MB allows 10 MB a second at
#     100 ms. It is also the most one request can make Apache hold unread, so
#     it is not set higher than uploads need.
#   - Not in a site container: the host's proxy speaks HTTP/1.1 to it, so the
#     module there would be more to patch and nothing gained.
#   - Only under the event worker model: mod_http2 does nothing under prefork.
#   - Inside <IfModule>, so the file is inert, never a parse error, wherever
#     the module is not loaded.
H2_CONF="${APACHE_DIR}/conf-available/joinery-http2.conf"
H2_LINK="${APACHE_DIR}/conf-enabled/joinery-http2.conf"
H2_MOD="${APACHE_DIR}/mods-enabled/http2.load"
H2_STOCK="${APACHE_DIR}/mods-enabled/http2.conf"
if [[ ! -d "${APACHE_DIR}" || "${IN_CONTAINER}" == 1 ]]; then
    :
elif [[ ! -e "${APACHE_DIR}/mods-enabled/mpm_event.load" ]]; then
    say "Apache here does not run the event worker model - HTTP/2 left off"
else
    CANDIDATE="$(mktemp)"
    cat > "${CANDIDATE}" <<'EOF'
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
#
# Visitors' browsers are answered over HTTP/2 when they ask for it over TLS,
# and over HTTP/1.1 otherwise. One connection carries at most twenty requests
# at once; the rest wait their turn in the browser. An upload may run 1 MB
# ahead of what Apache has read (64 KB, Apache's default, slows every upload
# to one small window per round trip).
<IfModule http2_module>
Protocols h2 http/1.1
H2MaxSessionStreams 20
H2WindowSize 1048576
</IfModule>
EOF
    H2_PREVIOUS=""
    if [[ -f "${H2_CONF}" ]]; then
        H2_PREVIOUS="$(mktemp)"
        cp "${H2_CONF}" "${H2_PREVIOUS}"
    fi
    H2_CHANGED=0
    H2_MOD_HERE=0
    H2_STOCK_HERE=0
    H2_FAILED=0
    if install_file "${H2_CONF}" "${CANDIDATE}"; then
        H2_CHANGED=1
        say "wrote ${H2_CONF}"
    fi
    rm -f "${CANDIDATE}"

    if [[ "${RUN_SYSTEM}" == 1 ]]; then
        if command -v a2enmod >/dev/null 2>&1; then
            if [[ ! -e "${H2_MOD}" ]]; then
                a2enmod -q http2 >/dev/null 2>&1 && H2_CHANGED=1 && H2_MOD_HERE=1 && say "enabled mod_http2"
            fi
            if [[ ! -e "${H2_LINK}" ]]; then
                a2enconf -q joinery-http2 >/dev/null 2>&1 && H2_CHANGED=1 && say "enabled joinery-http2.conf"
            fi
        fi
        if [[ -L "${H2_STOCK}" ]] && rm -f "${H2_STOCK}"; then
            H2_CHANGED=1
            H2_STOCK_HERE=1
            say "took Ubuntu's http2.conf out of mods-enabled - it offers HTTP/2 without TLS"
        fi
        if [[ "${H2_CHANGED}" == 1 ]] && command -v apache2ctl >/dev/null 2>&1; then
            if ! apache_accepts; then
                if [[ -n "${H2_PREVIOUS}" ]]; then
                    cat "${H2_PREVIOUS}" > "${H2_CONF}"
                else
                    rm -f "${H2_CONF}" "${H2_LINK}"
                fi
                if [[ "${H2_MOD_HERE}" == 1 ]]; then
                    a2dismod -q http2 >/dev/null 2>&1
                elif [[ "${H2_STOCK_HERE}" == 1 ]]; then
                    ln -s ../mods-available/http2.conf "${H2_STOCK}"
                fi
                H2_FAILED=1
                FAILED=1
            else
                apache_reload
            fi
        fi
        if [[ "${H2_FAILED}" == 0 && ! ( -e "${H2_MOD}" && -e "${H2_LINK}" ) ]]; then
            warn "mod_http2 or joinery-http2.conf could not be enabled - visitors are answered over HTTP/1.1"
            FAILED=1
        fi
    else
        # Override mode stands in for a2enconf so a second run has nothing to do.
        if [[ ! -e "${H2_LINK}" ]]; then
            mkdir -p "${APACHE_DIR}/conf-enabled"
            ln -s ../conf-available/joinery-http2.conf "${H2_LINK}"
            say "would run: a2enmod http2; a2enconf joinery-http2"
        fi
        if [[ -L "${H2_STOCK}" ]] && rm -f "${H2_STOCK}"; then
            say "took Ubuntu's http2.conf out of mods-enabled - it offers HTTP/2 without TLS"
        fi
    fi
    [[ -n "${H2_PREVIOUS}" ]] && rm -f "${H2_PREVIOUS}"
fi

section_mark "1b. Apache: an upload is received whole before PHP is asked"
# --- 1b. Apache: an upload is received whole before PHP is asked --------------
#
# Apache hands PHP-FPM an upload as it arrives, and the PHP worker that takes it
# waits for the rest. A small site has five or six workers, so that many slow
# uploads, from anyone and with no sign-in, stop the site for everybody. Here
# Apache receives the body first (in memory to 16 KB, then a file in /tmp) and
# asks PHP once it has all of it.
#
#   - Those files have a ceiling, in a place of their own. Ubuntu keeps /tmp in
#     memory, so uploads that never finish could fill it for the whole machine.
#     Apache's service gets its own /tmp, 15% of memory, and a /var/tmp it
#     cannot write, since Apache tries that next. Full, it refuses every body
#     over 16 KB (500), a long page saved from an editor as much as a file, and
#     somebody who wants to can keep it full. Pages, sign-in and short forms go
#     on, and nothing outside Apache notices. The settings below go on only
#     once the running Apache has that folder.
#   - A site in a container is covered by the Apache of the machine it runs on,
#     which passes requests to it: the site gets each upload whole, at the speed
#     of the machine. Its own Apache does none of this: it can make no such
#     mount, and what waited there would be on a disk every site shares.
#   - proxy-sendcl is Apache's own switch for this, but it is honoured
#     only when a filter that could change the body's length is in the way.
#     XLATEIN is that filter: mod_charset_lite with no character set named
#     passes every byte through and stays in place. mod_buffer's filter does
#     not: it takes itself out of any request rewritten to another address,
#     and every page is rewritten to serve.php.
#   - 64 MB at most, since a waiting upload takes that room: a form's limit is
#     32 MB (post_max_size) and Drive sends pieces of 8 MB
#     (drive_upload_chunk_bytes, 64 MB at most). Apache's own LimitRequestBody
#     does not apply to a request handed to PHP-FPM.
#   - A body with no stated length is refused (411): it cannot be held to the
#     64 MB, and PHP-FPM is given nothing of one otherwise.
#   - Neither rule is for a connection this machine makes to itself: the
#     document editor saves a whole file over loopback.
#   - Inside <FilesMatch> where this Apache hands PHP to PHP-FPM, so only a
#     request PHP answers is touched, never a static file or the document
#     editor's own addresses; inside <Proxy> on a machine with no PHP-FPM behind
#     Apache, where every address passed on is a site's.
#   - Inside <IfModule>, so the file is inert, never a parse error, wherever
#     the module is not loaded.
UPL_CONF="${APACHE_DIR}/conf-available/joinery-uploads.conf"
UPL_LINK="${APACHE_DIR}/conf-enabled/joinery-uploads.conf"
UPL_MOD="${APACHE_DIR}/mods-enabled/charset_lite.load"
UPL_DROPIN="${FS_ROOT}/etc/systemd/system/apache2.service.d/joinery-uploads.conf"
UPL_TMP="/tmp:rw,size=15%,mode=1777,nosuid,nodev,noexec"
# Written when Apache would not run with its own /tmp: tried again a day later,
# not at every converge, since each try is a restart.
UPL_REFUSED="${FS_ROOT}/var/lib/joinery/apache-uploads-refused"

# Has a process a /tmp of its own? Reads two mountinfo files: a private /tmp
# made the usual way is a folder of the machine's, so on the same device.
upl_own_tmp() {  # MOUNTINFO_OF_PID_1 MOUNTINFO_OF_APACHE
    local machine own
    machine="$(awk '$5 == "/tmp" { d = $3 } END { print d }' "$1" 2>/dev/null)"
    own="$(awk '$5 == "/tmp" { d = $3; t = ""; for (i = 7; i < NF; i++) if ($i == "-") t = $(i + 1) } END { if (t == "tmpfs") print d }' "$2" 2>/dev/null)"
    [[ -n "${own}" && "${own}" != "${machine}" ]]
}
upl_apache_capped() {
    local pid
    pid="$(systemctl show apache2 -p MainPID --value 2>/dev/null)"
    [[ "${pid}" =~ ^[1-9][0-9]*$ ]] && upl_own_tmp /proc/1/mountinfo "/proc/${pid}/mountinfo"
}
# Give Apache's service its own /tmp. Fails when Apache does not run with it;
# it is then put back as it was.
upl_cap_spool() {
    local candidate changed=0
    candidate="$(mktemp)"
    # systemd reads the size as written: a doubled percent sign, as elsewhere
    # in a unit, is a mount that fails.
    cat > "${candidate}" <<EOF
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
#
# Apache's own /tmp, where an upload waits until it is whole (joinery-uploads.conf
# in /etc/apache2): a fixed share of memory, so uploads can fill nothing else.
# /var/tmp cannot be written, because Apache tries it when /tmp is full.
# A restart waits 10 seconds for requests in progress, not 90: an open websocket
# never finishes on its own, and the site is down while Apache waits for it.
[Service]
PrivateTmp=no
TemporaryFileSystem=${UPL_TMP}
TemporaryFileSystem=/var/tmp:ro
TimeoutStopSec=10
EOF
    if [[ -n "$(find "${UPL_REFUSED}" -mmin -1440 2>/dev/null)" ]] && cmp -s "${candidate}" "${UPL_REFUSED}"; then
        rm -f "${candidate}"
        warn "Apache did not run with a /tmp of its own within the last day - not tried again yet"
        return 1
    fi
    # Proved on a program of its own first: an Apache that is stopped now would
    # otherwise find out at its next start, and not start.
    if [[ "${HAVE_SYSTEMD}" == 1 ]] && ! cmp -s "${candidate}" "${UPL_DROPIN}" \
            && ! systemd-run --quiet --wait --collect -p PrivateTmp=no -p "TemporaryFileSystem=${UPL_TMP}" \
                -p "TemporaryFileSystem=/var/tmp:ro" true >/dev/null 2>&1; then
        mkdir -p "$(dirname "${UPL_REFUSED}")"
        cat "${candidate}" > "${UPL_REFUSED}"
        rm -f "${candidate}"
        warn "this machine cannot give a service a /tmp of its own - Apache is left as it is"
        return 1
    fi
    if install_file "${UPL_DROPIN}" "${candidate}"; then
        changed=1
        say "wrote ${UPL_DROPIN}"
    fi
    if [[ "${HAVE_SYSTEMD}" == 0 ]]; then
        [[ "${changed}" == 1 ]] && say "would run: systemctl daemon-reload; systemctl restart apache2"
        rm -f "${candidate}"
        return 0
    fi
    [[ "${changed}" == 1 ]] && systemctl daemon-reload >/dev/null 2>&1
    # Stopped, it has the folder when it starts.
    if ! systemctl is-active --quiet apache2 || upl_apache_capped; then
        rm -f "${candidate}" "${UPL_REFUSED:?}"
        return 0
    fi
    # Apache reads its whole configuration again: one it refuses would leave
    # the site down, for a reason that is not this section's.
    if ! apache2ctl -t >/dev/null 2>&1; then
        rm -f "${candidate}"
        warn "Apache refuses its configuration as it stands - not restarted, so its uploads have no folder of their own yet"
        return 1
    fi
    systemctl restart apache2 >/dev/null 2>&1
    if systemctl is-active --quiet apache2 && upl_apache_capped; then
        say "Apache restarted: a waiting upload is kept in a /tmp of Apache's own, 15% of memory"
        rm -f "${candidate}" "${UPL_REFUSED:?}"
        return 0
    fi
    mkdir -p "$(dirname "${UPL_REFUSED}")"
    cat "${candidate}" > "${UPL_REFUSED}"
    rm -f "${candidate}" "${UPL_DROPIN:?}"
    systemctl daemon-reload >/dev/null 2>&1
    systemctl restart apache2 >/dev/null 2>&1
    warn "Apache did not run with a /tmp of its own; put back as it was"
    return 1
}

# Which requests: the ones PHP-FPM answers here, or every one passed on to a
# site in a container. Neither, nothing is written. A machine that does both
# gets the first only, and its containers' sites are not covered.
UPL_SECTION=""
if [[ "${IN_CONTAINER}" == 0 ]]; then
    if [[ -e "${APACHE_DIR}/mods-enabled/proxy_fcgi.load" ]]; then
        UPL_SECTION='FilesMatch "\.ph(?:ar|p|tml)$"'
    elif [[ -e "${APACHE_DIR}/mods-enabled/proxy_http.load" ]]; then
        UPL_SECTION='Proxy "*"'
    fi
fi
if [[ -n "${UPL_SECTION}" ]] && ! upl_cap_spool; then
    UPL_SECTION=""
    FAILED=1
    warn "a slow upload holds a PHP worker"
    if [[ -e "${UPL_LINK}" ]]; then
        rm -f "${UPL_LINK:?}"
        [[ "${RUN_SYSTEM}" == 1 ]] && apache_reload
    fi
fi
if [[ -n "${UPL_SECTION}" ]]; then
    CANDIDATE="$(mktemp)"
    UPL_TEXT="$(cat <<'EOF'
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
#
# Apache receives an upload whole before it asks PHP, so a slow one holds no PHP
# worker. XLATEIN changes nothing: it is what makes Apache honour proxy-sendcl.
# From outside this machine, an upload states its length and is 64 MB at most.
<IfModule charset_lite_module>
<@SECTION@>
    SetInputFilter XLATEIN
    SetEnv proxy-sendcl 1
    <If "%{CONN_REMOTE_ADDR} != '127.0.0.1' && %{CONN_REMOTE_ADDR} != '::1' && -n %{HTTP:Transfer-Encoding}">
        Redirect 411 "/"
    </If>
    <If "%{CONN_REMOTE_ADDR} != '127.0.0.1' && %{CONN_REMOTE_ADDR} != '::1' && %{HTTP:Content-Length} -gt 67108864">
        Redirect 413 "/"
    </If>
</@END@>
</IfModule>
EOF
)"
    UPL_TEXT="${UPL_TEXT//@SECTION@/"${UPL_SECTION}"}"
    printf '%s\n' "${UPL_TEXT//@END@/"${UPL_SECTION%% *}"}" > "${CANDIDATE}"
    UPL_PREVIOUS=""
    if [[ -f "${UPL_CONF}" ]]; then
        UPL_PREVIOUS="$(mktemp)"
        cp "${UPL_CONF}" "${UPL_PREVIOUS}"
    fi
    UPL_CHANGED=0
    UPL_MOD_HERE=0
    UPL_FAILED=0
    if install_file "${UPL_CONF}" "${CANDIDATE}"; then
        UPL_CHANGED=1
        say "wrote ${UPL_CONF}"
    fi
    rm -f "${CANDIDATE}"

    if [[ "${RUN_SYSTEM}" == 1 ]]; then
        if command -v a2enmod >/dev/null 2>&1; then
            if [[ ! -e "${UPL_MOD}" ]]; then
                a2enmod -q charset_lite >/dev/null 2>&1 && UPL_CHANGED=1 && UPL_MOD_HERE=1 && say "enabled mod_charset_lite"
            fi
            if [[ ! -e "${UPL_LINK}" ]]; then
                a2enconf -q joinery-uploads >/dev/null 2>&1 && UPL_CHANGED=1 && say "enabled joinery-uploads.conf"
            fi
        fi
        if [[ "${UPL_CHANGED}" == 1 ]] && command -v apache2ctl >/dev/null 2>&1; then
            if apache_accepts; then
                apache_reload
            else
                if [[ -n "${UPL_PREVIOUS}" ]]; then
                    cat "${UPL_PREVIOUS}" > "${UPL_CONF}"
                else
                    rm -f "${UPL_CONF}" "${UPL_LINK}"
                fi
                [[ "${UPL_MOD_HERE}" == 1 ]] && a2dismod -q charset_lite >/dev/null 2>&1
                UPL_FAILED=1
                FAILED=1
            fi
        fi
        if [[ "${UPL_FAILED}" == 0 && ! ( -e "${UPL_MOD}" && -e "${UPL_LINK}" ) ]]; then
            warn "mod_charset_lite or joinery-uploads.conf could not be enabled - a slow upload holds a PHP worker"
            FAILED=1
        fi
    elif [[ ! -e "${UPL_LINK}" ]]; then
        # Override mode stands in for a2enconf so a second run has nothing to do.
        mkdir -p "${APACHE_DIR}/conf-enabled"
        ln -s ../conf-available/joinery-uploads.conf "${UPL_LINK}"
        say "would run: a2enmod charset_lite; a2enconf joinery-uploads"
    fi
    [[ -n "${UPL_PREVIOUS}" ]] && rm -f "${UPL_PREVIOUS}"
fi

section_mark "1c. Apache: what no site here uses is off"
# --- 1c. Apache: what no site here uses is off -------------------------------
#
# Ubuntu enables these for any website there might be. Every page here goes
# through serve.php, and the site vhost names what it serves:
#   - listings of a folder (autoindex) and picking a file by the visitor's
#     language (negotiation);
#   - Apache's own password files (auth_basic and what only it needs) and the
#     access rules of Apache 2.2 (access_compat): signing in is the site's;
#   - the folder for CGI programs (serve-cgi-bin) and the JavaScript other
#     Ubuntu packages share (javascript-common);
#   - .htaccess: a file somebody manages to write into a site's folder must not
#     be able to change what Apache does there. The site vhost says so already;
#     this is the default for every other folder.
# A group Apache turns out to need, because a configuration of the owner's names
# it, stays on. Where another program's site is served too (a WordPress, say),
# all of it stays as it is: what that site leans on may be in its .htaccess
# files, which Apache's test of its configuration does not read.
#
# A visitor who stops reading or sending is dropped after 2 minutes, not 5. PHP
# keeps the 5 it had (ProxyTimeout): a long admin page sends nothing until it is
# done, and Timeout alone would cut it.

# The configuration as Apache reads it: every file it includes, a continued
# line joined. A file that another one includes is marked, as which website's
# rules it holds is not known here.
apache_conf() {
    local line f files=()
    [[ "${RUN_SYSTEM}" == 1 ]] && mapfile -t files < <(apache2ctl -t -D DUMP_INCLUDES 2>/dev/null | sed -nE 's/^(  )(  )?(  )*\([0-9*]+\) (\/.*)$/\3\4/p')
    (( ${#files[@]} > 0 )) || files=("${APACHE_DIR}/apache2.conf" "${APACHE_DIR}"/{mods,conf,sites}-enabled/*.conf)
    for line in "${files[@]}"; do
        f="${line#"${line%%[![:space:]]*}"}"
        [[ -f "${f}" ]] || continue
        if [[ "${f}" == "${line}" ]]; then echo "#included 0"; else echo "#included 1"; fi
        cat -- "${f}"; echo
    done 2>/dev/null | sed -e ':a' -e '/\\$/{N;s/\\\n/ /;ba' -e '}'
}
# Every folder a website of this machine is served from, one a line.
served_folders() {
    apache_conf | sed -nE 's/^[[:space:]]*[Dd][Oo][Cc][Uu][Mm][Ee][Nn][Tt][Rr][Oo][Oo][Tt][[:space:]]+"?([^"]*[^"/[:space:]])\/?"?[[:space:]]*$/\1/p' | sort -u
}
# The folder of a site here that is not Joinery's: one with pages of its own
# (an .htaccess or an index.php) and no serve.php. Nothing where there is none.
other_program_site() {
    local folder folders
    mapfile -t folders < <(served_folders)
    for folder in "${folders[@]}"; do
        [[ -e "${FS_ROOT}${folder}/serve.php" ]] && continue
        [[ -e "${FS_ROOT}${folder}/.htaccess" || -e "${FS_ROOT}${folder}/index.php" ]] && { printf '%s\n' "${folder}"; return 0; }
    done
    return 1
}
OTHER_SITE="$(other_program_site)" || OTHER_SITE=""

# A name is a module, conf:NAME or site:NAME. All read APACHE_CONFDIR, as
# Apache's own commands do, so a switch can be tried on a copy.
apache_enabled_files() {
    local dir="${APACHE_CONFDIR:-${APACHE_DIR}}"
    case "$1" in
        conf:*) echo "${dir}/conf-enabled/${1#conf:}.conf" ;;
        site:*) echo "${dir}/sites-enabled/${1#site:}.conf" ;;
        *)      printf '%s\n' "${dir}/mods-enabled/$1.load" "${dir}/mods-enabled/$1.conf" ;;
    esac
}
apache_is_on() {
    local f files
    mapfile -t files < <(apache_enabled_files "$1")
    for f in "${files[@]}"; do
        [[ -e "${f}" || -L "${f}" ]] && return 0
    done
    return 1
}
apache_switch_off() {
    local n
    for n in "$@"; do
        case "${n}" in
            conf:*) a2disconf -q "${n#conf:}" ;;
            site:*) a2dissite -q "${n#site:}" ;;
            *)      a2dismod -f -q "${n}" ;;
        esac
    done >/dev/null 2>&1
}
apache_off() {  # WHAT NAME...
    local what="$1" n name on=() off=() still=() before=() f try
    shift
    for n in "$@"; do apache_is_on "${n}" && on+=("${n}"); done
    (( ${#on[@]} > 0 )) || return 0
    if [[ "${RUN_SYSTEM}" != 1 ]]; then
        for n in "${on[@]}"; do
            while IFS= read -r f; do rm -f -- "${f:?}"; done < <(apache_enabled_files "${n}")
        done
        say "would switch off ${what}: ${on[*]}"
        return 0
    fi
    # A configuration that is broken already says nothing about this group.
    apache2ctl -t >/dev/null 2>&1 || return 0
    # Tried on a copy first: a group that is needed is found out there on every
    # run, and the machine's own files parse at every moment.
    try="$(mktemp -d)" || { warn "no room to try switching off ${what}: left on"; return 0; }
    cp -a "${APACHE_DIR}/." "${try}/" || { rm -rf -- "${try:?}"; warn "no room to try switching off ${what}: left on"; return 0; }
    if ! ( export APACHE_CONFDIR="${try}" APACHE_STATE_DIRECTORY="${try}/state"
           apache_switch_off "${on[@]}"; apache2ctl -t ) >/dev/null 2>&1; then
        rm -rf -- "${try:?}"
        say "${what} stays on: this machine's Apache configuration uses it"
        return 0
    fi
    rm -rf -- "${try:?}"
    # Switching a module off takes with it every module that needs it, so what
    # is put back is whatever has gone, not only what was named here.
    before=("${APACHE_DIR}"/mods-enabled/*.load "${APACHE_DIR}"/{conf,sites}-enabled/*.conf)
    apache_switch_off "${on[@]}"
    if ! apache2ctl -t >/dev/null 2>&1; then
        # A configuration that names its files by their full path is read past the copy.
        for f in "${before[@]}"; do
            [[ -e "${f}" ]] && continue
            name="$(basename "${f}")"
            case "${f}" in
                */mods-enabled/*) a2enmod -q "${name%.load}" ;;
                */conf-enabled/*) a2enconf -q "${name%.conf}" ;;
                *)                a2ensite -q "${name%.conf}" ;;
            esac >/dev/null 2>&1
        done
        if apache2ctl -t >/dev/null 2>&1; then
            say "${what} stays on: this machine's Apache configuration uses it"
        else
            warn "Apache refuses its configuration after ${what} was put back: ${on[*]}"
            FAILED=1
        fi
        return 0
    fi
    # Looked at again: Apache's command leaves a file that is no link of its own.
    for n in "${on[@]}"; do if apache_is_on "${n}"; then still+=("${n}"); else off+=("${n}"); fi; done
    (( ${#still[@]} == 0 )) || warn "could not switch off ${what}: ${still[*]} (a file of its own in ${APACHE_DIR}, not a link; remove it by hand)"
    (( ${#off[@]} == 0 )) || { say "switched off ${what}: ${off[*]}"; APACHE_DUE=1; }
}

# A configuration file of ours, enabled; with --remove it goes, and its link
# with it. Where Apache refuses the change, what was there is put back.
apache_own_conf() {  # NAME CANDIDATE|--remove
    local conf="${APACHE_DIR}/conf-available/$1.conf" link="${APACHE_DIR}/conf-enabled/$1.conf" previous="" changed=0 linked=0
    [[ -e "${link}" || -L "${link}" ]] && linked=1
    [[ "${2:-}" == --remove || -s "${2:-}" ]] || { warn "no room to write ${conf}: left as it is"; return 0; }
    if [[ -f "${conf}" ]]; then
        previous="$(mktemp)" && cp "${conf}" "${previous}" \
            || { [[ -z "${previous}" ]] || rm -f -- "${previous}"; warn "no room to keep a copy of ${conf}: left as it is"; return 0; }
    fi
    if [[ "$2" == --remove ]]; then
        [[ "${linked}" == 1 || -n "${previous}" ]] || return 0
        rm -f -- "${link:?}" "${conf:?}"
        say "removed ${conf}"
        changed=1
    else
        if install_file "${conf}" "$2"; then say "wrote ${conf}"; changed=1; fi
        if [[ -e "${conf}" && ! -e "${link}" ]]; then
            mkdir -p "${APACHE_DIR}/conf-enabled"
            ln -sfn "../conf-available/$1.conf" "${link}"
            say "enabled $1.conf"
            changed=1
        fi
    fi
    if [[ "${changed}" == 1 && "${RUN_SYSTEM}" == 1 ]] && command -v apache2ctl >/dev/null 2>&1; then
        if apache_accepts; then
            APACHE_DUE=1
        else
            if [[ -n "${previous}" ]]; then install_file "${conf}" "${previous}" || true; else rm -f -- "${conf:?}"; fi
            if [[ "${linked}" == 1 ]]; then ln -sfn "../conf-available/$1.conf" "${link}"; else rm -f -- "${link:?}"; fi
            FAILED=1
        fi
    fi
    [[ -z "${previous}" ]] || rm -f -- "${previous}"
}
# Apache's main file becomes CANDIDATE's text, unless Apache refuses it.
APACHE_MAIN="${APACHE_DIR}/apache2.conf"
apache_main_becomes() {  # CANDIDATE
    local previous took=1
    previous="$(mktemp)" && cp "${APACHE_MAIN}" "${previous}" || { [[ -z "${previous}" ]] || rm -f -- "${previous}"; warn "could not keep a copy of ${APACHE_MAIN}: not changed"; return 1; }
    if replace_file "${APACHE_MAIN}" "$1"; then
        if [[ "${RUN_SYSTEM}" == 1 ]] && ! apache_accepts; then
            replace_file "${APACHE_MAIN}" "${previous}"
            FAILED=1
        else
            APACHE_DUE=1 took=0
        fi
    fi
    rm -f -- "${previous}"
    return "${took}"
}

APACHE_DUE=0
if [[ -d "${APACHE_DIR}/mods-enabled" ]]; then
    if [[ -n "${OTHER_SITE}" ]]; then
        say "another site is served here (${OTHER_SITE}): what Apache and PHP have on stays on"
    else
        apache_off "folder listings" autoindex
        apache_off "choosing a file by language" negotiation conf:localized-error-pages
        apache_off "Apache 2.2's access rules" access_compat
        apache_off "password files" auth_basic authn_file authz_user authn_core
        apache_off "the CGI folder" conf:serve-cgi-bin
        apache_off "Ubuntu's shared JavaScript" conf:javascript-common

        # install.sh's two blocks in apache2.conf, by their own words; another
        # folder's rule is the owner's.
        HTA_BLOCKS='/^<Directory \/var\/www(\/|\/html)>/,/^<\/Directory>/'
        if [[ -f "${APACHE_MAIN}" ]] && sed -nE "${HTA_BLOCKS}p" "${APACHE_MAIN}" | grep -qE '^[[:space:]]*AllowOverride All[[:space:]]*$'; then
            if CANDIDATE="$(mktemp)" && sed -E "${HTA_BLOCKS}s/^([[:space:]]*)AllowOverride All[[:space:]]*\$/\1AllowOverride None/" "${APACHE_MAIN}" > "${CANDIDATE}"; then
                apache_main_becomes "${CANDIDATE}" && say "switched off .htaccess in ${APACHE_MAIN}"
            else
                warn "no room to rewrite ${APACHE_MAIN}: left as it is"
            fi
            rm -f "${CANDIDATE}"
        fi
    fi

    CANDIDATE="$(mktemp)"
    cat > "${CANDIDATE}" <<'EOF'
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
#
# A visitor who stops reading or sending is dropped after 2 minutes. What is
# behind Apache (PHP, or a site this machine passes requests on to) has 5: a
# long admin page sends nothing until it is done.
Timeout 120
<IfModule proxy_module>
    ProxyTimeout 300
</IfModule>
EOF
    apache_own_conf joinery-timeouts "${CANDIDATE}"
    rm -f "${CANDIDATE}"
fi

section_mark "1d. Apache: beside its pages, nothing in a site's folder is served"
# --- 1d. Apache: beside its pages, nothing in a site's folder is served -------
#
# A site's folder holds its settings, keys, logs, backups and private uploads
# beside public_html. Its own vhost serves public_html and static_files only,
# but any other website of the machine whose folder lies above it serves the
# rest. Ubuntu's default site is one: /var/www/html, for whoever asks for the
# machine by its address. So, as install.sh leaves a new machine:
#   - Ubuntu's default sites are off, unless somebody changed one or has pages
#     in that folder;
#   - a request no vhost claims gets an empty folder, not /var/www/html.
# And for any other such website, now or later: Apache refuses each Joinery
# site's folder to every website, and the site's vhost opens its two (the longer
# path wins). Where something inside the folder is served by no rule of its own,
# or that cannot be told, the refusal could close it: said, and that site is
# left out.

# The first of somebody's pages in FOLDER or one folder down. Ubuntu's own page
# is nobody's, and a Joinery site's folder has its pages in public_html.
pages_in() {  # FOLDER
    local f
    for f in "${FS_ROOT}$1"/{,*/}{index.html,index.htm,index.php,.htaccess}; do
        [[ -e "${f}" && ! -e "${f%/*}/public_html/serve.php" ]] || continue
        [[ "${f}" == */index.html ]] && grep -qE '<title>Apache2 (Ubuntu|Debian) Default Page' "${f}" && continue
        printf '%s\n' "${f#"${FS_ROOT}"}"
        return 0
    done
    return 1
}
# Is sites-available/NAME.conf as Ubuntu's apache2 package ships it (dpkg's own record)?
ubuntus_own_site() {  # NAME
    local shipped
    shipped="$(awk -v f="/etc/apache2/sites-available/$1.conf" '$1 == f && length($2) == 32 { print $2; exit }' "${FS_ROOT}/var/lib/dpkg/status" 2>/dev/null)"
    [[ -n "${shipped}" && "$(md5sum < "${APACHE_DIR}/sites-enabled/$1.conf" 2>/dev/null)" == "${shipped} "* ]]
}
# A Joinery site's folder, or the one made beside it for its test site.
joinery_folder() {  # FOLDER
    [[ -e "${FS_ROOT}$1/public_html/serve.php" || -e "${FS_ROOT}$1/config/Globalvars_site.php" ]] || [[ "$1" == *_test && -e "${FS_ROOT}${1%_test}/public_html/serve.php" ]]
}
# Is everything inside FOLDER that a website may serve opened by a rule of its
# own? The configuration on stdin. Prints one line:
#   opened                    yes, all of it
#   unopened PATH             PATH is served, and no rule opens it
#   unknown DIRECTIVE PATH    nor PATH, and what DIRECTIVE does with it is not known here
# and anything else, or nothing, where it cannot tell. The answer is a word, as
# an exit status is also what a reading that never ran leaves behind.
#
# Whatever a directive names inside the folder may be served, but for the few
# that only write there or read it for Apache itself. A rule opens it when it is
# that website's or the machine's, and stands in the <Directory> block itself:
# inside <Files>, <Limit> or a condition it opens less, or only sometimes.
apache_unopened() {  # FOLDER
    awk -v site="$1/" '
        function opened(p, w,  i) {
            for (i = 1; i <= n[w]; i++) if (p == rule[w, i] || index(p, rule[w, i] "/") == 1) return 1
            return 0
        }
        function serves(p) { served[++all] = p; by[all] = web; how[all] = known ? "" : $1 }
        $1 == "#included" { nested = $2; web = depth = hidden = 0; dir = ""; next }
        $1 ~ /^#/ { next }
        { d = tolower($1) }
        d == "<virtualhost" { web = ++webs; outer = hidden; hidden = 0; next }
        d == "</virtualhost>" { web = 0; hidden = outer; next }
        d == "<directory" {
            dir = $0; sub(/^[^<]*<[^[:space:]]+[[:space:]]+/, "", dir); sub(/[[:space:]]*>[[:space:]]*$/, "", dir)
            gsub(/^["\047]|["\047]$/, "", dir); sub(/\/+$/, "", dir); next
        }
        d == "</directory>" { dir = ""; next }
        d ~ /^<\// { if (depth > 0) hidden -= hid[depth--]; next }
        d ~ /^</ {
            hid[++depth] = !(d ~ /^<require(any|all)>?$/ || tolower($0) ~ /<ifmodule[[:space:]]+"?(mod_authz_core\.c|authz_core_module)/)
            hidden += hid[depth]; next
        }
        d == "authmerging" && tolower($2) != "off" { unsure = 1 }
        d == "require" { if (tolower($2) == "all" && tolower($3) == "granted" && !nested && !hidden && index(dir, site) == 1) rule[web, ++n[web]] = dir; next }
        d ~ /^(errorlog|customlog|transferlog|ssl.*|authuserfile|define|setenv|include.*|php_(admin_)?(value|flag))$/ { next }
        { known = (d ~ /^(documentroot|alias|aliasmatch|scriptalias|scriptaliasmatch|wsgiscriptalias|wsgiscriptaliasmatch|rewriterule)$/) }
        {
            for (rest = $0; i = index(rest, site); rest = substr(rest, i + length(site))) {
                p = substr(rest, i); sub(/["\047[:space:]].*$/, "", p); sub(/\/+$/, "", p)
                if (p "/" == site) continue
                serves(p); seen = 1
            }
        }
        known && d != "rewriterule" && index($0, "${") { serves(substr($0, index($0, "${"))) }
        END {
            if (unsure || !seen) exit
            for (i = 1; i <= all; i++) if (!opened(served[i], by[i]) && !(by[i] && opened(served[i], 0))) {
                print (how[i] == "" ? "unopened" : "unknown " how[i]) " " served[i]; exit
            }
            print "opened"
        }'
}
if [[ -d "${APACHE_DIR}/sites-enabled" ]]; then
    # A container site's folder on its host holds the logs of the host's proxy.
    if compgen -G "${FS_ROOT}/var/www/html/*/public_html/serve.php" >/dev/null || compgen -G "${FS_ROOT}/var/www/html/*/logs" >/dev/null; then
        for name in 000-default default-ssl; do
            apache_is_on "site:${name}" || continue
            # An owner's own site under Ubuntu's name, serving some other folder.
            grep -qiE '^[[:space:]]*DocumentRoot[[:space:]]+"?/var/www(/html)?/?"?[[:space:]]*$' "${APACHE_DIR}/sites-enabled/${name}.conf" || continue
            if ! ubuntus_own_site "${name}"; then
                say "the site ${name} stays on, though it serves the folder above this machine's sites: it is not Ubuntu's own any more"
            elif SOMEBODYS="$(pages_in /var/www/html)"; then
                say "Ubuntu's site ${name} stays on: it serves ${SOMEBODYS}"
            else
                apache_off "Ubuntu's default site, which serves /var/www/html to whoever asks for the machine by its address" "site:${name}"
            fi
        done
        if [[ -f "${APACHE_MAIN}" && -f "${SCRIPT_DIR}/_host_files.sh" ]] && ! apache_conf | awk '
                { d = tolower($1) }
                d == "<virtualhost" { web = 1 }
                d == "</virtualhost>" { web = 0 }
                d == "documentroot" && !web { found = 1 }
                END { exit !found }'; then
            # shellcheck source=/dev/null
            . "${SCRIPT_DIR}/_host_files.sh"
            if CANDIDATE="$(mktemp)" && { cat "${APACHE_MAIN}" && host_files_unmatched_root; } > "${CANDIDATE}"; then
                mkdir -p "${FS_ROOT}/var/www/unmatched" && chmod 755 "${FS_ROOT}/var/www/unmatched"
                apache_main_becomes "${CANDIDATE}" && say "a request no site claims gets the empty /var/www/unmatched (${APACHE_MAIN})"
            else
                warn "no room to rewrite ${APACHE_MAIN}: left as it is"
            fi
            rm -f "${CANDIDATE}"
        fi
    fi

    SITE_FOLDERS=""
    APACHE_TEXT="$(apache_conf)"
    while IFS= read -r folder; do
        # One inside another site's pages is that site's to show.
        [[ "${folder}" == */public_html && "${folder}" != */public_html/* && -d "${FS_ROOT}${folder}" ]] || continue
        site_folder="${folder%/public_html}"
        joinery_folder "${site_folder}" || continue
        left="so ${site_folder} is not closed to this machine's other sites"
        answer="$(apache_unopened "${site_folder}" <<< "${APACHE_TEXT}")"
        case "${answer}" in
            opened)       SITE_FOLDERS+="<Directory \"${site_folder}\">"$'\n    Require all denied\n</Directory>\n' ;;
            "unopened "*) warn "${answer#unopened } is served by no rule of its own, ${left}" ;;
            "unknown "*)  read -r _ directive named <<< "${answer}"
                          warn "a ${directive} line names ${named}, and whether that serves it is not known here, ${left}" ;;
            *)            warn "could not tell what the websites here serve from it, ${left}" ;;
        esac
    done < <(served_folders)
    if [[ -z "${SITE_FOLDERS}" ]]; then
        apache_own_conf joinery-site-folders --remove
    elif CANDIDATE="$(mktemp)" && printf '%s\n' \
            "# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive." \
            "#" \
            "# A site's settings, keys, logs and backups lie beside its public_html. No" \
            "# website of this machine serves them; the site's own vhost opens public_html" \
            "# and static_files." "${SITE_FOLDERS%$'\n'}" > "${CANDIDATE}"; then
        apache_own_conf joinery-site-folders "${CANDIDATE}"
        rm -f "${CANDIDATE}"
    else
        warn "no room to write joinery-site-folders.conf: left as it is"
        [[ -z "${CANDIDATE}" ]] || rm -f "${CANDIDATE}"
    fi
fi
if [[ "${APACHE_DUE}" == 1 && "${RUN_SYSTEM}" == 1 ]] && command -v apache2ctl >/dev/null 2>&1; then
    apache_reload
fi

section_mark "2. fail2ban"
# --- 2. fail2ban -------------------------------------------------------------
#
# A container has no systemd and runs no fail2ban; the host in front of it
# does. In override mode the temp copy of /etc/fail2ban decides.
F2B_APPLICABLE=0
if [[ "${RUN_SYSTEM}" == 1 ]]; then
    # Its jails watch sshd and Apache. A machine with neither (the mail relay,
    # whose first boot removes sshd) gets no fail2ban: it would be a root log
    # reader watching nothing (specs/security_fixes_on_relay_and_dns.md B5).
    # One already installed is left to its own configuration.
    F2B_WATCHES=0
    [[ -x "${FS_ROOT}/usr/sbin/sshd" || -d "${APACHE_DIR}" ]] && F2B_WATCHES=1
    if [[ "${HAVE_SYSTEMD}" == 1 && "${IN_CONTAINER}" == 0 && "${F2B_WATCHES}" == 0 ]] \
            && ! command -v fail2ban-server >/dev/null 2>&1; then
        say "no sshd and no Apache here - nothing for fail2ban to watch, so it is not installed"
    elif [[ "${HAVE_SYSTEMD}" == 1 && "${IN_CONTAINER}" == 0 ]]; then
        F2B_APPLICABLE=1
        if ! command -v fail2ban-server >/dev/null 2>&1; then
            say "installing fail2ban"
            if ! DEBIAN_FRONTEND=noninteractive apt-get install -y -q fail2ban >/dev/null 2>&1; then
                warn "fail2ban could not be installed"
                FAILED=1
                F2B_APPLICABLE=0
            fi
        fi
    else
        say "no systemd here - fail2ban is the host's, not this container's"
    fi
else
    [[ -d "${F2B_DIR}" ]] && F2B_APPLICABLE=1
fi

# The first log of a site that the running fail2ban does not read, or nothing.
f2b_unread_log() {
    local jail kind log read
    for jail in badbots:access auth:error; do
        kind="${jail#*:}"
        read="$(fail2ban-client get "apache-${jail%%:*}" logpath 2>/dev/null)" || continue
        for log in "${FS_ROOT}"/var/www/html/*/logs/"${kind}.log" "${FS_ROOT}"/var/www/html/*/logs/"proxy_${kind}.log"; do
            [[ -f "${log}" ]] || continue
            grep -qF -- "- ${log} " <<< "${read//$'\n'/ } " || { echo "${log}"; return 0; }
        done
    done
}

if [[ "${F2B_APPLICABLE}" == 1 ]]; then
    mkdir -p "${F2B_DIR}/jail.d"

    CANDIDATE="$(mktemp)"
    cat > "${CANDIDATE}" <<'EOF'
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
# One drop-in, written whole: the [sshd] section jail.conf already declares is
# enabled here, never repeated in a jail.local.
[sshd]
enabled = true
bantime = 1h
findtime = 10m
maxretry = 3
EOF
    if install_file "${F2B_DIR}/jail.d/joinery-sshd.local" "${CANDIDATE}"; then
        F2B_CHANGED=1
        say "wrote ${F2B_DIR}/jail.d/joinery-sshd.local"
    fi

    if [[ "${REMOTEIP_OK}" == 1 ]]; then
        cat > "${CANDIDATE}" <<'EOF'
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
# The sites log under /var/www/html/<site>/logs rather than /var/log/apache2
# (a Docker host's proxy vhosts as proxy_*.log there), so every jail watches
# all of them. A ban lands on the address Apache logged, which
# conf-available/joinery-remoteip.conf makes the real client and never a
# proxy we know: direct attackers are banned, and behind an edge the ban is
# inert rather than harmful. This file exists only while that configuration
# is enabled and accepted; without it the log would name the edge.
#
# backend = auto on every jail: Ubuntu's jail.d/defaults-debian.conf sets the
# DEFAULT backend to systemd, under which a jail reads the journal and ignores
# its logpath - Apache writes files, not journal entries, so a jail left on
# the default watches nothing.
[apache-auth]
enabled = true
backend = auto
logpath = %(apache_error_log)s
          /var/www/html/*/logs/error.log
          /var/www/html/*/logs/proxy_error.log

[apache-badbots]
enabled = true
backend = auto
logpath = %(apache_access_log)s
          /var/www/html/*/logs/access.log
          /var/www/html/*/logs/proxy_access.log

[apache-noscript]
enabled = true
backend = auto
logpath = %(apache_error_log)s
          /var/www/html/*/logs/error.log
          /var/www/html/*/logs/proxy_error.log

[apache-overflows]
enabled = true
backend = auto
logpath = %(apache_error_log)s
          /var/www/html/*/logs/error.log
          /var/www/html/*/logs/proxy_error.log
EOF
        if install_file "${F2B_DIR}/jail.d/joinery-apache.local" "${CANDIDATE}"; then
            F2B_CHANGED=1
            say "wrote ${F2B_DIR}/jail.d/joinery-apache.local"
        fi
        # Ubuntu's own pattern for this jail has three .* over text the visitor
        # writes, so its time grows with the cube of a line's length: 40 s for
        # one 8 KB request, and fail2ban, one Python process, bans nobody on any
        # jail meanwhile, SSH's included. This one reads each field once.
        cat > "${CANDIDATE}" <<'EOF'
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
# The bots are apache-badbots.conf's; the pattern reads a line in one pass,
# where that file's takes minutes over a long line made for it.
[Definition]
failregex = ^<HOST> -[^"]*"(?:GET|POST|HEAD) [^"\\]*(?:\\.[^"\\]*)*" [-\d ]+ "[^"\\]*(?:\\.[^"\\]*)*" "(?:%(badbots)s|%(badbotscustom)s)"$
EOF
        mkdir -p "${F2B_DIR}/filter.d"
        if install_file "${F2B_DIR}/filter.d/apache-badbots.local" "${CANDIDATE}"; then
            F2B_CHANGED=1
            say "wrote ${F2B_DIR}/filter.d/apache-badbots.local"
        fi
    elif [[ -f "${F2B_DIR}/jail.d/joinery-apache.local" ]]; then
        rm -f "${F2B_DIR}/jail.d/joinery-apache.local"
        F2B_CHANGED=1
        if [[ -d "${APACHE_DIR}" ]]; then
            say "removed jail.d/joinery-apache.local: Apache does not log the real client here (see above), and a jail on a log that names the peer would ban the edge in front of us"
        else
            say "removed jail.d/joinery-apache.local (no Apache on this machine)"
        fi
    elif [[ -d "${APACHE_DIR}" ]]; then
        say "Apache jails not enabled: Apache does not log the real client here (see above)"
    fi
    rm -f "${CANDIDATE}"

    # jail.local: a copy of jail.conf with an enabling block appended is the
    # defect (the copy already declares [sshd]; the block declares it again)
    # and is removed - the drop-ins carry everything it enabled. The block is
    # recognised by shape, not text: install.sh's and docker-prod's differ in
    # wording, and both are nothing but section headers, `enabled` and a ban
    # policy. Anything else is somebody's work and is left exactly as it is.
    if [[ -f "${F2B_DIR}/jail.local" ]]; then
        if [[ -f "${F2B_DIR}/jail.conf" ]]; then
            conf_size="$(stat -c %s "${F2B_DIR}/jail.conf")"
            appended=""
            if head -c "${conf_size}" "${F2B_DIR}/jail.local" | cmp -s - "${F2B_DIR}/jail.conf"; then
                appended="$(tail -c +"$((conf_size + 1))" "${F2B_DIR}/jail.local" | grep -vE '^[[:space:]]*(#|$)')"
            fi
            # Ours: every line enables a jail or sets a ban policy, and every
            # jail named is one the drop-ins above carry - a block enabling
            # anything else (nginx-http-auth, say) would be lost with the file.
            ours=0
            if [[ -n "${appended}" ]] \
                && ! grep -qvE '^[[:space:]]*(\[[A-Za-z0-9_-]+\][[:space:]]*|(enabled|bantime|findtime|maxretry)[[:space:]]*=.*)$' <<< "${appended}" \
                && ! grep -oE '^\[[A-Za-z0-9_-]+\]' <<< "${appended}" | grep -qvE '^\[(sshd|apache-auth|apache-badbots|apache-noscript|apache-overflows)\]$'; then
                ours=1
            fi
            if [[ "${ours}" == 1 ]]; then
                enabled_here="$(printf '%s\n' "${appended}" | grep -oE '^\[[A-Za-z0-9_-]+\]' | tr -d '[]' | tr '\n' ' ')"
                rm -f "${F2B_DIR}/jail.local"
                F2B_CHANGED=1
                say "removed ${F2B_DIR}/jail.local: it was jail.conf with a block enabling ${enabled_here}appended - sections jail.conf already declares, and a repeated section is what kept fail2ban from starting (the drop-ins under jail.d enable the same jails)"
            else
                say "${F2B_DIR}/jail.local was hand-edited - left as it is (the drop-ins under jail.d compose with it)"
                repeated="$(grep -oE '^\[[A-Za-z0-9_-]+\]' "${F2B_DIR}/jail.local" | sort | uniq -d | tr '\n' ' ')"
                if [[ -n "${repeated}" ]]; then
                    warn "jail.local declares ${repeated}more than once; fail2ban 1.0.2 refuses a repeated section and will not start until the file is fixed by hand"
                fi
            fi
        else
            say "${F2B_DIR}/jail.local exists and there is no jail.conf to compare it with - left as it is"
        fi
    fi

    if [[ "${RUN_SYSTEM}" == 1 ]]; then
        systemctl enable fail2ban >/dev/null 2>&1 || true
        # A jail watches the files its paths named when fail2ban started. A site
        # installed since has logs it does not read, until it starts again.
        f2b_unread=""
        if [[ "${F2B_CHANGED}" != 1 && -f "${F2B_DIR}/jail.d/joinery-apache.local" ]] && systemctl is-active --quiet fail2ban; then
            f2b_unread="$(f2b_unread_log)"
        fi
        [[ -z "${f2b_unread}" ]] || say "fail2ban does not read ${f2b_unread} yet"
        if [[ "${F2B_CHANGED}" == 1 || -n "${f2b_unread}" ]] || ! systemctl is-active --quiet fail2ban; then
            say "starting fail2ban"
            systemctl restart fail2ban >/dev/null 2>&1 || true
            sleep 2
        fi
        # PROOF, not a report of what was written: the unit is active and the
        # sshd jail answers. Otherwise the journal's last lines and exit 1.
        if systemctl is-active --quiet fail2ban; then
            status=""
            for _try in 1 2 3 4 5; do
                status="$(fail2ban-client status sshd 2>/dev/null)" && break
                sleep 1
            done
            if [[ -n "${status}" ]]; then
                say "fail2ban active; sshd jail: $(printf '%s\n' "${status}" | grep -E 'Currently banned|Total banned' | sed -E 's/^[[:space:]|`-]+//' | tr '\n' ';' | sed 's/;$//')"
            else
                warn "fail2ban is active but the sshd jail does not answer"
                fail2ban-client status 2>&1 | sed 's/^/housekeeping:   /' || true
                FAILED=1
            fi
        else
            warn "fail2ban is NOT active after configuration"
            journalctl -u fail2ban -n 15 --no-pager 2>/dev/null | sed 's/^/housekeeping:   /' >&2 || true
            FAILED=1
        fi
    else
        say "would run: systemctl enable --now fail2ban; fail2ban-client status sshd"
    fi
fi

section_mark "3. sshd posture: reported, never changed"
# --- 3. sshd posture: reported, never changed ---------------------------------
if [[ "${RUN_SYSTEM}" == 1 ]] && command -v sshd >/dev/null 2>&1; then
    posture="$(sshd -T 2>/dev/null | grep -iE '^(passwordauthentication|permitrootlogin) ' | tr '\n' ' ')"
    [[ -n "${posture}" ]] && say "sshd: ${posture}(reported, not changed)"
fi

section_mark "4. Host files, written when absent"

# Is this version's PHP-FPM on the machine? Its settings folder does not say so:
# removing the package leaves /etc/php/<version> behind while any file of ours
# or the owner's is in it. The program or its service file does.
php_fpm_here() {  # VERSION
    [[ -e "${FS_ROOT}/usr/sbin/php-fpm$1" || -e "${FS_ROOT}/usr/lib/systemd/system/php$1-fpm.service" ]]
}

# The platform's own files in the settings folder of a PHP version that is no
# longer here, each written by name by a script of ours; the folders go when
# that empties them. The owner's files stay. A new file of ours in a PHP
# settings folder is added to this list too, or the folder never empties.
php_sweep_gone() {
    local d v f n
    for d in "${FS_ROOT}"/etc/php/*/fpm; do
        [[ -d "${d}" ]] || continue
        v="$(basename "$(dirname "${d}")")"
        [[ "${v}" =~ ^[0-9]+\.[0-9]+$ ]] || continue
        php_fpm_here "${v}" && continue
        n=0
        for f in pool.d/zz-joinery-status.conf pool.d/zz-joinery-memory.conf pool.d/zz-joinery-sandbox.conf \
                 conf.d/99-joinery-sandbox.ini conf.d/99-joinery-ffi.ini conf.d/99-joinery-data-root.ini \
                 conf.d/99-joinery-web.ini; do
            [[ -e "${d}/${f}" || -L "${d}/${f}" ]] || continue
            rm -f -- "${d:?}/${f}" 2>/dev/null && n=$((n + 1))
        done
        [[ "${n}" == 0 ]] && continue
        rmdir "${d}/pool.d" "${d}/conf.d" "${d}" "${d%/fpm}" 2>/dev/null || true
        say "removed ${n} settings file(s) of ours for PHP ${v}: that PHP version is no longer here"
    done
}
php_sweep_gone
# --- 4. Host files, written when absent ---------------------------------------
# The files install.sh once wrote and nothing rewrote (specs/agent_recipes_and_
# vocabulary.md, "Host files"): the event MPM's sizing, the journal's cap, and
# PHP-FPM's php.ini. Each is written only when it is ABSENT, so an owner's
# tuning survives every converge; moving one aside (the agent's
# reclaim_managed_file does, keeping a dated copy) is how it is put back to
# the platform's definition. One definition, shared with install.sh.
if [[ -f "${SCRIPT_DIR}/_host_files.sh" ]]; then
    # shellcheck source=_host_files.sh
    . "${SCRIPT_DIR}/_host_files.sh"

    MPM_CONF="${APACHE_DIR}/mods-available/mpm_event.conf"
    if [[ -d "${APACHE_DIR}/mods-available" && ! -e "${MPM_CONF}" ]]; then
        host_files_write_mpm_event "${MPM_CONF}"
        say "wrote ${MPM_CONF} (it was absent)"
        if [[ "${RUN_SYSTEM}" == 1 ]] && command -v apache2ctl >/dev/null 2>&1; then
            if ! parse_out="$(apache2ctl -t 2>&1)"; then
                warn "Apache refuses the configuration with the new ${MPM_CONF}; removing it"
                warn "  $(printf '%s' "${parse_out}" | grep -viE 'AH00558|Syntax' | head -3 | tr '\n' ' ')"
                rm -f "${MPM_CONF}"
                FAILED=1
            elif pidof apache2 >/dev/null 2>&1; then
                apache2ctl graceful >/dev/null 2>&1 || systemctl reload apache2 >/dev/null 2>&1 || true
                say "Apache reloaded"
            fi
        fi
    fi

    # What Apache says about itself, held on every converge: the Server header
    # is the one word Apache. The file is the platform's own, so an edited one
    # is written back, unlike the MPM's sizing above.
    BANNER_CONF="${APACHE_DIR}/conf-available/zz-joinery-banner.conf"
    BANNER_LINK="${APACHE_DIR}/conf-enabled/zz-joinery-banner.conf"
    if [[ -d "${APACHE_DIR}/conf-available" ]]; then
        BANNER_CHANGED=0
        CANDIDATE="$(mktemp)"
        host_files_write_apache_banner "${CANDIDATE}"
        if install_file "${BANNER_CONF}" "${CANDIDATE}"; then
            BANNER_CHANGED=1
            say "wrote ${BANNER_CONF}: Apache names no version and no operating system"
        fi
        rm -f "${CANDIDATE}"
        if [[ ! -e "${BANNER_LINK}" ]]; then
            if [[ "${RUN_SYSTEM}" == 1 ]]; then
                a2enconf -q zz-joinery-banner >/dev/null 2>&1 && BANNER_CHANGED=1 && say "enabled zz-joinery-banner.conf"
                if [[ ! -e "${BANNER_LINK}" ]]; then
                    warn "zz-joinery-banner.conf could not be enabled - Apache still names its version"
                    FAILED=1
                fi
            else
                # Override mode stands in for a2enconf so a second run has nothing to do.
                mkdir -p "${APACHE_DIR}/conf-enabled"
                ln -s ../conf-available/zz-joinery-banner.conf "${BANNER_LINK}"
                say "would run: a2enconf zz-joinery-banner"
            fi
        fi
        if [[ "${RUN_SYSTEM}" == 1 && "${BANNER_CHANGED}" == 1 ]] && command -v apache2ctl >/dev/null 2>&1; then
            if apache_accepts; then
                apache_reload
            else
                rm -f "${BANNER_CONF}" "${BANNER_LINK}"
                apache2ctl -t >/dev/null 2>&1 \
                    || warn "Apache's configuration is refused without zz-joinery-banner.conf too - the cause is elsewhere"
                FAILED=1
            fi
        fi
    fi

    # The journal's cap is present when ANY drop-in (or journald.conf itself)
    # already sets SystemMaxUse: an owner's own size-cap.conf would otherwise
    # be overridden by ours, which sorts later (review B7, 2026-09-23).
    JOURNAL_CONF="${FS_ROOT}/etc/systemd/journald.conf.d/size-limit.conf"
    JOURNAL_CAP_SET=0
    grep -qsE '^[[:space:]]*SystemMaxUse=' "${FS_ROOT}/etc/systemd/journald.conf" "${FS_ROOT}"/etc/systemd/journald.conf.d/*.conf && JOURNAL_CAP_SET=1
    if [[ "${IN_CONTAINER}" == 0 && ! -e "${JOURNAL_CONF}" && "${JOURNAL_CAP_SET}" == 0 ]] \
        && { [[ "${HAVE_SYSTEMD}" == 1 ]] || [[ -n "${FS_ROOT}" ]]; }; then
        host_files_write_journald_limit "${JOURNAL_CONF}"
        say "wrote ${JOURNAL_CONF} (it was absent): the journal is capped at 100M"
        if [[ "${HAVE_SYSTEMD}" == 1 ]]; then
            systemctl restart systemd-journald >/dev/null 2>&1 || warn "systemd-journald could not be restarted - the cap applies at its next start"
        fi
    fi

    # php.ini: rebuilt from the distribution's own production template, then
    # tuned. A version that is here and holds no php.ini is one somebody moved
    # aside; one with no template to rebuild from is named.
    #
    # A php.ini byte-identical to that template is tuned too. It is the
    # untouched copy a PHP package installs, which is what a new PHP version
    # on this box has - an in-place PHP upgrade would otherwise keep the
    # packaged 2M upload limit and no timezone for good. Any php.ini that
    # differs from the template, tuned by us or edited by its owner, is left
    # alone, as it always was.
    for fpm_dir in "${FS_ROOT}"/etc/php/*/fpm; do
        [[ -d "${fpm_dir}" ]] || continue
        php_ver="$(basename "$(dirname "${fpm_dir}")")"
        [[ "${php_ver}" =~ ^[0-9]+\.[0-9]+$ ]] && php_fpm_here "${php_ver}" || continue
        php_ini="${fpm_dir}/php.ini"
        production="${FS_ROOT}/usr/lib/php/${php_ver}/php.ini-production"
        # The two extension lines the platform's tuning once wrote. They are the
        # only lines of an existing php.ini this ever changes, and only while
        # conf.d loads the same module - which is what makes them a duplicate.
        if [[ -f "${php_ini}" ]]; then
            repaired=0
            for ext in pdo_pgsql pgsql; do
                if grep -qx "extension=${ext}" "${php_ini}" \
                    && compgen -G "${fpm_dir}/conf.d/*-${ext}.ini" > /dev/null; then
                    sed -i "s/^extension=${ext}\$/;extension=${ext}/" "${php_ini}"
                    repaired=1
                fi
            done
            if [[ "${repaired}" == 1 ]]; then
                say "${php_ini}: stopped loading pdo_pgsql/pgsql a second time (conf.d loads them)"
                restart_php_fpm "${php_ver}" "the change applies"
            fi
        fi
        if [[ -e "${php_ini}" ]]; then
            if [[ -f "${production}" ]] && cmp -s "${php_ini}" "${production}"; then
                host_files_tune_php_ini "${php_ini}"
                # A template the tuning finds nothing to change in stays
                # identical to it; restarting FPM for that on every converge
                # would be a restart a minute for nothing.
                if ! cmp -s "${php_ini}" "${production}"; then
                    say "tuned ${php_ini}: it was the packaged php.ini-production, untouched"
                    restart_php_fpm "${php_ver}" "the settings apply"
                fi
            fi
            # ffi.enable = On on every converge, not only on an untouched
            # php.ini: a server tuned before the setting existed keeps PHP's
            # default (preload), and the web could then seal nothing
            # (specs/post_quantum_sealing.md R4). Written once; a php.ini that
            # already says On is left alone and FPM is not restarted.
            # Checked again after the write: a php.ini that cannot be written
            # (full disk, read-only mount) warns, and FPM is not restarted
            # every minute for a change that never landed.
            if [[ -f "${php_ini}" ]] && ! host_files_ffi_enabled "${php_ini}"; then
                host_files_ensure_ffi_enable "${php_ini}"
                if host_files_ffi_enabled "${php_ini}"; then
                    say "${php_ini}: ffi.enable = On (post-quantum sealing reaches OpenSSL through FFI)"
                    restart_php_fpm "${php_ver}" "ffi.enable applies"
                else
                    warn "${php_ini}: could not set ffi.enable = On - PHP-FPM cannot seal with post-quantum keys"
                fi
            fi
            # Upload progress off on every converge, as ffi.enable above: a
            # server tuned before the setting existed keeps PHP's default (On).
            if [[ -f "${php_ini}" ]] && ! host_files_upload_progress_off "${php_ini}"; then
                host_files_ensure_upload_progress_off "${php_ini}"
                if host_files_upload_progress_off "${php_ini}"; then
                    say "${php_ini}: session.upload_progress.enabled = Off (nothing reads it; CVE-2026-115560 comes in through it)"
                    restart_php_fpm "${php_ver}" "session.upload_progress.enabled applies"
                else
                    warn "${php_ini}: could not set session.upload_progress.enabled = Off"
                fi
            fi
            # No web address through a file function, on every converge as
            # upload progress above (specs/php_service_sandbox.md D13).
            if [[ -f "${php_ini}" ]] && ! host_files_url_open_off "${php_ini}"; then
                host_files_ensure_url_open_off "${php_ini}"
                if host_files_url_open_off "${php_ini}"; then
                    say "${php_ini}: allow_url_fopen = Off (a file function of web PHP opens no web address; the platform fetches with curl)"
                    restart_php_fpm "${php_ver}" "allow_url_fopen applies"
                else
                    warn "${php_ini}: could not set allow_url_fopen = Off"
                fi
            fi
            # The only other ways back on are an owner's files, read after
            # php.ini: named on every converge, never rewritten.
            while read -r url_open_file; do
                [[ -n "${url_open_file}" ]] || continue
                warn "${url_open_file} turns allow_url_fopen back on for web PHP; remove the line"
            done < <(host_files_url_open_overrides "${fpm_dir}")
            # PHP 8.5's ceiling on a script's own memory limit, back where PHP
            # ships it: the platform's tuning wrote 128M over it by accident,
            # and mail's 384M for a large message was then refused silently.
            if [[ -f "${php_ini}" ]] && host_files_memory_ceiling_ours "${php_ini}"; then
                host_files_lift_memory_ceiling "${php_ini}"
                if host_files_memory_ceiling_ours "${php_ini}"; then
                    warn "${php_ini}: could not set max_memory_limit = -1"
                else
                    say "${php_ini}: max_memory_limit = -1 (a script may raise its own memory limit)"
                    reload_php_fpm "${php_ver}" "max_memory_limit applies"
                fi
            fi
            # Sessions kept two hours idle, as SessionControl sets: Ubuntu's
            # phpsessionclean deletes session files by php.ini's value, and
            # at PHP's 1440 s it signed people out after half an hour.
            if [[ -f "${php_ini}" ]] && ! host_files_session_lifetime_held "${php_ini}"; then
                host_files_ensure_session_lifetime "${php_ini}"
                if host_files_session_lifetime_held "${php_ini}"; then
                    say "${php_ini}: session.gc_maxlifetime = ${HOST_FILES_SESSION_LIFETIME} (sessions kept two hours idle)"
                    restart_php_fpm "${php_ver}" "session.gc_maxlifetime applies"
                else
                    warn "${php_ini}: could not set session.gc_maxlifetime = ${HOST_FILES_SESSION_LIFETIME}"
                fi
            fi
            continue
        fi
        if [[ ! -f "${production}" ]]; then
            # Named, and not a failure of every converge. A reclaim of a
            # php.ini here puts its copy back.
            say "${php_ini} is absent and there is no ${production} to rebuild it from - left as it is"
            continue
        fi
        cp "${production}" "${php_ini}"
        chmod 644 "${php_ini}"
        host_files_tune_php_ini "${php_ini}"
        say "rebuilt ${php_ini} from php.ini-production with the platform's settings"
        restart_php_fpm "${php_ver}" "the settings apply"
    done

    # certbot's renewal configs: every lineage renewed through Apache writes its
    # certificate and reloads, and never edits a vhost. A machine with no
    # /etc/letsencrypt (a container, a box with no certificate yet) has none.
    while IFS= read -r line; do
        say "${line}"
    done < <(host_files_heal_renewal_confs "${FS_ROOT}/etc/letsencrypt")
else
    warn "_host_files.sh is missing from ${SCRIPT_DIR} - host files not checked"
fi

section_mark "4a. PHP-FPM answers its status page on a listener of its own"
# --- 4a. PHP-FPM answers its status page on a listener of its own ------------
# The agent's web_workers word reads PHP-FPM's pool status (workers busy and
# idle, the listen queue, max children reached) through the site vhost's
# /fpm-status, which Apache proxies to this listener over loopback only. The
# listener serves the status page and nothing else, at a fixed path whatever
# the PHP version, so the vhost template names no version.
#
# Written for the one PHP version Apache hands PHP to (conf-enabled's
# php<ver>-fpm.conf), and removed from any other: two versions cannot both
# hold the one socket. The [global] line gives a request in flight 10 s to
# finish when PHP-FPM reloads; the packaged 0 made a reload cut every request
# in flight exactly as a restart does. Rewritten on every run (the file says
# so); a change reloads PHP-FPM, which with that line is graceful.
#
# The [www] rlimit_core = 0 keeps a crashing worker from writing its memory
# (an open vault window's key included) to a core file. A site container
# inherits Docker's unlimited core limit, which the host's DefaultLimitCORE=0
# does not reach, so the pool sets it for itself (docs/sealed_vault.md).
FPM_STATUS_DROPIN="zz-joinery-status.conf"
FPM_STATUS_SOCK="/run/php/joinery-fpm-status.sock"
active_php=""
for php_conf in "${APACHE_DIR}"/conf-enabled/php*-fpm.conf; do
    [[ -e "${php_conf}" ]] || continue
    php_conf="$(basename "${php_conf}")"
    if [[ "${php_conf}" =~ ^php([0-9]+\.[0-9]+)-fpm\.conf$ ]]; then
        active_php="${BASH_REMATCH[1]}"
    fi
done
fpm_status_tmp="$(mktemp)"
cat > "${fpm_status_tmp}" <<FPMSTATUS
; Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
; PHP-FPM's status page on a listener of its own, read over loopback through the
; site vhost's /fpm-status (for 127.0.0.1 and ::1) by the agent's web_workers word,
; and no core files from a crashing worker (rlimit_core).
[global]
process_control_timeout = 10s

[www]
rlimit_core = 0
pm.status_path = /fpm-status
pm.status_listen = ${FPM_STATUS_SOCK}
FPMSTATUS
for pool_dir in "${FS_ROOT}"/etc/php/*/fpm/pool.d; do
    [[ -d "${pool_dir}" ]] || continue
    php_ver="$(basename "$(dirname "$(dirname "${pool_dir}")")")"
    [[ "${php_ver}" =~ ^[0-9]+\.[0-9]+$ ]] && php_fpm_here "${php_ver}" || continue
    dropin="${pool_dir}/${FPM_STATUS_DROPIN}"
    changed=0
    # pm.status_listen is PHP 8.0's; an older PHP keeps no drop-in.
    if [[ "${php_ver}" == "${active_php}" && "${php_ver%%.*}" -ge 8 ]]; then
        if install_file "${dropin}" "${fpm_status_tmp}"; then
            say "wrote ${dropin}: PHP-FPM's status page on ${FPM_STATUS_SOCK}"
            changed=1
        fi
    elif [[ -e "${dropin}" ]]; then
        rm -f "${dropin}"
        say "removed ${dropin}: PHP ${php_ver} is not the version Apache uses"
        changed=1
    fi
    [[ "${changed}" == 1 ]] && reload_php_fpm "${php_ver}" "the status page answers"
done
rm -f "${fpm_status_tmp}"

section_mark "4a1. PHP: what no page uses is off for web requests"
# --- 4a1. PHP: what no page uses is off for web requests ---------------------
#
# Extensions Ubuntu switches on with PHP that nothing here calls: FTP and SOAP
# clients, memory and message queues shared between programs (shmop, sysv*),
# XSL, calendar arithmetic, and the command line's line editor. Off for
# PHP-FPM alone; the command line keeps them. gettext stays: a mail library
# uses it. One that the deployed code declares (composer.json, or an approved
# plugin's requires.extensions) stays on, and comes back on when a release
# starts to declare it; where the declarations cannot be read, or another
# program's site is served here too (section 1c), nothing changes.
#
# cgi.fix_pathinfo=0: PHP runs the file it is asked for or none. At its default
# it goes up an address until it finds a file, so /uploads/photo.jpg/x.php
# would run photo.jpg were it ever asked to.
PHP_UNUSED="calendar ftp readline shmop soap sysvmsg sysvsem sysvshm xsl"
PHP_WEB_INI="99-joinery-web.ini"
php_declared=""
if [[ -f "${SITE_ROOT}/public_html/utils/list_dependencies.php" ]] && command -v php >/dev/null 2>&1; then
    php_declared="$(php "${SITE_ROOT}/public_html/utils/list_dependencies.php" 2>/dev/null)" || php_declared=""
fi
php_web_ini="$(mktemp)"
cat > "${php_web_ini}" <<'EOF'
; Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
; PHP runs the file it is asked for, or none; it does not go up the address.
cgi.fix_pathinfo = 0
EOF
php_ext_link() { compgen -G "${php_dir}/[0-9][0-9]-$1.ini" | head -1; }
for php_dir in "${FS_ROOT}"/etc/php/*/fpm/conf.d; do
    [[ -d "${php_dir}" && -z "${OTHER_SITE:-}" ]] || continue
    php_ver="$(basename "$(dirname "$(dirname "${php_dir}")")")"
    [[ "${php_ver}" =~ ^[0-9]+\.[0-9]+$ ]] && php_fpm_here "${php_ver}" || continue
    changed=0
    if install_file "${php_dir}/${PHP_WEB_INI}" "${php_web_ini}"; then
        say "wrote ${php_dir}/${PHP_WEB_INI}"
        changed=1
    fi
    php_off=() php_on=()
    for ext in ${PHP_UNUSED}; do
        [[ -n "${php_declared}" ]] || break
        link="$(php_ext_link "${ext}")"
        if grep -qxF -- "${ext}" <<< "${php_declared}"; then
            [[ -z "${link}" && -e "${FS_ROOT}/etc/php/${php_ver}/mods-available/${ext}.ini" ]] && php_on+=("${ext}")
        elif [[ -n "${link}" ]]; then
            php_off+=("${ext}")
            [[ "${RUN_SYSTEM}" == 1 ]] || rm -f -- "${link:?}"
        fi
    done
    # Looked at again after each switch: Ubuntu's commands leave alone a file
    # that is no link of theirs, and one an administrator switched by hand.
    if (( ${#php_off[@]} > 0 )); then
        [[ "${RUN_SYSTEM}" == 1 ]] && phpdismod -v "${php_ver}" -s fpm "${php_off[@]}" >/dev/null 2>&1
        php_done=() php_not=()
        for ext in "${php_off[@]}"; do if [[ -n "$(php_ext_link "${ext}")" ]]; then php_not+=("${ext}"); else php_done+=("${ext}"); fi; done
        (( ${#php_not[@]} == 0 )) || warn "PHP ${php_ver}: could not switch off for web requests: ${php_not[*]} (a file of its own in ${php_dir}, not a link; remove it by hand)"
        (( ${#php_done[@]} == 0 )) || { say "PHP ${php_ver}: switched off for web requests: ${php_done[*]}"; changed=1; }
    fi
    if (( ${#php_on[@]} > 0 )); then
        for ext in "${php_on[@]}"; do
            if [[ "${RUN_SYSTEM}" == 1 ]]; then phpenmod -v "${php_ver}" -s fpm "${ext}" >/dev/null 2>&1
            else ln -s "${FS_ROOT}/etc/php/${php_ver}/mods-available/${ext}.ini" "${php_dir}/20-${ext}.ini"; fi
        done
        php_done=() php_not=()
        for ext in "${php_on[@]}"; do if [[ -n "$(php_ext_link "${ext}")" ]]; then php_done+=("${ext}"); else php_not+=("${ext}"); fi; done
        (( ${#php_not[@]} == 0 )) || warn "PHP ${php_ver}: the deployed code declares ${php_not[*]}, which could not be switched on for web requests"
        (( ${#php_done[@]} == 0 )) || { say "PHP ${php_ver}: switched on for web requests, as the deployed code declares: ${php_done[*]}"; changed=1; }
    fi
    [[ "${changed}" == 1 ]] && reload_php_fpm "${php_ver}" "its web settings apply"
done
rm -f "${php_web_ini}"

section_mark "4b. PHP's workers and PostgreSQL's memory follow the machine"
# --- 4b. PHP's workers and PostgreSQL's memory follow the machine -------------
# A site container is sized at every start (_site_start.sh). A machine that is
# its own site was sized only at install, and PHP never: it kept the packaged
# 5 workers whatever the machine. Both tuners read the one plan
# (_memory_plan.sh: MemTotal less the host reserve, at most 8 workers a CPU),
# and both are idempotent, so a run that changes nothing writes nothing.
#
# PHP-FPM is reloaded, which with process_control_timeout (4a) lets a request
# in flight finish. PostgreSQL is reloaded and never restarted here: this runs
# every minute, and a restart drops every connection the site holds. A changed
# shared_buffers waits for the next restart someone chooses; PostgreSQL marks
# it pending_restart, and the host report says so
# (specs/php_fpm_sizing_bare_metal.md WP4).
# The site's own tree: this runs only where the machine is its own site.
TUNERS_DIR="${SITE_ROOT}/maintenance_scripts/sysadmin_tools"
if [[ "${IN_CONTAINER}" == 1 || "${MACHINE}" == 1 ]]; then
    :   # a container is sized at its start; a machine with no site has no pool to size
elif [[ ! -f "${TUNERS_DIR}/tune_php_fpm.sh" || ! -f "${TUNERS_DIR}/tune_postgres_memory.sh" || ! -f "${TUNERS_DIR}/_memory_plan.sh" ]]; then
    warn "the memory tuners are missing from ${TUNERS_DIR} - PHP's workers and PostgreSQL's memory not checked"
elif [[ -z "${FS_ROOT}" && "$(id -u)" != "0" ]]; then
    say "no-systemctl mode: PHP's workers and PostgreSQL's memory not checked"
else
    tune_env=()
    tune_mode=()
    if [[ -n "${FS_ROOT}" ]]; then
        tune_env=(FPM_ROOT="${FS_ROOT}/etc/php" PG_ETC="${FS_ROOT}/etc/postgresql" MEMORY_PLAN_ROOT="${FS_ROOT}")
        tune_mode=(--no-restart)
    fi
    fpm_pools=0
    for pool_dir in "${FS_ROOT}"/etc/php/*/fpm/pool.d; do
        [[ -d "${pool_dir}" ]] && php_fpm_here "$(basename "$(dirname "$(dirname "${pool_dir}")")")" && fpm_pools=1
    done
    if [[ "${fpm_pools}" == 1 ]]; then
        if out="$(env "${tune_env[@]}" bash "${TUNERS_DIR}/tune_php_fpm.sh" "${tune_mode[@]}" 2>&1)"; then
            if grep -q '^Left as it is' <<<"${out}"; then
                warn "PHP's workers: $(grep '^Left as it is' <<<"${out}")"
            elif ! grep -q '^Already tuned' <<<"${out}"; then
                say "PHP's workers: $(head -1 <<<"${out}")"
            fi
        else
            warn "PHP's workers could not be sized: $(tail -1 <<<"${out}")"
        fi
    fi
    if compgen -G "${FS_ROOT}/etc/postgresql/*/main" >/dev/null; then
        pg_mode=(--reload)
        [[ -n "${FS_ROOT}" ]] && pg_mode=(--no-restart)
        if out="$(env "${tune_env[@]}" bash "${TUNERS_DIR}/tune_postgres_memory.sh" "${pg_mode[@]}" 2>&1)"; then
            if ! grep -q '^Already tuned' <<<"${out}"; then
                say "PostgreSQL's memory: $(head -1 <<<"${out}"); a changed shared_buffers is pending until the next PostgreSQL restart"
            fi
        else
            warn "PostgreSQL's memory could not be sized: $(tail -1 <<<"${out}")"
        fi
    fi
fi

section_mark "4c. A server named localhost takes its site's name"
# --- 4c. A server named localhost takes its site's name ----------------------
# A provider's image that gets no name from its metadata boots as "localhost",
# and nothing renamed it: jeremytunnell-vps ran for months as localhost, so
# every log line, every report and anything else that names the machine by
# its hostname said nothing about which machine it was. A server with a site
# and a name that is still the image's default takes the site's domain
# (webDir) as one label, its dots as dashes (jeremytunnell.com ->
# jeremytunnell-com), resolvable through /etc/hosts as Debian names a machine
# (127.0.1.1), and cloud-init is told to keep it (preserve_hostname), so a
# boot never sets it back.
#
# Never the domain itself: the machine's own resolver answers its hostname
# from /etc/hosts and its own addresses, and gives nothing for any other type,
# so the site's MX, TXT and NS records read empty on the very machine whose
# Mailbox and DNS checks read them. One label is no name in DNS and hides
# nothing. A machine named with the bare domain is renamed the same way.
# Any other name someone gave the machine is theirs and is never changed; a
# machine with no site, or a container, is left alone.
HN_FILE="${FS_ROOT}/etc/hostname"
HN_CONFIG="${SITE_ROOT}/config/Globalvars_site.php"
if [[ "${MACHINE}" == 0 && "${IN_CONTAINER}" == 0 && -f "${HN_CONFIG}" && -f "${SCRIPT_DIR}/_config_value.php" ]] \
        && command -v php >/dev/null 2>&1; then
    hn_now="$(head -n 1 "${HN_FILE}" 2>/dev/null | tr -d '[:space:]')"
    hn_domain="$(php "${SCRIPT_DIR}/_config_value.php" "${HN_CONFIG}" webDir 2>/dev/null | tr 'A-Z' 'a-z')"
    hn_domain="${hn_domain%%/*}"; hn_domain="${hn_domain%%:*}"
    hn_was_domain=""
    [[ -n "${hn_domain}" && "$(tr 'A-Z' 'a-z' <<<"${hn_now}")" == "${hn_domain}" ]] && hn_was_domain="${hn_now}"
    case "${hn_now}" in
        ""|localhost|localhost.localdomain|"${hn_was_domain:-localhost}")
            hn_want="${hn_domain//./-}"
            if [[ "${hn_domain}" == *.* && "${#hn_want}" -le 63 && "${hn_want}" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?$ ]]; then
                if [[ "${RUN_SYSTEM}" == 1 && "${HAVE_SYSTEMD}" == 1 ]] && command -v hostnamectl >/dev/null 2>&1; then
                    hostnamectl set-hostname "${hn_want}" >/dev/null 2>&1 || warn "the hostname could not be set to ${hn_want}"
                fi
                [[ "$(head -n 1 "${HN_FILE}" 2>/dev/null | tr -d '[:space:]')" == "${hn_want}" ]] || printf '%s\n' "${hn_want}" > "${HN_FILE}"
                if ! grep -qE "^127\.0\.1\.1[[:space:]]+${hn_want//./\\.}([[:space:]]|$)" "${FS_ROOT}/etc/hosts" 2>/dev/null; then
                    sed -i '/^127\.0\.1\.1[[:space:]]/d' "${FS_ROOT}/etc/hosts" 2>/dev/null || true
                    printf '127.0.1.1\t%s\n' "${hn_want}" >> "${FS_ROOT}/etc/hosts"
                fi
                if [[ -d "${FS_ROOT}/etc/cloud/cloud.cfg.d" ]]; then
                    printf '%s\n' "# Written by host_housekeeping.sh (Joinery): the machine is named after its site." \
                        "preserve_hostname: true" > "${FS_ROOT}/etc/cloud/cloud.cfg.d/90-joinery-hostname.cfg"
                fi
                # rsyslog reads the name once, at start: the log files would go on saying localhost.
                if [[ "${RUN_SYSTEM}" == 1 && "${HAVE_SYSTEMD}" == 1 ]]; then
                    systemctl try-restart rsyslog.service >/dev/null 2>&1 || true
                fi
                if [[ -n "${hn_was_domain}" ]]; then
                    say "named this machine ${hn_want}, after its site: it was ${hn_now}, the site's domain itself, which hid the domain's own DNS records from this machine"
                else
                    say "named this machine ${hn_want}, after its site: it was still ${hn_now:-unnamed}, the image's default"
                fi
            elif [[ -n "${hn_domain}" ]]; then
                warn "this machine is named ${hn_now:-nothing}, and its site's domain (${hn_domain}) makes no hostname - left as it is"
            fi
            ;;
    esac
fi

section_mark "4d. A Hetzner server's network settings are taken once"
# --- 4d. A Hetzner server's network settings are taken once --------------------
# At Hetzner cloud-init asks for the network settings again at every boot, over
# the network card's first name, while the settings it wrote on the first boot
# have udev rename that card to eth0. When the name changes midway cloud-init
# crashes, and the machine comes up with cloud-init units failed (site_copy
# B46: seven restarts in ten on a bare Ubuntu 26.04 server). Nothing is lost by
# asking once: the saved settings take the IPv4 address by DHCP, so one that
# moved to this server arrives anyway, and the IPv6 address stays with the
# server. A new server made from this one's disk still asks, for itself.
#
# Only where cloud-init names Hetzner as its source: another provider may move
# an address it hands out no other way, so on any other source (a disk carried
# to another provider) the file this script wrote is taken away again. No
# source on record (after cloud-init clean) says nothing, and leaves it.
NET_ONCE_FILE="${FS_ROOT}/etc/cloud/cloud.cfg.d/91-joinery-network-once.cfg"
if [[ "${IN_CONTAINER}" == 0 && -d "${FS_ROOT}/etc/cloud/cloud.cfg.d" ]] \
    && [[ -s "${FS_ROOT}/var/lib/cloud/instance/datasource" ]] \
    && ! grep -qs 'DataSourceHetzner' "${FS_ROOT}/var/lib/cloud/instance/datasource" \
    && grep -qs '^# Written by host_housekeeping.sh' "${NET_ONCE_FILE}"; then
    rm -f "${NET_ONCE_FILE}"
    say "removed ${NET_ONCE_FILE#"${FS_ROOT}"}: this server's cloud-init source is not Hetzner, so it takes the network settings at every boot again"
elif [[ "${IN_CONTAINER}" == 0 && -d "${FS_ROOT}/etc/cloud/cloud.cfg.d" ]] \
    && grep -qs 'DataSourceHetzner' "${FS_ROOT}/var/lib/cloud/instance/datasource"; then
    CANDIDATE="$(mktemp)"
    cat > "${CANDIDATE}" <<'EOF'
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
updates:
  network:
    when: [boot-new-instance]
EOF
    if install_file "${NET_ONCE_FILE}" "${CANDIDATE}"; then
        say "cloud-init takes this server's network settings once, not at every boot"
    fi
    rm -f "${CANDIDATE}"
fi

section_mark "5. PostgreSQL answers only locally"
# --- 5. PostgreSQL answers only locally ----------------------------------------
# A Joinery site's database is used by the site on the same machine and by
# nothing else, so nothing beyond the machine may log in to it. Enforced here
# in the configuration itself, not left to a firewall or a port binding:
#
#   - pg_hba.conf keeps its "local" rules and its loopback "host" rules and
#     loses every other "host" rule (and any include directive). On a
#     standalone server that is the whole policy.
#   - In a container, one rule is added for the Docker host: its gateway,
#     the address the host's connections to the site's loopback-published
#     database port arrive from. Other containers on the same host, and every
#     other machine, are refused. There is no way to declare another: a
#     config/postgres_access.conf is not read, and one left behind is named.
#   - A standalone server's listen_addresses is pinned to localhost by a
#     conf.d drop-in, restarting PostgreSQL only when the setting it was
#     running with was something else. A container keeps listening on its
#     own interface: that is how the host reaches it, and pg_hba decides who
#     gets in.
#
# The first rewrite keeps the original beside it as pg_hba.conf.pre-local-only.
pg_is_loopback_rule() {  # $1 address field, $2 the field after it
    case "$1" in
        127.0.0.1/32|::1/128|localhost|samehost) return 0 ;;
        127.0.0.1) [[ "$2" == "255.255.255.255" ]] && return 0 ;;
        ::1) [[ "$2" == "ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff" ]] && return 0 ;;
    esac
    return 1
}
pg_container_gateway() {
    container_gateway4
}
PG_ACCESS_FILE="${SITE_ROOT}/config/postgres_access.conf"
if [[ -f "${PG_ACCESS_FILE}" ]]; then
    warn "${PG_ACCESS_FILE} is not read: a Joinery database answers only its own machine; remove it"
fi
for pg_dir in "${FS_ROOT}"/etc/postgresql/*/main; do
    [[ -f "${pg_dir}/pg_hba.conf" ]] || continue
    hba="${pg_dir}/pg_hba.conf"
    pg_ver="$(basename "$(dirname "${pg_dir}")")"

    # The rules this cluster may keep: every local line, every loopback host
    # line, comments and blanks - minus the lines this section writes itself,
    # which are rebuilt below so they never accumulate.
    # The folder is the database user's: its file is read and written as that
    # user (_host_files.sh), never by root through a folder another account owns.
    hba_now="$(mktemp)"
    if ! host_files_owner_read "${hba}" > "${hba_now}"; then
        warn "PostgreSQL ${pg_ver}: ${hba} could not be read (a link in its place?) - its rules are not checked"
        rm -f -- "${hba_now:?}"; FAILED=1
        continue
    fi
    kept="$(mktemp)"; removed=0; method=""
    while IFS= read -r line || [[ -n "${line}" ]]; do
        [[ "${line}" == "# joinery-local-only:"* ]] && continue
        read -r f1 f2 f3 f4 f5 _ <<< "${line}"
        case "${f1}" in
            host|hostssl|hostnossl|hostgssenc|hostnogssenc)
                if pg_is_loopback_rule "${f4}" "${f5}"; then
                    printf '%s\n' "${line}" >> "${kept}"
                    if [[ -z "${method}" && "${f2}" == "all" && "${f3}" == "all" && "${f4}" == 127.0.0.1* ]]; then
                        method="$([[ "${f4}" == */* ]] && echo "${f5}" || awk '{print $6}' <<< "${line}")"
                    fi
                else
                    removed=$((removed + 1))
                fi ;;
            include|include_if_exists|include_dir)
                removed=$((removed + 1)) ;;
            *)
                printf '%s\n' "${line}" >> "${kept}" ;;
        esac
    done < "${hba_now}"
    [[ "${method}" == "md5" || "${method}" == "scram-sha-256" ]] || method="scram-sha-256"

    if [[ "${IN_CONTAINER}" == 1 ]]; then
        if gw="$(pg_container_gateway)"; then
            printf '# joinery-local-only: the Docker host, through the site'"'"'s loopback-published port\n' >> "${kept}"
            printf 'host    all             all             %-23s %s\n' "${gw}/32" "${method}" >> "${kept}"
        else
            warn "PostgreSQL ${pg_ver}: no default route in ${FS_ROOT}/proc/net/route, so the Docker host is not admitted"
        fi
    fi

    if ! cmp -s "${kept}" "${hba_now}"; then
        kept_note="the original is ${hba}.pre-local-only"
        if [[ -L "${hba}.pre-local-only" ]]; then
            kept_note="the original was not kept: ${hba}.pre-local-only is a link"
        elif [[ ! -e "${hba}.pre-local-only" ]]; then
            host_files_owner_write "${hba}.pre-local-only" 640 < "${hba_now}" || kept_note="the original could not be kept"
        fi
        if ! host_files_owner_write "${hba}" 640 < "${kept}"; then
            warn "PostgreSQL ${pg_ver}: ${hba} could not be written - its network rules stay"
            rm -f -- "${kept:?}" "${hba_now:?}"; FAILED=1
            continue
        fi
        say "PostgreSQL ${pg_ver}: pg_hba.conf answers only locally now ($removed network rule(s) removed); ${kept_note}"
        if [[ "${RUN_SYSTEM}" == 1 ]]; then
            if [[ "${HAVE_SYSTEMD}" == 1 ]]; then
                systemctl reload postgresql >/dev/null 2>&1 || warn "PostgreSQL could not be reloaded - the rules apply at its next start"
            else
                service postgresql reload >/dev/null 2>&1 || warn "PostgreSQL could not be reloaded - the rules apply at its next start"
            fi
        fi
    fi
    rm -f -- "${kept:?}" "${hba_now:?}"

    # listen_addresses: a container listens on its own interface, the way its
    # host reaches it. A pin this script wrote before it knew a Podman
    # container for one (1.19) left that container answering only itself
    # from its next PostgreSQL start; it is removed and PostgreSQL restarted
    # on the address postgresql.conf names.
    if [[ "${IN_CONTAINER}" == 1 && -f "${pg_dir}/conf.d/99-joinery-local-only.conf" ]] \
            && grep -qF "# Managed by host_housekeeping.sh" "${pg_dir}/conf.d/99-joinery-local-only.conf"; then
        host_files_owner_remove "${pg_dir}/conf.d/99-joinery-local-only.conf"
        say "PostgreSQL ${pg_ver}: removed ${pg_dir}/conf.d/99-joinery-local-only.conf, a standalone server's pin, from this container"
        if [[ "${RUN_SYSTEM}" == 1 ]]; then
            if [[ "${HAVE_SYSTEMD}" == 1 ]]; then
                systemctl restart postgresql >/dev/null 2>&1 || { warn "PostgreSQL could not be restarted"; FAILED=1; }
            else
                service postgresql restart >/dev/null 2>&1 || { warn "PostgreSQL could not be restarted"; FAILED=1; }
            fi
        fi
    fi

    # listen_addresses: a standalone server listens on localhost only.
    if [[ "${IN_CONTAINER}" == 0 ]]; then
        conf="${pg_dir}/postgresql.conf"
        dropin="${pg_dir}/conf.d/99-joinery-local-only.conf"
        want="listen_addresses = 'localhost'"
        if [[ -f "${conf}" ]] && grep -qE "^[[:space:]]*include_dir[[:space:]]*=[[:space:]]*'conf\.d'" "${conf}"; then
            # What it runs with today: the last assignment, in the order
            # PostgreSQL reads them - postgresql.conf, then conf.d, then
            # postgresql.auto.conf in the data directory (ALTER SYSTEM), which
            # is read last and so outranks the drop-in written here.
            listen_of() { sed -nE "s/^[[:space:]]*listen_addresses[[:space:]]*=[[:space:]]*'([^']*)'.*/\1/p" "$@" 2>/dev/null | tail -1; }
            data_dir="$(sed -nE "s/^[[:space:]]*data_directory[[:space:]]*=[[:space:]]*'([^']*)'.*/\1/p" "${conf}" | tail -1)"
            auto="${FS_ROOT}${data_dir}/postgresql.auto.conf"
            auto_listen=""
            [[ -n "${data_dir}" && -r "${auto}" ]] && auto_listen="$(listen_of "${auto}")"
            current="$(listen_of "${conf}" $(ls -1 "${pg_dir}"/conf.d/*.conf 2>/dev/null | sort))"
            [[ -n "${auto_listen}" ]] && current="${auto_listen}"
            is_local() { case "$1" in ""|localhost|127.0.0.1|"localhost,::1"|"127.0.0.1,::1"|"::1") return 0 ;; esac; return 1; }
            if [[ "$(cat "${dropin}" 2>/dev/null)" != "# Managed by host_housekeeping.sh: PostgreSQL answers only locally."$'\n'"${want}" ]]; then
                # conf.d is the database user's folder: written as that user
                # (host_files_owner_write), never by root through it.
                if ! printf '# Managed by host_housekeeping.sh: PostgreSQL answers only locally.\n%s\n' "${want}" | host_files_owner_write "${dropin}"; then
                    warn "PostgreSQL ${pg_ver}: ${dropin} could not be written (a link in its place, or in conf.d's?) - listen_addresses is not pinned"
                    FAILED=1
                    continue
                fi
                say "PostgreSQL ${pg_ver}: wrote ${dropin}"
                if ! is_local "${current}" && [[ -z "${auto_listen}" ]]; then
                    say "PostgreSQL ${pg_ver} was listening on '${current}': restarting it on localhost only"
                    if [[ "${RUN_SYSTEM}" == 1 && "${HAVE_SYSTEMD}" == 1 ]]; then
                        systemctl restart postgresql >/dev/null 2>&1 || { warn "PostgreSQL could not be restarted"; FAILED=1; }
                    fi
                fi
            fi
            if [[ -n "${auto_listen}" ]] && ! is_local "${auto_listen}"; then
                warn "PostgreSQL ${pg_ver}: ALTER SYSTEM set listen_addresses = '${auto_listen}' (${auto}), which outranks ${dropin} - run ALTER SYSTEM RESET listen_addresses and restart it"
                FAILED=1
            fi
        else
            warn "PostgreSQL ${pg_ver}: ${conf} does not include conf.d, so listen_addresses is not pinned - check it by hand"
        fi
    fi

    # Who connected, and from where: install.sh writes this at a first
    # install, and a cluster made later (an OS upgrade's pg_upgradecluster,
    # which copies no conf.d) would log no sign-in that worked. Written when
    # absent, so an owner's own file of that name stays; a reload applies it.
    pg_logging="${pg_dir}/conf.d/10-joinery-logging.conf"
    if [[ ! -e "${pg_logging}" && ! -L "${pg_logging}" && -f "${pg_dir}/postgresql.conf" ]] \
            && grep -qE "^[[:space:]]*include_dir[[:space:]]*=[[:space:]]*'conf\.d'" "${pg_dir}/postgresql.conf"; then
        if ! host_files_write_pg_logging "${pg_logging}"; then
            warn "PostgreSQL ${pg_ver}: ${pg_logging} could not be written (is conf.d a link?) - connections are not logged"
        else
            say "PostgreSQL ${pg_ver}: wrote ${pg_logging} (connections are logged with the client's address)"
            if [[ "${RUN_SYSTEM}" == 1 ]]; then
                if [[ "${HAVE_SYSTEMD}" == 1 ]]; then
                    systemctl reload postgresql >/dev/null 2>&1 || warn "PostgreSQL could not be reloaded - connection logging applies at its next start"
                else
                    service postgresql reload >/dev/null 2>&1 || warn "PostgreSQL could not be reloaded - connection logging applies at its next start"
                fi
            fi
        fi
    fi
done

section_mark "6. Automatic updates reach the platform's outside repositories"
# --- 6. Automatic updates reach the platform's outside repositories --------------
# Automatic updates (install.sh's 50unattended-upgrades) take Ubuntu's own
# security fixes and nothing else. A box whose PHP comes from the ondrej
# repository, or whose PostgreSQL comes from apt.postgresql.org, would never get
# a fix for either on its own (specs/standalone_boxes_ubuntu_2604.md B1). Their
# origins are named in a drop-in, which unattended-upgrades adds to its own
# list, while the box carries them.
#
# Docker's own repository is named too, on a host whose sites run on Docker,
# so a fix to Docker, containerd or runc (a container breakout's way out)
# arrives with the night's updates. Only once two things hold, both made here:
# Docker keeps its containers running while it restarts (live-restore in
# daemon.json, read back from the running daemon; its port helpers restart, so
# a published port pauses for a few seconds), and the engine is pinned to
# the release series installed (29.10.x), because Docker keeps containers
# across a restart only between versions of one series. A newer series is
# moved to by a person; the hourly security check reports it
# (security_check.sh) and the plane raises plane:docker_series. containerd.io,
# which carries runc, takes every update: its restart leaves the containers to
# their shims.
#
# Our own builds of Ubuntu packages, ahead of Ubuntu (specs/
# package_fixes_ahead_of_ubuntu.md WP3), are converged here first: the fixes
# this release's fixes/ACTIVE names are fetched, checked, listed and pinned
# (install_package_fixes.sh converge), and one Ubuntu's own build has caught up
# with is handed back. That runs on every machine, a developer's box included,
# where the hourly check that also runs it is not installed (10d): without it
# a box's pin would hold off every later Ubuntu build of that source. The
# script names their origin for automatic updates itself
# (52joinery-package-fixes), so a container's base carries it too.
APT_CONF_DIR="${FS_ROOT}/etc/apt/apt.conf.d"
PLATFORM_REPOS_CONF="${APT_CONF_DIR}/51joinery-platform-repos"
IPF="${SCRIPT_DIR}/install_package_fixes.sh"
section_mark "6. (package fixes converge)"
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${IPF}" ]]; then
    if IPF_OUT="$(bash "${IPF}" converge 2>&1)"; then
        printf '%s\n' "${IPF_OUT}" | sed '/^$/d; s/^/housekeeping: /'
    else
        warn "package fixes: $(printf '%s' "${IPF_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    fi
fi
section_mark "6. (after the package fixes)"
if [[ "${IN_CONTAINER}" == 0 && -d "${APT_CONF_DIR}" ]]; then
    apt_sources=("${FS_ROOT}/etc/apt/sources.list" "${FS_ROOT}"/etc/apt/sources.list.d/*.list "${FS_ROOT}"/etc/apt/sources.list.d/*.sources)
    platform_origins=()
    # shellcheck disable=SC2016 # ${distro_codename} is unattended-upgrades' to expand
    grep -qsE '^[^#]*ppa\.launchpad(content)?\.net/ondrej/php' "${apt_sources[@]}" \
        && platform_origins+=('LP-PPA-ondrej-php:${distro_codename}')
    # shellcheck disable=SC2016
    grep -qsE '^[^#]*apt\.postgresql\.org/pub/repos/apt' "${apt_sources[@]}" \
        && platform_origins+=('apt.postgresql.org:${distro_codename}-pgdg')

    # Docker: live-restore on, the engine pinned to its series, then its origin.
    DOCKER_SERIES_PREF="${FS_ROOT}/etc/apt/preferences.d/joinery-docker-series.pref"
    docker_ver="$(dpkg_installed_version docker-ce)"
    docker_series=""
    [[ "${docker_ver}" =~ ^([0-9]+:)?([0-9]+)\.([0-9]+)\. ]] \
        && docker_series="${BASH_REMATCH[1]}${BASH_REMATCH[2]}.${BASH_REMATCH[3]}"
    if [[ -n "${docker_series}" ]] && grep -qsE '^[^#]*download\.docker\.com/linux/ubuntu' "${apt_sources[@]}"; then
        docker_ok=1
        if ! docker_live_restore_on; then
            docker_ok=0
            FAILED=1
        fi
        CANDIDATE="$(mktemp)"
        {
            echo '# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.'
            echo "# Automatic updates take Docker's fixes within the series installed (${docker_series#*:}), never a"
            echo '# new series: Docker keeps its containers running across a restart only within one.'
            echo '# A new series is installed by a person (apt-get install docker-ce=VERSION ...); the'
            echo '# next run pins that one.'
            echo 'Package: docker-ce docker-ce-cli docker-ce-rootless-extras'
            echo "Pin: version ${docker_series}.*"
            echo 'Pin-Priority: 990'
        } > "${CANDIDATE}"
        if install_file "${DOCKER_SERIES_PREF}" "${CANDIDATE}"; then
            say "wrote ${DOCKER_SERIES_PREF}: Docker's automatic updates stay within ${docker_series#*:}"
        fi
        rm -f "${CANDIDATE}"
        # shellcheck disable=SC2016
        [[ "${docker_ok}" == 1 ]] && platform_origins+=('Docker:${distro_codename}')
    elif [[ -e "${DOCKER_SERIES_PREF}" ]]; then
        rm -f "${DOCKER_SERIES_PREF}"
        say "removed ${DOCKER_SERIES_PREF}: Docker is not installed from its repository here"
    fi

    if [[ ${#platform_origins[@]} -gt 0 ]]; then
        CANDIDATE="$(mktemp)"
        {
            echo '// Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.'
            echo "// Automatic updates for the outside repositories this box's PHP, PostgreSQL and Docker"
            echo "// come from, added to the origins 50unattended-upgrades allows."
            echo 'Unattended-Upgrade::Allowed-Origins {'
            printf '    "%s";\n' "${platform_origins[@]}"
            echo '};'
        } > "${CANDIDATE}"
        if install_file "${PLATFORM_REPOS_CONF}" "${CANDIDATE}"; then
            say "wrote ${PLATFORM_REPOS_CONF}: automatic updates include ${platform_origins[*]}"
        fi
        rm -f "${CANDIDATE}"
    elif [[ -e "${PLATFORM_REPOS_CONF}" ]]; then
        rm -f "${PLATFORM_REPOS_CONF}"
        say "removed ${PLATFORM_REPOS_CONF}: this box carries no outside repository automatic updates take"
    fi
fi

section_mark "6a. An automatic update never restarts the agent mid-job"
# --- 6a. An automatic update never restarts the agent mid-job -------------------
# needrestart, which every package install and automatic update runs, restarts
# each unit one of whose processes still maps a library the update replaced.
# The agent's jobs run as its children - a publish's PHP, a backup, an upgrade,
# the security update job's own apt - so an OpenSSL fix landing during one
# restarted the agent and lost the job (a publish on a self-hosted management
# node, 2026-11-29). The agent is one static binary that keeps itself current;
# its children end with their jobs. So needrestart leaves it alone, in every
# mode, and lists it only. Written whole on every run; a machine without
# needrestart has no folder for it and gets nothing.
NEEDRESTART_CONF_DIR="${FS_ROOT}/etc/needrestart/conf.d"
NEEDRESTART_AGENT_CONF="${NEEDRESTART_CONF_DIR}/joinery-agent.conf"
if [[ "${IN_CONTAINER}" == 0 && -d "${NEEDRESTART_CONF_DIR}" ]]; then
    CANDIDATE="$(mktemp)"
    {
        echo '# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.'
        echo '# The agent runs its jobs as its children: restarting it for a library one of them'
        echo '# still maps would end the job. It keeps itself current on its own.'
        # shellcheck disable=SC2016 # Perl, read by needrestart
        echo '$nrconf{override_rc}{qr(^joinery-agent\.service$)} = 0;'
    } > "${CANDIDATE}"
    if install_file "${NEEDRESTART_AGENT_CONF}" "${CANDIDATE}"; then
        say "wrote ${NEEDRESTART_AGENT_CONF}: automatic updates no longer restart the agent"
    fi
    rm -f "${CANDIDATE}"
fi

section_mark "7. Mail handed to sendmail is accepted, never waited on"
# --- 7. Mail handed to sendmail is accepted, never waited on --------------------
# Every machine carries Postfix (install.sh), and Postfix makes its queue
# directories the first time it starts. A container's Postfix starts only when
# the Inbound Email plugin is active, so elsewhere the queue never exists, and
# sendmail's postdrop retries creating its file every 10 seconds, forever. cron
# hands sendmail any output a job prints: docker-prod's containers each held a
# stuck cron, sendmail and postdrop for every day they had run. With the queue
# in place postdrop drops the message and exits; a waiting one is released.
POSTFIX_CF="${FS_ROOT}/etc/postfix/main.cf"
if [[ -f "${POSTFIX_CF}" && -x "${FS_ROOT}/usr/sbin/postdrop" ]]; then
    QUEUE_DIR="/var/spool/postfix"
    if [[ "${RUN_SYSTEM}" == 1 ]]; then
        QUEUE_DIR="$(postconf -h queue_directory 2>/dev/null || echo "${QUEUE_DIR}")"
    fi
    if [[ ! -d "${FS_ROOT}${QUEUE_DIR}/maildrop" ]]; then
        if [[ "${RUN_SYSTEM}" == 0 ]]; then
            say "Postfix's queue is missing - a root run creates it (postfix post-install create-missing)"
        elif postfix post-install create-missing >/dev/null 2>&1 && [[ -d "${QUEUE_DIR}/maildrop" ]]; then
            say "created Postfix's queue in ${QUEUE_DIR}: mail handed to sendmail is accepted"
        else
            warn "Postfix's queue in ${QUEUE_DIR} is missing and could not be created - anything that sends through sendmail waits forever"
        fi
    fi
fi

section_mark "8. A container uses IPv6 wherever a destination has it"
# --- 8. A container uses IPv6 wherever a destination has it --------------------
# A site's network gives its container a private IPv6 address (fd00::/8), and
# the host carries it out from the machine's own IPv6 address, where traffic
# to the same data center is not charged (specs/node_outbound_and_transfer.md
# WP2). glibc's default address-selection table labels a private source apart
# from a public destination, and so lists IPv4 first for every name that has
# both: the container's IPv6 would go unused. This table is glibc's own default
# without the private-address entry, so a private source matches a public
# destination and IPv6 comes first. A container without IPv6 is unaffected:
# with no IPv6 source, IPv4 comes first anyway.
if [[ "${IN_CONTAINER}" == 1 ]]; then
    GAI_CONF="${FS_ROOT}/etc/gai.conf"
    CANDIDATE="$(mktemp)"
    {
        echo "# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive."
        echo "# The container's private IPv6 address is carried out as the machine's own,"
        echo "# so it is labelled like a public one: IPv6 first where a name has both."
        echo "label ::1/128       0"
        echo "label ::/0          1"
        echo "label 2002::/16     2"
        echo "label ::/96         3"
        echo "label ::ffff:0:0/96 4"
    } > "${CANDIDATE}"
    if install_file "${GAI_CONF}" "${CANDIDATE}"; then
        say "wrote ${GAI_CONF}: IPv6 first where a destination has it"
    fi
    rm -f "${CANDIDATE}"
fi

section_mark "9. A shared host's proxy answers an unknown name with its default site"
# --- 9. A shared host's proxy answers an unknown name with its default site ---
# install.sh docker --multi-tenant gives the host's proxy a default site, so a
# name no site claims never reaches another customer's site
# (proxy_default_site.sh, specs/multi_tenant_docker_hosts.md WP8). It stays the
# default only while it loads first and Ubuntu's 000-default stays off, and a
# package upgrade or a site added later could change either. So on a host that
# has it, the install runs again on every run: it rewrites only what differs,
# reloads Apache only then, and fails when Apache would hand an unknown name to
# a site.
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${APACHE_DIR}/sites-available/000-joinery-no-site.conf" ]]; then
    if PDS_OUT="$(bash "${SCRIPT_DIR}/proxy_default_site.sh" install 2>&1)"; then
        printf '%s\n' "${PDS_OUT}" | grep -v -e '^default site: unchanged' -e ': answers$' | sed 's/^/housekeeping: /'
    else
        warn "the proxy's default site: $(printf '%s' "${PDS_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    fi
elif [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -d "${APACHE_DIR}/sites-enabled" ]]; then
    # A host of site containers not built --multi-tenant has no default site,
    # and the same proxy: it runs in the same sandbox. The script does nothing
    # where Apache serves a site itself or proxies to none.
    if PDS_OUT="$(bash "${SCRIPT_DIR}/proxy_default_site.sh" sandbox 2>&1)"; then
        printf '%s\n' "${PDS_OUT}" | grep -v -e '^sandbox: unchanged' -e 'not applied$' | sed 's/^/housekeeping: /'
    else
        warn "the proxy's sandbox: $(printf '%s' "${PDS_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    fi
fi

section_mark "10. The outbound limits run this release's script"
# --- 10. The outbound limits run this release's script ------------------------
# install.sh installs the limits (outbound_limits.sh) as a copy in
# /usr/local/sbin, run by the joinery-limits unit; nothing else would bring that
# copy up to a newer release. On a machine that has the unit, every run
# rewrites the copy where it differs and runs the unit then (refresh). A
# machine without the unit is left alone: installing the limits is install.sh's.
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${FS_ROOT}/etc/systemd/system/joinery-limits.service" \
        && -f "${SCRIPT_DIR}/outbound_limits.sh" ]]; then
    if OBL_OUT="$(bash "${SCRIPT_DIR}/outbound_limits.sh" refresh 2>&1)"; then
        printf '%s\n' "${OBL_OUT}" | grep -v 'installed copy current$' | sed '/^$/d; s/^/housekeeping: /'
    else
        warn "the outbound limits: $(printf '%s' "${OBL_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    fi
fi

# A multi-tenant host's walls and its update and reboot settings are install.sh's
# too (multi_tenant_host.sh install), and no other run would bring them up to a
# newer release. refresh writes them only on a host that has them.
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${FS_ROOT}/etc/apt/apt.conf.d/52joinery-multi-tenant-reboot" \
        && -f "${SCRIPT_DIR}/multi_tenant_host.sh" ]]; then
    if MTH_OUT="$(bash "${SCRIPT_DIR}/multi_tenant_host.sh" refresh 2>&1)"; then
        printf '%s\n' "${MTH_OUT}" | sed '/^$/d; s/^/housekeeping: /'
    else
        warn "the multi-tenant host settings: $(printf '%s' "${MTH_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    fi
fi

section_mark "10a. The site container engine is this release's"
# --- 10a. The site container engine is this release's ----------------------
# install.sh installs the site container engine on a new host. Every run after
# that converges it: ENGINE in this tree names the engine, which is fetched and
# installed only when it is not the current one (hash-checked against ENGINE),
# and the engine's configuration and the filter every site runs under are
# written where they differ. Replacing the engine restarts no container, and a
# new filter applies to each site the next time its container is made. A
# machine without the engine is left alone: installing it is install.sh's.
# A new engine is fetched from the management node this host's agent joined,
# then getjoinery.com (install_site_engine.sh converge names no server).
SIE="${SCRIPT_DIR}/install_site_engine.sh"
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${SIE}" ]] \
        && [[ -L /usr/local/lib/joinery-site-engine/current || -e /usr/local/lib/joinery-site-engine/current ]]; then
    if SIE_OUT="$(bash "${SIE}" converge 2>&1)"; then
        printf '%s\n' "${SIE_OUT}" | grep -v ' is current$' | sed '/^$/d; s/^/housekeeping: /'
    else
        warn "the site container engine: $(printf '%s' "${SIE_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    fi
fi

section_mark "10b. A quiet site container is held from outside"
# --- 10b. A quiet site container is held from outside -----------------------
# A dormant copy or a source frozen for a switch-over, when it is a container,
# is kept off the network by its host: a table in its own network namespace
# (site_quiet_host.sh). Every run brings the installed copy and the engine's
# hook up to this release and loads any table that is missing.
SQH="${SCRIPT_DIR}/../sysadmin_tools/site_quiet_host.sh"
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${SQH}" ]] \
        && { [[ -L /usr/local/lib/joinery-site-engine/current || -e /usr/local/lib/joinery-site-engine/current ]] || command -v docker > /dev/null 2>&1; }; then
    if ! SQH_OUT="$(bash "${SQH}" install 2>&1)"; then
        warn "the quiet sites' hook: $(printf '%s' "${SQH_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    elif ! SQH_OUT="$(bash "${SQH}" assert 2>&1)"; then
        warn "a quiet site's table: $(printf '%s' "${SQH_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    else
        printf '%s\n' "${SQH_OUT}" | sed '/^$/d; s/^/housekeeping: /'
    fi
fi

section_mark "10b2. A forwarder is believed only until its end"
# --- 10b2. A forwarder is believed only until its end ------------------------
# While a site's DNS moves to this machine, its old server forwards visitors
# here and this Apache believes the old server's X-Forwarded-For
# (trust_forwarder.sh). The switch-over takes that back once the move settles;
# every run here drops any address past its end anyway, so a trust nobody took
# back (a settle that stopped, a management node gone) does not outlive it.
TFW="${SCRIPT_DIR}/../sysadmin_tools/trust_forwarder.sh"
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${TFW}" ]] \
        && [[ -e /etc/joinery/forwarders || -e /etc/apache2/conf-available/joinery-forwarders.conf ]]; then
    if ! TFW_OUT="$(bash "${TFW}" expire 2>&1)"; then
        warn "the forwarders this machine believes: $(printf '%s' "${TFW_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    fi
fi

section_mark "10c. Site containers are replaced when Ubuntu ships a fix"
# --- 10c. Site containers are replaced when Ubuntu ships a fix -------------
# A site container's OS is its image's, and nothing inside it installs a fix.
# On a container host (the site container engine, or Docker) a nightly timer
# asks a throwaway container of the base whether Ubuntu has a security fix for
# it, builds the base fresh when it has, and replaces each site's container one
# at a time (site_refresh.sh). Every run writes the timer where it differs; a
# tree that is not root's alone is refused, since the timer runs it as root.
SRF="${SCRIPT_DIR}/site_refresh.sh"
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${SRF}" ]] \
        && { [[ -L /usr/local/lib/joinery-site-engine/current || -e /usr/local/lib/joinery-site-engine/current ]] || command -v docker > /dev/null 2>&1; }; then
    if SRF_OUT="$(bash "${SRF}" install 2>&1)"; then
        printf '%s\n' "${SRF_OUT}" | grep -v ' is current$' | sed '/^$/d; s/^/housekeeping: /'
    else
        warn "the nightly replacement of site containers: $(printf '%s' "${SRF_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    fi
fi

section_mark "10d. Security fixes are looked for every hour"
# --- 10d. Security fixes are looked for every hour ---------------------------
# Every machine (a server, a container host) records each hour which security
# fixes it is waiting for, with the package lists refreshed first: an hourly
# timer (security_check.sh), whose state the host report carries. The lists
# apt keeps are otherwise fetched twice a day, so a fix Ubuntu ships in the
# afternoon was not known of until the next morning. Written where it
# differs; a tree that is not root's alone is refused, as for 10c.
#
# A developer's box is the one machine whose tree is deliberately not root's
# alone: its root-written config/tree_owner (fix_permissions.sh) names a
# developer's account, and the tree is that account's. The publishing box is
# one, and so is a workstation that serves the working tree. The check is
# installed there too: it trusts the recorded owner, as the converger does for
# every installer it already runs there as root. Where the tree is not its
# record's alone it is refused, and that is said, not counted as a failure:
# failing every run hid every other failure on the box (B24, and localdev on
# 2026-10-29).
# Anywhere else a tree that is not root's alone still fails: a node's record
# names root, a site on a host that refuses unsigned code has a root-owned
# tree whatever the record says, and a tree that drifted from its record is
# not the developer's.
SCK="${SCRIPT_DIR}/../sysadmin_tools/security_check.sh"
sck_developer_tree() {
    # A machine run from the bundle has no site, no record and no developer;
    # nothing is read for it (a host's restrictions file with no reader in the
    # bundle would say so on every run).
    [[ "${MACHINE}" == 0 ]] || return 1
    if [[ -f "${SCRIPT_DIR}/_host_restrictions.sh" ]]; then
        # shellcheck source=_host_restrictions.sh
        . "${SCRIPT_DIR}/_host_restrictions.sh"
        host_restriction_on "${SITE_ROOT}/public_html" unsigned_packages && return 1
    fi
    # The publishing box holds the release signing key in a tree that is not
    # root's, whatever its record says.
    # A directory stat cannot read is not a developer's: an empty answer
    # must not pass for "not root".
    local sck_uid
    sck_uid="$(stat -L -c %u "$(dirname "${SCK}")" 2>/dev/null)"
    if [[ -f "${SITE_ROOT}/config/agent_signing_key" && "${sck_uid}" =~ ^[0-9]+$ && "${sck_uid}" != 0 ]]; then
        return 0
    fi
    [[ -f "${SCRIPT_DIR}/_tree_trust.sh" ]] || return 1
    # shellcheck source=_tree_trust.sh
    . "${SCRIPT_DIR}/_tree_trust.sh"
    local owner
    owner="$(joinery_tree_owner_record "${SITE_ROOT}" 2>/dev/null)" || return 1
    [[ -n "${owner}" && "${owner}" != root ]] || return 1
    [[ "$(stat -L -c %U "$(dirname "${SCK}")" 2>/dev/null)" == "${owner}" ]]
}
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${SCK}" ]] && sck_developer_tree; then
    # The check trusts the tree's recorded owner, as the converger does for
    # every installer it runs here as root (security_check.sh 1.4), so it is
    # installed. A tree that is not its record's alone is still refused, and
    # that is said, not counted.
    if SCK_OUT="$(bash "${SCK}" install 2>&1)"; then
        printf '%s\n' "${SCK_OUT}" | grep -v ' is current$' | sed '/^$/d; s/^/housekeeping: /'
    else
        say "the hourly security check is not installed on this developer's box: $(printf '%s' "${SCK_OUT}" | tail -1)"
    fi
elif [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${SCK}" ]]; then
    if SCK_OUT="$(bash "${SCK}" install 2>&1)"; then
        printf '%s\n' "${SCK_OUT}" | grep -v ' is current$' | sed '/^$/d; s/^/housekeeping: /'
    else
        warn "the hourly security check: $(printf '%s' "${SCK_OUT}" | tail -3 | tr '\n' ' ')"
        FAILED=1
    fi
fi

section_mark "10d1. An unjoined machine keeps its agent current"
# --- 10d1. An unjoined machine keeps its agent current --------------------------
# A machine with no site whose agent never joined a management node has nobody
# to hand it a new agent or bundle, so it takes them from the current release
# once a day (unjoined_refresh.sh, specs/security_fixes_on_relay_and_dns.md
# WP5). Once it joins, that is undone: its management node delivers. Never on
# the mail relay, whose code changes only with a relay update; the script
# refuses there itself, and nothing is installed.
UJR="${SCRIPT_DIR}/../sysadmin_tools/unjoined_refresh.sh"
if [[ "${MACHINE}" == 1 && "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 && -f "${UJR}" ]]; then
    if [[ -f "${FS_ROOT}/etc/joinery-agent/node_identity.json" ]]; then
        UJR_OUT="$(bash "${UJR}" remove 2>&1)" || { warn "the unjoined refresh could not be removed: $(printf '%s' "${UJR_OUT}" | tail -1)"; FAILED=1; }
        printf '%s\n' "${UJR_OUT}" | sed '/^$/d; s/^/housekeeping: /'
    elif [[ ! -e "${FS_ROOT}/opt/joinery-relay" ]]; then
        if UJR_OUT="$(bash "${UJR}" install 2>&1)"; then
            printf '%s\n' "${UJR_OUT}" | grep -v ' is current$' | sed '/^$/d; s/^/housekeeping: /'
        else
            warn "the unjoined refresh: $(printf '%s' "${UJR_OUT}" | tail -1)"
            FAILED=1
        fi
    fi
fi

section_mark "10d2. root signs in to PostgreSQL by who it is"
# --- 10d2. root signs in to PostgreSQL by who it is ----------------------------
# The postgres role has no password: root signs in over the local socket by its
# Linux user (peer, through the joinery_admin map in pg_ident.conf), and
# nothing else can sign in as postgres at all (specs/postgres_superuser_peer_auth.md).
# A machine an older installer set up is switched over here (_pg_admin.sh):
#
#   1. the map is written (harmless until a pg_hba line names it), with the
#      account a developer's box records as its tree's owner;
#   2. when no site here still signs in as postgres with a password (its
#      scheduled backup, as www-data, would be refused), the local postgres
#      line becomes peer, and root's sign-in is proved; a refusal puts the old
#      line back;
#   3. once peer answers, the role's password is cleared (every run, so one
#      set again by hand or by an older tool is cleared again), each
#      config/db_admin.php goes, and so does /root/.joinery_postgres_password on
#      a machine with a site (one whose site step failed keeps it for a retry).
#
# A site still on postgres is named on every run until site_db_role.sh gives it
# its own role (upgrade.php runs it on every upgrade).
PG_PEER_HELPER="${SCRIPT_DIR}/_pg_admin.sh"
if [[ -f "${PG_PEER_HELPER}" ]] && compgen -G "${FS_ROOT}/etc/postgresql/*/main/pg_hba.conf" >/dev/null; then
    # shellcheck source=_pg_admin.sh
    . "${PG_PEER_HELPER}"
    pg_map_account=""
    # A developer's box: the account its tree belongs to signs in as postgres
    # too, as it already may through sudo. Never root, the web server's user or
    # a system account, and never inside a container.
    # _tree_trust.sh is loaded here, not left to sck_developer_tree: on the
    # publishing box that answers from the signing key before it loads it.
    if [[ "${IN_CONTAINER}" == 0 && -f "${SCRIPT_DIR}/_tree_trust.sh" ]] && { sck_developer_tree; }; then
        # shellcheck source=_tree_trust.sh
        . "${SCRIPT_DIR}/_tree_trust.sh"
        pg_owner="$(joinery_tree_owner_record "${SITE_ROOT}" 2>/dev/null || true)"
        pg_map_account_ok "${pg_owner}" && pg_map_account="${pg_owner}"
    fi
    pg_held="$(pg_peer_gate_holds "${FS_ROOT}" || true)"
    pg_rc=0
    pg_out="$(pg_peer_converge "${FS_ROOT}" "${RUN_SYSTEM}" "${pg_map_account}")" || pg_rc=$?
    [[ -n "${pg_out}" ]] && printf '%s\n' "${pg_out}" | sed 's/^/housekeeping: /'
    while IFS= read -r pg_cfg; do
        [[ -n "${pg_cfg}" ]] && say "${pg_cfg} still signs in to PostgreSQL as postgres (or its database user could not be read), so root's sign-in stays on a password here: run site_db_role.sh for that site"
    done <<< "${pg_held}"
    # The peer line already in force with such a site here (a server installed
    # again, a container started on an image that carries the line): that
    # site's www-data backup is refused until it has its own role.
    if [[ "${pg_rc}" == 0 && "${RUN_SYSTEM}" == 1 && -n "${pg_held}" ]]; then
        pg_out="$(pg_roles_for_held_sites "${FS_ROOT}")" || FAILED=1
        [[ -n "${pg_out}" ]] && printf '%s\n' "${pg_out}" | sed 's/^/housekeeping: /'
    fi
    if [[ "${pg_rc}" == 2 ]]; then
        warn "PostgreSQL refused root's peer sign-in; the earlier line is back"
        FAILED=1
    elif [[ "${pg_rc}" == 0 && "${RUN_SYSTEM}" == 1 && -z "${pg_held}" ]]; then
        pg_out="$(pg_peer_settle "${FS_ROOT}")" || FAILED=1
        [[ -n "${pg_out}" ]] && printf '%s\n' "${pg_out}" | sed 's/^/housekeeping: /'
    fi
fi

section_mark "10e. A virtual machine does not refresh firmware it does not have"
# --- 10e. A virtual machine does not refresh firmware it does not have ----------
# fwupd-refresh fetches firmware metadata every few hours. A virtual machine
# has no firmware for it to update, so a run does nothing useful, and when the
# firmware service (LVFS) is slow every VM's run fails at once and each opens
# 'A service on the machine failed' (B30). On a VM the timer and its service
# are masked (a package upgrade cannot switch them back on) and a failure
# already recorded is cleared. A physical machine keeps them.
if [[ "${IN_CONTAINER}" == 0 && "${HAVE_SYSTEMD}" == 1 ]] && command -v systemd-detect-virt >/dev/null 2>&1 \
        && [[ "$(systemd-detect-virt --vm 2>/dev/null || true)" != "none" ]] \
        && systemctl cat fwupd-refresh.timer >/dev/null 2>&1; then
    if [[ "$(systemctl is-enabled fwupd-refresh.timer 2>/dev/null || true)" != "masked" ]]; then
        systemctl stop fwupd-refresh.timer fwupd-refresh.service >/dev/null 2>&1 || true
        if systemctl mask fwupd-refresh.timer fwupd-refresh.service >/dev/null 2>&1; then
            say "fwupd-refresh masked: a virtual machine ($(systemd-detect-virt --vm 2>/dev/null)) has no firmware to refresh"
        else
            warn "could not mask fwupd-refresh on this virtual machine"
        fi
    fi
    systemctl reset-failed fwupd-refresh.service >/dev/null 2>&1 || true
fi

section_mark "10f. A log-trimming file or init script an OS upgrade left behind goes"
# --- 10f. A log-trimming file or init script an OS upgrade left behind goes -----
# A release upgrade that moves a package's logrotate file to a new name leaves
# the old one in place, marked obsolete: Ubuntu 26.04's cloud-init-base ships
# /etc/logrotate.d/cloud-init-base and leaves 24.04's cloud-init beside it.
# logrotate refuses a log two files name, so every nightly run fails and opens
# 'A service on the machine failed'. An obsolete file still as its package
# shipped it is removed; one someone edited is theirs, kept and named. When one
# went, a failure logrotate left is cleared and it runs once.
#
# An init script the upgrade left obsolete is the same leftover, and it still
# runs: systemd turns it into a unit at every boot. 26.04's grub-common no
# longer ships /etc/init.d/grub-common (grub2-common.service does that job),
# and on a machine upgraded from 24.04 both rewrote /boot/grub/grubenv at the
# same moment of boot, so one read the other's half-written file and failed
# (jeremytunnell-vps, 2026-11-27). An obsolete init script still as shipped
# goes with its rc.d links; one someone edited is kept and named. When one
# went, a unit that failed at boot because of it is cleared.
DPKG_ADMINDIR="${FS_ROOT}/var/lib/dpkg"
if [[ -f "${DPKG_ADMINDIR}/status" ]] && command -v dpkg-query >/dev/null 2>&1; then
    LOGROTATE_REMOVED=0
    while read -r path sum flag _; do
        [[ "${flag}" == obsolete && "${path}" == /etc/logrotate.d/* && -f "${FS_ROOT}${path}" ]] || continue
        if [[ "$(md5sum < "${FS_ROOT}${path}" | cut -c1-32)" == "${sum}" ]]; then
            rm -f "${FS_ROOT}${path}"
            say "removed ${path}: an earlier release's logrotate file, left obsolete by an upgrade and never edited"
            LOGROTATE_REMOVED=1
        else
            warn "${path} is an obsolete logrotate file someone edited - left in place; if logrotate fails naming a duplicate log, it is the cause"
        fi
    done < <(dpkg-query --admindir="${DPKG_ADMINDIR}" -W -f='${Conffiles}\n' 2>/dev/null)
    INITD_REMOVED=0
    while read -r path sum flag _; do
        [[ "${flag}" == obsolete && "${path}" =~ ^/etc/init\.d/[A-Za-z0-9._-]+$ && -f "${FS_ROOT}${path}" ]] || continue
        if [[ "$(md5sum < "${FS_ROOT}${path}" | cut -c1-32)" == "${sum}" ]]; then
            name="${path#/etc/init.d/}"
            rm -f "${FS_ROOT}${path}" "${FS_ROOT}"/etc/rc[0-6S].d/[SK][0-9][0-9]"${name}"
            say "removed ${path} and its rc.d links: an init script an upgrade left obsolete, never edited"
            INITD_REMOVED=1
        else
            warn "${path} is an obsolete init script someone edited - left in place; it still runs at boot"
        fi
    done < <(dpkg-query --admindir="${DPKG_ADMINDIR}" -W -f='${Conffiles}\n' 2>/dev/null)
    if [[ "${INITD_REMOVED}" == 1 && "${HAVE_SYSTEMD}" == 1 && -z "${FS_ROOT}" ]]; then
        systemctl daemon-reload >/dev/null 2>&1 || true
        # The boot-time recorder that lost the race: its job is done by a run now.
        if [[ "$(systemctl is-failed grub2-common.service 2>/dev/null || true)" == failed ]]; then
            systemctl reset-failed grub2-common.service >/dev/null 2>&1 || true
            systemctl start --no-block grub2-common.service >/dev/null 2>&1 || true
            say "grub2-common's boot failure cleared and the successful boot recorded"
        fi
    fi
    if [[ "${LOGROTATE_REMOVED}" == 1 && "${HAVE_SYSTEMD}" == 1 ]] \
            && [[ "$(systemctl is-failed logrotate.service 2>/dev/null || true)" == failed ]]; then
        systemctl reset-failed logrotate.service >/dev/null 2>&1 || true
        systemctl start --no-block logrotate.service >/dev/null 2>&1 || true
        say "logrotate's failure cleared and a run started"
    fi
fi

section_mark "10g. One process ended for want of memory does not end its service"
# --- 10g. One process ended for want of memory does not end its service --------
# When the machine runs out of memory the kernel ends one process, and systemd
# then stops the whole service it belonged to (OOMPolicy=stop, its default).
# These services each run many processes and replace a lost one by themselves:
# PostgreSQL is back in under a second. Stopped, PostgreSQL and Postfix stay
# down until a person starts them, since Ubuntu gives them no Restart
# (localdev, 2026-12-23: no database for ten minutes after one query's process
# was ended); PHP and the agent come back, without the pages and jobs under way.
# So a lost process ends nothing else, and the two that had none are started
# again when they fail, after 5 seconds at first and at most a minute apart: a
# database whose disk was full comes back once there is room. systemd counts
# every restart since the service was last started by hand or by a boot, and
# running well in between does not clear the count: from the sixth on, each
# waits the full minute. That is why the longest wait is short. It is not a flat
# 5 seconds, because one that starts and fails at once would then look up at
# most of host_report.sh's looks, which lists one that waits for its next try
# among the failed units (systemd itself does not).
# One stopped on purpose stays stopped. Read at a daemon-reload: nothing is
# restarted for it. Apache's own unit already says this. A container has no
# systemd: _site_supervisor.sh starts PostgreSQL, PHP-FPM, Apache and cron
# there, and cron the agent; it has no mail server.
OOM_DROPIN="joinery-oom.conf"
OOM_UNITS="${FS_ROOT}/etc/systemd/system"
oom_unit_is_here() {  # UNIT
    [[ -f "${FS_ROOT}/usr/lib/systemd/system/$1" || -f "${OOM_UNITS}/$1" ]]
}
if [[ "${IN_CONTAINER}" == 0 ]]; then
    OOM_CHANGED=0
    OOM_LIST=(postgresql@.service postfix.service joinery-agent.service)
    for f in "${FS_ROOT}"/usr/lib/systemd/system/php*-fpm.service; do
        [[ -f "${f}" ]] && OOM_LIST+=("$(basename "${f}")")
    done
    CANDIDATE="$(mktemp)"
    for unit in "${OOM_LIST[@]}"; do
        oom_unit_is_here "${unit}" || continue
        {
            echo '# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.'
            echo '# One process of this service ended for want of memory does not stop the service.'
            printf '[Service]\nOOMPolicy=continue\n'
            case "${unit}" in
                postgresql@.service|postfix.service)
                    printf '# Started again when it fails, and after a longer wait each time, up to a minute.\n'
                    printf 'Restart=on-failure\nRestartSec=5s\nRestartSteps=5\nRestartMaxDelaySec=1min\n' ;;
            esac
        } > "${CANDIDATE}"
        if install_file "${OOM_UNITS}/${unit}.d/${OOM_DROPIN}" "${CANDIDATE}"; then
            say "wrote ${OOM_UNITS}/${unit}.d/${OOM_DROPIN}: one of its processes ended for want of memory no longer stops it"
            OOM_CHANGED=1
        fi
    done
    rm -f -- "${CANDIDATE:?}"
    # A service that is gone (an old PHP version, Postfix removed) takes its file with it.
    for f in "${OOM_UNITS}"/*.service.d/"${OOM_DROPIN}"; do
        [[ -f "${f}" ]] || continue
        unit="$(basename "$(dirname "${f}")" .d)"
        oom_unit_is_here "${unit}" && continue
        rm -f -- "${f:?}"
        rmdir "$(dirname "${f}")" 2>/dev/null || true
        OOM_CHANGED=1
    done
    if [[ "${OOM_CHANGED}" == 1 && "${HAVE_SYSTEMD}" == 1 ]]; then
        systemctl daemon-reload >/dev/null 2>&1 || { warn "systemd did not read its settings again (daemon-reload)"; FAILED=1; }
    fi
fi

section_mark "11. The kernel loads nothing a site can ask for and no machine uses"
# --- 11. The kernel loads nothing a site can ask for and no machine uses -------
# Any process can make the kernel load a module: by opening a socket of a
# family or protocol not loaded yet, by naming a netlink family, or by giving a
# terminal a line discipline. A site's web user on a shared host made it load
# sctp, can and can_raw (gvisor_site_sandbox_trial.md B2). Each one is
# kernel code every site can then reach, and old protocol code is where many
# kernel privilege escalations began. No site and no machine here uses these:
# the kernel is told never to load them ("install NAME /bin/false" refuses even
# modprobe NAME; "blacklist NAME" keeps their aliases from naming them), and
# one already loaded and unused is unloaded. Line disciplines are refused as a
# class: the kernel loads one for a process without CAP_SYS_MODULE only while
# dev.tty.ldisc_autoload is 1. The other kernel settings keep BPF, the kernel log
# and pointers, perf, userfaultfd, kexec and user namespaces out of an
# unprivileged process's reach, refuse it a link or file another user placed in
# a shared directory, and give every site's www-data (one host uid where user
# ids are remapped) inotify instances enough for twelve sites. The network
# settings are the ones install.sh once wrote on a server only. Each is pinned
# even where Ubuntu ships the same value, so a distro change or a hand edit
# cannot loosen a shared kernel quietly. kernel.modules_disabled is not used:
# Docker loads bridge and netfilter modules when a site's network is made.
# Off the list on purpose:
# what a server's owner may run (WireGuard, IPsec's xfrm_user, which Docker
# also holds on a Docker host, ip_vs, nbd, Open vSwitch), af_alg, which
# cryptsetup uses, and vsock, which a virtual machine's own hardware loads. Every file here is written
# whole on every run.
#
# blacklist-rare-network.conf beside the list is kmod's own config file. Where
# what changed it was ours - install.sh's appended lines, or the whole file an
# earlier run wrote - it is put back byte for byte as kmod shipped it: apt holds
# back an update to a package whose config file was changed here. An operator's
# own edits to it are theirs and stay.
# The list itself, and which entries a hardware driver can be built on, are
# RARE_MODULES and RARE_UNLESS_A_MODULE_HOLDS in _kernel_settings.sh, which the
# host report reads too. One of the second kind that a loaded module holds is
# left off this machine's list, and the run says which module holds it.
PROC_MODULES="${FS_ROOT}/proc/modules"
# The kernel and network settings, one list for this, the host report and
# multi_tenant_host.sh check (_kernel_settings.sh beside this script).
KERNEL_SETTINGS_HELPER="${SCRIPT_DIR}/_kernel_settings.sh"
# Empty unless the helper sets it: an earlier helper beside this script has no such list.
RARE_MODULES=()
if [[ -f "${KERNEL_SETTINGS_HELPER}" ]]; then
    # shellcheck source=_kernel_settings.sh
    . "${KERNEL_SETTINGS_HELPER}"
else
    KERNEL_SETTINGS=(); NETWORK_SETTINGS=(); RARE_MODULES=()
fi
MODPROBE_CONF="${FS_ROOT}/etc/modprobe.d/joinery-rare-modules.conf"
KMOD_CONF="${FS_ROOT}/etc/modprobe.d/blacklist-rare-network.conf"
# Named to sort after every sysctl.d file the distribution ships: at boot
# systemd-sysctl applies /etc, /run and /usr/lib's files in the order of their
# names, the last to name a key winning, and Ubuntu's 99-protect-links.conf sets
# fs.protected_fifos = 1. Under its earlier name, 90-joinery-kernel.conf, every
# boot loosened it until the next run applied the file again.
KERNEL_SYSCTL_CONF="${FS_ROOT}/etc/sysctl.d/99-zz-joinery-kernel.conf"
KERNEL_SYSCTL_CONF_EARLIER="${FS_ROOT}/etc/sysctl.d/90-joinery-kernel.conf"
NETWORK_SYSCTL_CONF="${FS_ROOT}/etc/sysctl.d/99-security.conf"
# kexec is locked on every machine. The one exception is a machine whose root
# wrote KDUMP_ALLOWED (localdev, to catch its freezes): kdump loads its crash
# kernel with kexec, and kernel.kexec_load_disabled cannot be undone until the
# next boot, so there the boot file leaves it out and joinery-kexec-lock.service
# sets it once kdump-tools has loaded the crash kernel. Every run there loads a
# missing crash kernel while kexec is still open, then locks it. A machine
# without the file keeps kexec in the boot file and has no lock unit.
KDUMP_ALLOWED="${FS_ROOT}/etc/joinery/kdump_allowed"
KEXEC_LOCK_UNIT="${FS_ROOT}/etc/systemd/system/joinery-kexec-lock.service"
# blacklist-rare-network.conf as kmod ships it on Ubuntu 24.04 and 26.04. It is
# written back only when its checksum is the one dpkg recorded for this kmod.
kmod_shipped_rare_network() { cat <<'EOF'
# Many less commonly used network protocols have recently had various
# security flaws discovered. In an effort to reduce the scope of future
# vulnerability exploitations, they are being blacklisted here so that
# unprivileged users cannot use them by default. System owners can still
# either modify this file, or specifically modprobe any needed protocols.

# ax25
alias net-pf-3 off
# netrom
alias net-pf-6 off
# x25
alias net-pf-9 off
# rose
alias net-pf-11 off
# decnet
alias net-pf-12 off
# econet
alias net-pf-19 off
# rds
alias net-pf-21 off
# af_802154
alias net-pf-36 off
EOF
}
if [[ "${IN_CONTAINER}" == 0 && -d "${FS_ROOT}/etc/modprobe.d" ]]; then
    shipped="$(dpkg-query --admindir="${FS_ROOT}/var/lib/dpkg" -W -f='${Conffiles}\n' kmod 2>/dev/null \
        | awk '$1 == "/etc/modprobe.d/blacklist-rare-network.conf" { print $2; exit }')"
    if [[ -n "${shipped}" && -f "${KMOD_CONF}" && "$(md5sum < "${KMOD_CONF}" | cut -c1-32)" != "${shipped}" ]]; then
        CANDIDATE="$(mktemp)"
        if grep -q '^# Written by host_housekeeping.sh' "${KMOD_CONF}"; then
            kmod_shipped_rare_network > "${CANDIDATE}"
        else
            # install.sh appended these four, once per server install.
            grep -v -x -E 'install (dccp|sctp|rds|tipc) /bin/true' "${KMOD_CONF}" > "${CANDIDATE}"
        fi
        if [[ "$(md5sum < "${CANDIDATE}" | cut -c1-32)" == "${shipped}" ]]; then
            install_file "${KMOD_CONF}" "${CANDIDATE}" && say "put ${KMOD_CONF} back as kmod shipped it"
        elif grep -q '^# Written by host_housekeeping.sh' "${KMOD_CONF}"; then
            warn "${KMOD_CONF} holds the module list an earlier run wrote, and this kmod shipped another text; put kmod's back: rm ${KMOD_CONF} && apt-get install --reinstall -o Dpkg::Options::=--force-confmiss kmod"
        fi
        rm -f "${CANDIDATE}"
    fi
    LISTED_MODULES=()
    if [[ ${#RARE_MODULES[@]} -gt 0 ]]; then
        while read -r kind m holders; do
            if [[ "${kind}" == held ]]; then
                warn "${m} stays loadable on this machine: the loaded module ${holders} is built on it and could not load at the next boot without it"
            else
                LISTED_MODULES+=("$m")
            fi
        done < <(rare_modules_plan "${PROC_MODULES}")
    fi
    if [[ ${#RARE_MODULES[@]} -eq 0 ]]; then
        FAILED=1
        warn "no list of modules the kernel never loads in ${KERNEL_SETTINGS_HELPER}: it was not written; this machine's support bundle is incomplete"
    else
        CANDIDATE="$(mktemp)"
        {
            echo "# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive."
            echo "# Modules no site and no machine here uses, which any process could otherwise make"
            echo "# the kernel load: never loaded, not even by modprobe NAME."
            for m in "${LISTED_MODULES[@]}"; do printf 'install %s /bin/false\nblacklist %s\n' "$m" "$m"; done
        } > "${CANDIDATE}"
        if install_file "${MODPROBE_CONF}" "${CANDIDATE}"; then
            say "wrote ${MODPROBE_CONF}: ${#LISTED_MODULES[@]} modules the kernel never loads"
        fi
        rm -f "${CANDIDATE}"
    fi
    if [[ "${RUN_SYSTEM}" == 1 && -r /proc/modules ]]; then
        for m in "${LISTED_MODULES[@]}"; do
            # /proc/modules: name, size, how many hold it.
            held="$(awk -v n="$m" '$1 == n { print $3; exit }' /proc/modules)"
            [[ -n "${held}" ]] || continue
            if [[ "${held}" == 0 ]] && modprobe -r "$m" >/dev/null 2>&1; then
                say "unloaded ${m}: the kernel had loaded it, and nothing held it"
            else
                warn "${m} is loaded and in use, so it stays until the next boot, which will not load it; find what uses it: lsmod | grep ${m}"
            fi
        done
    fi
fi
# One sysctl file: written whole and applied. $1 the file, $2 one comment line
# saying what it holds, the rest its settings.
write_sysctl_file() {
    local file="$1" what="$2" candidate
    shift 2
    candidate="$(mktemp)"
    {
        echo "# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive."
        echo "# ${what}"
        printf '%s\n' "$@"
    } > "${candidate}"
    if install_file "${file}" "${candidate}"; then
        say "wrote ${file}"
    fi
    rm -f "${candidate}"
    [[ "${RUN_SYSTEM}" == 1 ]] || return 0
    # -e: a setting this kernel does not have is passed over, not an error.
    sysctl -e -q -p "${file}" >/dev/null 2>&1 || true
}
# Only where KDUMP_ALLOWED exists: the unit that locks kexec after the crash
# kernel loads at boot, and on this run the crash kernel loaded (while kexec is
# still open) and kexec locked.
kexec_lock_after_kdump() {
    local candidate
    candidate="$(mktemp)"
    cat > "${candidate}" <<'UNIT'
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
# Only where /etc/joinery/kdump_allowed exists: kexec stays open at boot until kdump-tools has loaded the crash kernel.
[Unit]
Description=Lock kexec once the crash kernel is loaded (Joinery)
After=kdump-tools.service
ConditionPathExists=/etc/joinery/kdump_allowed

[Service]
Type=oneshot
ExecStart=/usr/sbin/sysctl -q -w kernel.kexec_load_disabled=1

[Install]
WantedBy=multi-user.target
UNIT
    if install_file "${KEXEC_LOCK_UNIT}" "${candidate}"; then
        say "wrote ${KEXEC_LOCK_UNIT}: ${KDUMP_ALLOWED} exists, so kexec locks after the crash kernel loads"
        [[ "${HAVE_SYSTEMD}" == 1 ]] && systemctl daemon-reload >/dev/null 2>&1
    fi
    rm -f "${candidate}"
    if [[ "${HAVE_SYSTEMD}" == 1 ]] && ! systemctl is-enabled --quiet joinery-kexec-lock.service 2>/dev/null; then
        systemctl enable joinery-kexec-lock.service >/dev/null 2>&1 \
            || warn "could not enable joinery-kexec-lock.service: the next boot leaves kexec open"
    fi
    [[ "${RUN_SYSTEM}" == 1 ]] || return 0
    if [[ "$(cat /proc/sys/kernel/kexec_load_disabled 2>/dev/null)" == 0 \
            && "$(cat /sys/kernel/kexec_crash_loaded 2>/dev/null)" != 1 ]] && command -v kdump-config >/dev/null 2>&1; then
        if kdump-config load >/dev/null 2>&1; then
            say "loaded the crash kernel before locking kexec"
        else
            warn "kdump-config load failed: no crash kernel is loaded (kdump-config load names why)"
        fi
    fi
    sysctl -q -w kernel.kexec_load_disabled=1 >/dev/null 2>&1 || true
    if [[ "$(cat /sys/kernel/kexec_crash_loaded 2>/dev/null)" != 1 ]]; then
        warn "${KDUMP_ALLOWED} exists but no crash kernel is loaded: kexec was locked before it could load; the next boot loads it"
    fi
}
# UFW applies a sysctl file of its own each time the firewall starts (every
# boot, every ufw reload), after the files above were applied, and Ubuntu's copy
# sets log_martians to 0. A pinned setting that file also names is written there
# with the pinned value, so starting the firewall never loosens one. Its other
# lines, and the file where UFW is not installed, are left as they are.
UFW_SYSCTL_CONF="${FS_ROOT}/etc/ufw/sysctl.conf"
align_ufw_sysctl() {
    local candidate line key
    [[ -f "${UFW_SYSCTL_CONF}" ]] || return 0
    candidate="$(mktemp)"
    cp "${UFW_SYSCTL_CONF}" "${candidate}"
    for line in "${KERNEL_SETTINGS[@]}" "${NETWORK_SETTINGS[@]}"; do
        key="${line%% = *}"
        # UFW spells a key with slashes: net/ipv4/conf/all/log_martians.
        sed -i -E "s|^([[:space:]]*)${key//./\/}[[:space:]]*=.*$|\1${key//./\/}=${line#* = }|" "${candidate}"
    done
    if install_file "${UFW_SYSCTL_CONF}" "${candidate}"; then
        say "wrote the pinned values into ${UFW_SYSCTL_CONF}"
    fi
    rm -f "${candidate}"
}
if [[ "${IN_CONTAINER}" == 0 && -d "${FS_ROOT}/etc/sysctl.d" ]]; then
    if [[ ${#KERNEL_SETTINGS[@]} -eq 0 ]]; then
        # Never an empty file in place of the settings.
        warn "no ${KERNEL_SETTINGS_HELPER}: the kernel and network settings were not written; this machine's support bundle is incomplete"
        FAILED=1
    else
        kernel_boot_settings=("${KERNEL_SETTINGS[@]}")
        if [[ -f "${KDUMP_ALLOWED}" ]]; then
            kernel_boot_settings=()
            for line in "${KERNEL_SETTINGS[@]}"; do
                [[ "${line}" == "kernel.kexec_load_disabled = "* ]] || kernel_boot_settings+=("${line}")
            done
        fi
        write_sysctl_file "${KERNEL_SYSCTL_CONF}" "What an unprivileged process may reach of the kernel, and the inotify instances every site's www-data shares." "${kernel_boot_settings[@]}"
        if [[ -f "${KDUMP_ALLOWED}" ]]; then
            kexec_lock_after_kdump
        elif [[ -f "${KEXEC_LOCK_UNIT}" ]]; then
            if [[ "${HAVE_SYSTEMD}" == 1 ]]; then
                systemctl disable joinery-kexec-lock.service >/dev/null 2>&1 || true
            fi
            rm -f "${KEXEC_LOCK_UNIT}"
            [[ "${HAVE_SYSTEMD}" == 1 ]] && systemctl daemon-reload >/dev/null 2>&1
            say "removed ${KEXEC_LOCK_UNIT}: ${KDUMP_ALLOWED} is gone, so boot locks kexec itself"
        fi
        if [[ -f "${KERNEL_SYSCTL_CONF_EARLIER}" ]]; then
            rm -f "${KERNEL_SYSCTL_CONF_EARLIER}"
            say "removed ${KERNEL_SYSCTL_CONF_EARLIER}: its settings are in ${KERNEL_SYSCTL_CONF}, which boot applies last"
        fi
        write_sysctl_file "${NETWORK_SYSCTL_CONF}" "No source nothing routes to, no redirect and no source route accepted; SYN floods met with cookies." "${NETWORK_SETTINGS[@]}"
        align_ufw_sysctl
        # The interfaces' own settings, which no file names, then each value
        # read back from the running kernel.
        if [[ "${RUN_SYSTEM}" == 1 ]]; then
            while read -r key got want; do
                say "set ${key} to ${want} (was ${got})"
            done < <(kernel_settings_put_back interface)
            while read -r state key got want; do
                [[ "${state}" == drift ]] || continue
                warn "${key} is ${got}, not ${want} just after this run applied it: this kernel refuses it, or something else on the machine keeps setting it"
            done < <(kernel_settings_state)
        fi
        # The connection table: its size and how long an idle open connection
        # is kept (_kernel_settings.sh). The converger holds it every minute.
        if [[ "${RUN_SYSTEM}" == 1 ]] && declare -F connection_table_hold >/dev/null; then
            while IFS= read -r line; do say "${line}"; done < <(connection_table_hold /proc)
        fi
    fi
fi

# Bare-metal installs before install.sh 2.23 opened PostgreSQL's port to every
# address (`ufw allow 5432/tcp`). Nothing connects to it from outside -- jobs
# run psql and pg_dump on the machine -- so the rule is only attack surface,
# and install stopped adding it; a machine installed before that still has it.
# A rule from Anywhere is deleted, highest number first so the numbers left do
# not shift; one that names a source is someone's own choice and stays.
close_world_postgres_rule() {
    command -v ufw >/dev/null 2>&1 || return 0
    local rules n
    rules="$(ufw status numbered 2>/dev/null)" || return 0
    while read -r n; do
        [[ -n "${n}" ]] || continue
        if ufw --force delete "${n}" >/dev/null 2>&1; then
            say "deleted firewall rule ${n}, which opened PostgreSQL (5432) to every address: nothing connects to it from outside"
        else
            warn "could not delete firewall rule ${n}, which opens PostgreSQL (5432) to every address"
            FAILED=1
        fi
    done < <(printf '%s\n' "${rules}" \
        | grep -E '^\[ *[0-9]+\] +5432(/tcp)?( \(v6\))? +ALLOW IN +Anywhere( \(v6\))? *$' \
        | sed -E 's/^\[ *([0-9]+)\].*/\1/' | sort -rn)
}
if [[ "${IN_CONTAINER}" == 0 && "${RUN_SYSTEM}" == 1 ]]; then
    close_world_postgres_rule
fi

section_mark "12. PHP runs inside a fence"
# --- 12. PHP runs inside a fence ----------------------------------------------
# One systemd settings file for each PHP-FPM service on this machine: PHP runs
# as the web user from its first process, cannot become root, sees the disk
# read-only but for the sites' data folders and its own few, runs nothing from
# a folder it can write, and cannot reach a cloud provider's metadata address
# (docs/deploy_and_upgrade.md, "The PHP service's fence").
#
# One fenced state and one unfenced state, never a half. The fence is written
# when all three hold:
#   1. sudo lets the web user run nothing (every root helper is asked for
#      through the site's root request queue);
#   2. the jail launcher is absent, or its daemon runs a command for a caller
#      that may not gain privileges;
#   3. every site here is on a release that knows the fence (its tree has the
#      proof page).
# A server already fenced stays fenced when one stops holding, and says so.
#
# After a change the service is restarted and PROVEN: every site answers its
# proof page (/php_sandbox_proof: PHP writes and removes a file in each of the
# site's data folders). No answer within 15 seconds and the fence is taken
# back, the service restarted, a mark left so the next runs do not try again
# on this release, and this run fails.
#
#   /etc/joinery/php-sandbox.off   no fence on this machine, and any is removed:
#                                  a developer's machine, where tests and tools
#                                  run PHP in ways a fence refuses
SBX_WEB_USER="www-data"
SBX_DROPIN="joinery-sandbox.conf"
SBX_POOL_FILE="zz-joinery-sandbox.conf"
SBX_INI_FILE="99-joinery-sandbox.ini"
SBX_OFF="${FS_ROOT}/etc/joinery/php-sandbox.off"
SBX_FAILED="${FS_ROOT}/var/lib/joinery/php-sandbox.failed"
# Why this machine has no fence, in one line, for the host report; absent on a fenced machine.
SBX_WHY="${FS_ROOT}/var/lib/joinery/php-sandbox.why"
# There from just before a restart until its proof is over: a run that finds
# it was preceded by one killed in between, and proves again.
SBX_PROVING="${FS_ROOT}/var/lib/joinery/php-sandbox.proving"
# The sites that did not answer when the fence was written, one name a line:
# asked again by each later run until they prove themselves.
SBX_SILENT_FILE="${FS_ROOT}/var/lib/joinery/php-sandbox.silent"
SBX_CLI_DIR="/etc/joinery/php-web-cli.d"
SBX_LOG_DIR="/var/log/joinery-php"
SBX_ROTATE="${FS_ROOT}/etc/logrotate.d/joinery-php"
SBX_ROOTS="${FS_ROOT}/etc/joinery/jail-roots"
SBX_JAIL="/usr/local/sbin/joinery-jail"
SBX_PROOF_SECONDS=15
# The sudo rule files the platform's plugins once wrote for the web user. An
# installer removes its own, but runs only while its plugin is on.
SBX_SUDO_FILES="joinery-relay joinery-dkim-add joinery-mail-gateway joinery-office-editor"

# A fixture's answers, read only where no system command runs:
# "sudo=none|rules jail=absent|answers|silent proof=ok|failed seal=ok|failed silent=SITE later=ok|failed|silent pg=answers|silent|broken|jiton|stopped|busy pgdown=VER-NAME".
sbx_fixture() {  # KEY
    local pair
    for pair in ${JOINERY_HOUSEKEEPING_SANDBOX:-}; do
        [[ "${pair%%=*}" == "$1" ]] && { printf '%s' "${pair#*=}"; return 0; }
    done
    return 1
}

# Keep the one-line reason the host report reads; no reason means fenced.
sbx_why() {  # [REASON]
    if [[ -z "${1:-}" ]]; then
        rm -f -- "${SBX_WHY:?}"
    elif [[ "$(cat "${SBX_WHY}" 2>/dev/null)" != "$1" ]]; then
        mkdir -p "$(dirname "${SBX_WHY}")"
        printf '%s\n' "$1" > "${SBX_WHY}"
    fi
}

# The PHP versions with an FPM service here, one a line.
sbx_versions() {
    local d v
    for d in "${FS_ROOT}"/etc/php/*/fpm; do
        [[ -d "${d}" ]] || continue
        v="$(basename "$(dirname "${d}")")"
        [[ "${v}" =~ ^[0-9]+\.[0-9]+$ ]] && php_fpm_here "${v}" && printf '%s\n' "${v}"
    done
}

# The site roots here, one a line, as PHP sees them (no fixture prefix). A
# name that could not sit unquoted in a settings file is not a site of ours.
sbx_sites() {
    local d name
    for d in "${FS_ROOT}"/var/www/html/*/public_html; do
        [[ -d "${d}" && ! -L "${d%/public_html}" ]] || continue
        name="$(basename "$(dirname "${d}")")"
        [[ "${name}" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$ ]] || continue
        printf '/var/www/html/%s\n' "${name}"
    done
}

# The sites here that are set up (a config file), one root a line.
sbx_config_sites() {
    local site
    while read -r site; do
        [[ -f "${FS_ROOT}${site}/config/Globalvars_site.php" ]] && printf '%s\n' "${site}"
    done < <(sbx_sites)
}

# The folders PHP may write: each site's six and its backup ledger, and its
# own few. The ledger (config/backup-ledger, the web user's, 700) is where a
# backup records what it uploaded; one started from the Backups page runs
# inside the fence.
sbx_writable() {
    local site folder
    while read -r site; do
        [[ -n "${site}" ]] || continue
        for folder in uploads static_files cache logs backups storage; do
            printf '%s/%s\n' "${site}" "${folder}"
        done
        # The backup ledger is made at a site's first backup, later than the
        # rest. systemd skips a writable folder that is absent when the service
        # starts, so it is listed only once it is there: its arrival changes
        # these settings, which restarts PHP with the folder writable.
        [[ -d "${FS_ROOT}${site}/config/backup-ledger" && ! -L "${FS_ROOT}${site}/config/backup-ledger" ]] \
            && printf '%s/config/backup-ledger\n' "${site}"
    done < <(sbx_sites)
    printf '%s\n' /var/lib/php /run/php /var/lib/joinery/sites "${SBX_LOG_DIR}"
}

# The packaged unit's socket-helper lines, kept root's: with User= set every
# command of the service runs as the web user unless it says otherwise.
sbx_root_exec_lines() {  # VERSION
    local unit="" f line key val
    for f in "${FS_ROOT}/usr/lib/systemd/system/php$1-fpm.service" "${FS_ROOT}/lib/systemd/system/php$1-fpm.service"; do
        [[ -f "${f}" ]] && { unit="${f}"; break; }
    done
    [[ -n "${unit}" ]] || return 0
    for key in ExecStartPost ExecStopPost; do
        grep -q "^${key}=" "${unit}" || continue
        printf '%s=\n' "${key}"
        while IFS= read -r line; do
            val="${line#"${key}"=}"
            if [[ "${val}" == -* ]]; then
                printf '%s=+-%s\n' "${key}" "${val#-}"
            else
                printf '%s=+%s\n' "${key}" "${val}"
            fi
        done < <(grep "^${key}=" "${unit}")
    done
}

sbx_dropin_text() {  # VERSION
    local path
    cat <<EOF
# Written by host_housekeeping.sh (Joinery) on every run - edits here do not survive.
# The PHP service's fence. /etc/joinery/php-sandbox.off takes it off this machine.
[Service]
NoNewPrivileges=yes
User=${SBX_WEB_USER}
Group=${SBX_WEB_USER}
$(sbx_root_exec_lines "$1")
ProtectSystem=strict
PrivateTmp=yes
ProtectHome=yes
PrivateDevices=yes
ProtectProc=invisible
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6
RestrictNamespaces=yes
MemoryDenyWriteExecute=yes
RestrictRealtime=yes
LockPersonality=yes
SystemCallArchitectures=native
SystemCallFilter=@system-service
SystemCallFilter=~memfd_create memfd_secret
SystemCallErrorNumber=EPERM
IPAddressDeny=169.254.0.0/16 fe80::/10 fd00:a9fe:a9fe::1 fd00:ec2::254 fd20:ce::254 168.63.129.16
EOF
    while read -r path; do
        printf 'ReadWritePaths=-%s\n' "${path}"
    done < <(sbx_writable)
    while read -r path; do
        printf 'NoExecPaths=-%s\n' "${path}"
    done < <(sbx_writable; printf '%s\n' /tmp /var/tmp /dev/shm)
}

# Is any PHP-FPM service here fenced now?
sbx_fenced() {
    local v versions
    mapfile -t versions < <(sbx_versions)
    for v in "${versions[@]}"; do
        [[ -f "${FS_ROOT}/etc/systemd/system/php${v}-fpm.service.d/${SBX_DROPIN}" ]] && return 0
    done
    return 1
}

# Restart one version's service. A service that was stopped stays stopped.
# Fails when one that ran does not run afterwards.
sbx_restart() {  # VERSION
    [[ "${RUN_SYSTEM}" == 1 ]] || { say "(fixture) php$1-fpm would be restarted"; return 0; }
    systemctl is-active --quiet "php$1-fpm" || return 0
    systemctl restart "php$1-fpm" >/dev/null 2>&1
    systemctl is-active --quiet "php$1-fpm"
}

# Take the fence off: every file this section wrote for PHP's own settings,
# and a restart of each service that had one. The log folder and the jail's
# list stay; nothing reads them amiss.
# The fence settings of a PHP version that is no longer here (an OS upgrade
# removed it): gone, or the host report would read a fence that fences
# nothing. Only this section's own file; the folder goes when that empties it.
sbx_sweep_gone() {
    local d v swept=0
    for d in "${FS_ROOT}"/etc/systemd/system/php*-fpm.service.d; do
        [[ -f "${d}/${SBX_DROPIN}" ]] || continue
        v="${d##*/php}"; v="${v%-fpm.service.d}"
        [[ "${v}" =~ ^[0-9]+\.[0-9]+$ ]] || continue
        php_fpm_here "${v}" && continue
        rm -f -- "${d:?}/${SBX_DROPIN}"
        rmdir "${d}" 2>/dev/null || true
        say "removed the fence settings of php${v}-fpm: that PHP version is no longer here"
        swept=1
    done
    if [[ "${swept}" == 1 && "${RUN_SYSTEM}" == 1 ]]; then
        systemctl daemon-reload >/dev/null 2>&1 || true
    fi
}
sbx_remove() {
    local v f gone removed=0
    while read -r v; do
        gone=0
        for f in "${FS_ROOT}/etc/systemd/system/php${v}-fpm.service.d/${SBX_DROPIN}" \
                 "${FS_ROOT}/etc/php/${v}/fpm/pool.d/${SBX_POOL_FILE}" \
                 "${FS_ROOT}/etc/php/${v}/fpm/conf.d/${SBX_INI_FILE}"; do
            [[ -e "${f}" ]] || continue
            rm -f -- "${f:?}"
            gone=1
        done
        rmdir "${FS_ROOT}/etc/systemd/system/php${v}-fpm.service.d" 2>/dev/null || true
        if [[ "${gone}" == 1 ]]; then
            removed=1
            [[ "${RUN_SYSTEM}" == 1 ]] && systemctl daemon-reload >/dev/null 2>&1
            sbx_restart "${v}" || warn "php${v}-fpm did not come back after its fence was removed"
        fi
    done < <(sbx_versions)
    rm -f -- "${SBX_ROTATE:?}" "${SBX_PROVING:?}" "${SBX_SILENT_FILE:?}"
    for f in "${FS_ROOT}"/var/lib/joinery/sites/*/php_sandbox_proof; do
        [[ -e "${f}" || -L "${f}" ]] && rm -f -- "${f:?}"
    done
    [[ "${removed}" == 1 ]]
}

# Ask one site for its proof. Prints nothing; 0 when the site answered that it
# is fenced and wrote every folder. The token is root's, lives for this one
# question, and is why nobody else is answered.
sbx_site_proves() {  # SITE_ROOT DOMAIN LINE...  (the lines the answer must hold)
    local name token tokfile body scheme port rc=1 want ok site_arg="$1" domain_arg="$2"
    shift 2
    SBX_ANSWERED=0
    name="$(basename "${site_arg}")"
    tokfile="/var/lib/joinery/sites/${name}/php_sandbox_proof"
    token="$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    [[ "${token}" =~ ^[0-9a-f]{32}$ ]] || return 1
    # One a killed run left is removed, never written through.
    rm -f -- "${tokfile:?}"
    ( umask 027; printf '%s\n' "${token}" > "${tokfile}" ) || return 1
    chown root:"${SBX_WEB_USER}" "${tokfile}" && chmod 640 "${tokfile}"
    for scheme in https http; do
        [[ "${scheme}" == https ]] && port=443 || port=80
        body="$(timeout 10 curl -s -k --max-time 8 --max-filesize 4096 -H "X-Joinery-Proof: ${token}" \
            --resolve "${domain_arg}:${port}:127.0.0.1" "${scheme}://${domain_arg}/php_sandbox_proof" 2>/dev/null)" || continue
        grep -qE '^fenced=[01]$' <<< "${body}" && SBX_ANSWERED=1
        ok=1
        for want in "$@"; do
            grep -qxF -- "${want}" <<< "${body}" || ok=0
        done
        # No line asked for: did the site answer its proof page at all?
        (( $# > 0 )) || grep -qE '^fenced=[01]$' <<< "${body}" || ok=0
        if [[ "${ok}" == 1 ]]; then
            rc=0
            break
        fi
        SBX_PROOF_SAID="$(grep -E '^[a-z_]+=(refused|not_removed|0|unavailable|failed)$' <<< "${body}" | tr '\n' ' ')"
    done
    rm -f -- "${tokfile:?}"
    return "${rc}"
}

# The sites Apache serves here that can be asked for a proof, as "ROOT DOMAIN"
# lines. Its output is the list, so what it says goes to the error output.
sbx_served_sites() {
    local site name conf domain
    while read -r site; do
        [[ -n "${site}" ]] || continue
        name="$(basename "${site}")"
        conf="${APACHE_DIR}/sites-enabled/${name}.conf"
        [[ -f "${site}/config/Globalvars_site.php" && -f "${conf}" ]] || continue
        domain="$(grep -m1 -oE '^[[:space:]]*ServerName[[:space:]]+\S+' "${conf}" | awk '{print $2}')"
        [[ "${domain}" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$ ]] || continue
        if [[ ! -d "/var/lib/joinery/sites/${name}" ]]; then
            say "the site ${name} has no folder of root's (/var/lib/joinery/sites/${name}) and is not asked for its proof" >&2
            continue
        fi
        printf '%s %s\n' "${site}" "${domain}"
    done < <(sbx_sites)
}

# Before PHP is restarted for a change: which sites do not answer their proof
# page even now? A site that is broken for a reason of its own (its database
# down, a fatal error) cannot prove anything afterwards either, and must not
# take the change off every other site on the machine. Each is asked once;
# the silent ones are named, kept in SBX_SILENT and not asked after the
# restart. Asked only on a run that is about to restart PHP.
SBX_SILENT=" "
SBX_ASKED=0
sbx_note_silent_sites() {
    local site domain name
    [[ "${SBX_ASKED}" == 0 ]] || return 0
    SBX_ASKED=1
    if [[ "${RUN_SYSTEM}" != 1 ]]; then
        name="$(sbx_fixture silent)" || return 0
        SBX_SILENT=" ${name} "
        say "the site ${name} does not answer its proof page as it is, so it is not asked to prove this change"
        return 0
    fi
    while read -r site domain; do
        [[ -n "${site}" ]] || continue
        name="$(basename "${site}")"
        # Three tries, a second apart: PHP may have been reloaded a moment
        # ago by an earlier section of this run.
        if ! sbx_site_proves "${site}" "${domain}" && { sleep 1; ! sbx_site_proves "${site}" "${domain}"; } \
            && { sleep 1; ! sbx_site_proves "${site}" "${domain}"; }; then
            SBX_SILENT+="${name} "
            say "the site ${name} does not answer its proof page as it is, so it is not asked to prove this change"
        fi
    done < <(sbx_served_sites)
}

# After a proof: keep the names that were not asked, so a later run asks them.
sbx_keep_silent() {  # FILE
    local names
    names="$(tr ' ' '\n' <<< "${SBX_SILENT}" | sed '/^$/d')"
    if [[ -z "${names}" ]]; then
        rm -f -- "${1:?}"
    else
        mkdir -p "$(dirname "$1")"
        printf '%s\n' "${names}" > "$1"
    fi
}

# On a run that changed nothing: each site that was silent when the change
# was made is asked once, with no restart. One that now proves itself leaves
# the list. One that answers and does not prove it fails this (SBX_PROOF_WHY
# set), and the caller takes the change back as after any failed proof. One
# still silent stays listed and is said.
sbx_recheck_silent() {  # FILE WHAT LINE...
    local file="$1" what="$2" name site domain found left="" answer
    shift 2
    [[ -s "${file}" ]] || return 0
    while read -r name; do
        [[ "${name}" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$ ]] || continue
        if [[ "${RUN_SYSTEM}" != 1 ]]; then
            answer="$(sbx_fixture later)" || answer="silent"
        else
            found=0
            while read -r site domain; do
                [[ "$(basename "${site}")" == "${name}" ]] || continue
                found=1
                if sbx_site_proves "${site}" "${domain}" "$@"; then
                    answer="ok"
                elif [[ "${SBX_ANSWERED}" == 1 ]]; then
                    answer="failed"
                else
                    answer="silent"
                fi
            done < <(sbx_served_sites)
            # A site no longer served here has nothing left to prove.
            [[ "${found}" == 1 ]] || continue
        fi
        case "${answer}" in
            ok)     say "the site ${name}, silent when the change was made, now proves ${what}" ;;
            failed) SBX_PROOF_WHY="the site ${name}, silent when the change was made, answers now and did not prove ${what}${SBX_PROOF_SAID:+ (${SBX_PROOF_SAID% })}"
                    return 1 ;;
            *)      left+="${name} "
                    say "the site ${name} still does not answer its proof page; it has not proved ${what}" ;;
        esac
    done < "${file}"
    SBX_SILENT=" ${left}"
    sbx_keep_silent "${file}"
    SBX_SILENT=" "
    return 0
}

# Every site Apache serves here proves itself, within SBX_PROOF_SECONDS in
# all: its answer holds each LINE given. Sets SBX_PROOF_WHY when one does not.
# A site that did not answer before the change is not asked.
sbx_prove() {  # WHAT LINE...
    local site name domain deadline line served what="$1"
    shift
    SBX_PROOF_WHY=""
    if [[ "${RUN_SYSTEM}" != 1 ]]; then
        if [[ "${what}" == "that sealing works" ]]; then
            [[ "$(sbx_fixture seal)" == "failed" ]] && { SBX_PROOF_WHY="the fixture says sealing failed"; return 1; }
            return 0
        fi
        [[ "$(sbx_fixture proof)" == "failed" ]] && { SBX_PROOF_WHY="the fixture says the proof failed"; return 1; }
        return 0
    fi
    deadline=$(( $(date +%s) + SBX_PROOF_SECONDS ))
    mapfile -t served < <(sbx_served_sites)
    for line in "${served[@]}"; do
        site="${line%% *}"; domain="${line#* }"
        [[ -n "${site}" ]] || continue
        name="$(basename "${site}")"
        [[ "${SBX_SILENT}" != *" ${name} "* ]] || continue
        SBX_PROOF_SAID=""
        until sbx_site_proves "${site}" "${domain}" "$@"; do
            if (( $(date +%s) >= deadline )); then
                SBX_PROOF_WHY="the site ${name} did not prove ${what}${SBX_PROOF_SAID:+ (${SBX_PROOF_SAID% })}"
                return 1
            fi
            sleep 1
        done
    done
    return 0
}

# The release this script belongs to, for the failed mark.
sbx_release() {
    local v=""
    [[ -f "${SITE_ROOT}/public_html/VERSION" ]] && v="$(head -n 1 "${SITE_ROOT}/public_html/VERSION" | tr -cd '0-9.')"
    printf '%s' "${v:-unknown}"
}

# Does a remembered failure hold the fence off? Yes while it names this
# release or a newer one; an older one's mark is cleared and the fence tried
# again, since the release may carry the fix.
sbx_failure_holds() {  # MARK_FILE WHAT
    local marked now mark="$1"
    [[ -f "${mark}" ]] || return 1
    marked="$(head -n 1 "${mark}" | tr -cd '0-9.a-z')"
    now="$(sbx_release)"
    # A mark that names no version (written from a tree with no VERSION) is
    # older than any release.
    if [[ "${now}" =~ ^[0-9.]+$ ]] && { [[ ! "${marked}" =~ ^[0-9.]+$ ]] \
        || [[ "${marked}" != "${now}" && "$(printf '%s\n%s\n' "${marked}" "${now}" | sort -V | tail -n 1)" == "${now}" ]]; }; then
        rm -f -- "${mark:?}"
        say "$2 failed its proof on release ${marked}; this is ${now}, so it is tried again"
        return 1
    fi
    return 0
}

# Which condition keeps the fence from being written, or nothing.
sbx_condition_failing() {
    local out uid site sites
    # Read from the trees, not asked: a site on a release from before the
    # fence has no proof page, still reaches root through sudo and starts the
    # jail in a way the fence refuses. One PHP service serves every site, so
    # one such site holds the fence off them all.
    mapfile -t sites < <(sbx_config_sites)
    for site in "${sites[@]}"; do
        if [[ ! -f "${FS_ROOT}${site}/public_html/includes/php_sandbox_proof_route.php" ]]; then
            printf 'the site %s has no proof page (a release from before the fence, or a tree missing a file)' "$(basename "${site}")"
            return 0
        fi
    done
    if [[ "${RUN_SYSTEM}" != 1 ]]; then
        [[ "$(sbx_fixture sudo)" == "rules" ]] && { printf 'sudo still lets the web user run something'; return 0; }
        [[ "$(sbx_fixture jail)" == "silent" ]] && { printf "the jail launcher daemon does not answer"; return 0; }
        return 0
    fi
    # Asked of sudo itself, not read from file text: an include, a group or
    # an alias gives a right no file names plainly.
    if command -v sudo >/dev/null 2>&1; then
        out="$(LC_ALL=C sudo -n -l -U "${SBX_WEB_USER}" 2>&1)"
        if ! grep -q 'is not allowed to run sudo' <<< "${out}"; then
            printf 'sudo still lets the web user run something (sudo -l -U %s)' "${SBX_WEB_USER}"
            return 0
        fi
    fi
    if [[ -e "${SBX_JAIL}" ]]; then
        uid=""
        if command -v setpriv >/dev/null 2>&1; then
            uid="$(setpriv --reuid="${SBX_WEB_USER}" --regid="${SBX_WEB_USER}" --clear-groups --no-new-privs \
                "${SBX_JAIL}" --timeout=5 -- /usr/bin/id -u 2>/dev/null </dev/null | grep -v '^[[:space:]]*$' | tail -n 1)" || true
        fi
        if [[ ! "${uid}" =~ ^[0-9]+$ || "${uid}" == 0 || "${uid}" == "$(id -u "${SBX_WEB_USER}")" ]]; then
            printf "the jail launcher daemon does not run a command for a caller that may not gain privileges"
            return 0
        fi
    fi
    return 0
}

php_sandbox() {
    local want=1 why v changed any_changed=0 failing tmp roots site path was_fenced=0 dropin_dir unproven=0 versions
    [[ "${IN_CONTAINER}" == 0 && "${MACHINE}" == 0 ]] || return 0
    # A fixture says so when it wants this section (JOINERY_HOUSEKEEPING_SANDBOX).
    if [[ "${RUN_SYSTEM}" == 1 ]]; then
        [[ "${HAVE_SYSTEMD}" == 1 ]] || return 0
    else
        [[ -n "${JOINERY_HOUSEKEEPING_SANDBOX:-}" ]] || return 0
    fi
    sbx_sweep_gone
    [[ -n "$(sbx_versions)" ]] || return 0
    id -u "${SBX_WEB_USER}" >/dev/null 2>&1 || return 0

    if [[ -e "${SBX_OFF}" ]]; then
        want=0; why="${SBX_OFF#"${FS_ROOT}"} is there"
    fi
    if [[ "${want}" == 0 ]]; then
        if sbx_remove; then
            say "the PHP fence was removed: ${why}"
        fi
        sbx_why "${why}"
        return 0
    fi

    if sbx_failure_holds "${SBX_FAILED}" "the PHP fence"; then
        say "no PHP fence: it failed its proof on this release ($(sed -n '2p' "${SBX_FAILED}")); a new release tries again"
        sbx_why "it failed its proof on release $(head -n 1 "${SBX_FAILED}" | tr -cd '0-9.a-z'): $(sed -n '2p' "${SBX_FAILED}")"
        return 0
    fi

    # The jail's daemon grants reads under these and nowhere else; the same
    # sites as the fence's, so both follow a new site together.
    tmp="$(mktemp)"
    { sbx_sites; printf '/usr\n'; } > "${tmp}"
    if install_file "${SBX_ROOTS}" "${tmp}"; then
        say "wrote ${SBX_ROOTS#"${FS_ROOT}"}: where the jail's daemon may be granted reads"
    fi
    rm -f "${tmp}"

    for path in ${SBX_SUDO_FILES}; do
        if [[ -e "${FS_ROOT}/etc/sudoers.d/${path}" ]]; then
            rm -f -- "${FS_ROOT}/etc/sudoers.d/${path:?}"
            say "removed /etc/sudoers.d/${path}: the web user reaches root through the request queue only"
        fi
    done

    sbx_fenced && was_fenced=1
    failing="$(sbx_condition_failing)"
    if [[ -n "${failing}" ]]; then
        if [[ "${was_fenced}" == 1 ]]; then
            warn "the PHP fence stays, though ${failing}"
        else
            say "no PHP fence: ${failing}"
            sbx_why "${failing}"
            return 0
        fi
    fi

    # PHP's own log, in a folder the web user owns: a master that is not root
    # cannot open root's /var/log/php<ver>-fpm.log.
    mkdir -p "${FS_ROOT}${SBX_LOG_DIR}" "${FS_ROOT}${SBX_CLI_DIR}"
    if [[ "${RUN_SYSTEM}" == 1 ]]; then
        chown "${SBX_WEB_USER}":adm "${SBX_LOG_DIR}" && chmod 750 "${SBX_LOG_DIR}"
    fi
    tmp="$(mktemp)"
    printf '; Written by host_housekeeping.sh (Joinery) - edits here do not survive.\n; A command-line PHP that a page starts inherits the fence, under which the regex compiler cannot run.\npcre.jit=0\n' > "${tmp}"
    install_file "${FS_ROOT}${SBX_CLI_DIR}/joinery-sandbox.ini" "${tmp}" || true
    {
        printf '# Written by host_housekeeping.sh (Joinery) - edits here do not survive.\n'
        printf '%s/*.log {\n\tsu %s adm\n\tcreate 640 %s adm\n\trotate 12\n\tweekly\n\tmissingok\n\tnotifempty\n\tcompress\n\tdelaycompress\n\tsharedscripts\n\tpostrotate\n' \
            "${SBX_LOG_DIR}" "${SBX_WEB_USER}" "${SBX_WEB_USER}"
        while read -r v; do
            printf '\t\tif [ -x /usr/lib/php/php%s-fpm-reopenlogs ]; then /usr/lib/php/php%s-fpm-reopenlogs; fi\n' "${v}" "${v}"
        done < <(sbx_versions)
        printf '\tendscript\n}\n'
    } > "${tmp}"
    install_file "${SBX_ROTATE}" "${tmp}" || true

    # A run killed between the restart and the end of its proof left this.
    [[ -e "${SBX_PROVING}" ]] && unproven=1
    mapfile -t versions < <(sbx_versions)
    for v in "${versions[@]}"; do
        changed=0
        printf '; Written by host_housekeeping.sh (Joinery) - edits here do not survive.\n; The regex compiler cannot run under the PHP fence.\npcre.jit = 0\n' > "${tmp}"
        install_file "${FS_ROOT}/etc/php/${v}/fpm/conf.d/${SBX_INI_FILE}" "${tmp}" && changed=1
        cat > "${tmp}" <<EOF
; Written by host_housekeeping.sh (Joinery) - edits here do not survive.
; Under the PHP fence: the master's own log where the web user can write it,
; and a settings folder for a command-line PHP a page starts.
[global]
error_log = ${SBX_LOG_DIR}/php${v}-fpm.log

[www]
env[PHP_INI_SCAN_DIR] = ":${SBX_CLI_DIR}"
EOF
        install_file "${FS_ROOT}/etc/php/${v}/fpm/pool.d/${SBX_POOL_FILE}" "${tmp}" && changed=1
        sbx_dropin_text "${v}" > "${tmp}"
        dropin_dir="${FS_ROOT}/etc/systemd/system/php${v}-fpm.service.d"
        install_file "${dropin_dir}/${SBX_DROPIN}" "${tmp}" && changed=1
        if [[ "${changed}" == 1 || "${unproven}" == 1 ]]; then
            any_changed=1
            sbx_note_silent_sites
            mkdir -p "$(dirname "${SBX_PROVING}")" && : > "${SBX_PROVING}"
            [[ "${RUN_SYSTEM}" == 1 ]] && systemctl daemon-reload >/dev/null 2>&1
            if ! sbx_restart "${v}"; then
                SBX_PROOF_WHY="php${v}-fpm did not start inside the fence"
                any_changed=2
                break
            fi
        fi
    done
    rm -f "${tmp}"

    if [[ "${any_changed}" == 0 ]]; then
        if sbx_recheck_silent "${SBX_SILENT_FILE}" "it can write its folders" 'fenced=1' 'proof=ok'; then
            sbx_why
            return 0
        fi
    elif [[ "${any_changed}" == 1 ]] && sbx_prove "it can write its folders" 'fenced=1' 'proof=ok'; then
        rm -f -- "${SBX_PROVING:?}"
        sbx_keep_silent "${SBX_SILENT_FILE}"
        say "PHP runs inside its fence: the service was restarted and every site asked proved it can write its folders"
        sbx_why
        return 0
    fi
    # Taken back whole, and remembered: without the mark every later run
    # would fence, fail and stop PHP for the length of the proof again.
    sbx_remove || true
    mkdir -p "$(dirname "${SBX_FAILED}")"
    printf '%s\n%s\n' "$(sbx_release)" "${SBX_PROOF_WHY}" > "${SBX_FAILED}"
    warn "the PHP fence was taken back: ${SBX_PROOF_WHY}. No fence is written again on this release (${SBX_FAILED#"${FS_ROOT}"})"
    sbx_why "it failed its proof on release $(sbx_release): ${SBX_PROOF_WHY}"
    FAILED=1
}
php_sandbox

section_mark "13. PHP binds system libraries only at start-up"
# --- 13. PHP binds system libraries only at start-up --------------------------
# Post-quantum sealing calls OpenSSL directly (FFI), so web PHP ran with
# ffi.enable = On, under which any page may bind any function of any library
# on the machine. Here web PHP runs with ffi.enable = preload instead: only
# code loaded when PHP starts may bind. That code is one class, a copy root
# keeps of the newest release's includes/MlKem768.php under another name,
# outside every site's tree; the tree's class hands its work to it.
#
# Written as one settings file per PHP-FPM version, read after php.ini (whose
# ffi.enable = On section 4 keeps, and which is what a machine falls back to
# when this file is gone). After a change PHP is restarted and every site
# proves that sealing works; one that does not and the file is removed, PHP
# restarted, and a mark left for the release, as section 12 does.
#
# Not in a container (its PHP is the supervisor's, and its settings its
# image's), and only from a class file of root's in a tree that is root's
# (ffi_source): where every tree is an account's there is nothing to copy, and
# pages go on binding. /etc/joinery/php-sandbox.off keeps it off as well.
FFI_DIR="/usr/local/lib/joinery/ffi"
FFI_COPY_NAME="JoineryMlKemBound.php"
FFI_PRELOAD_NAME="preload.php"
FFI_INI_FILE="99-joinery-ffi.ini"
FFI_FAILED="${FS_ROOT}/var/lib/joinery/php-ffi-preload.failed"
FFI_PROVING="${FS_ROOT}/var/lib/joinery/php-ffi-preload.proving"
FFI_SILENT_FILE="${FS_ROOT}/var/lib/joinery/php-ffi-preload.silent"
# Why pages here may still bind libraries, in one line, for the host report.
FFI_WHY="${FS_ROOT}/var/lib/joinery/php-ffi-preload.why"

ffi_why() {  # [REASON]
    if [[ -z "${1:-}" ]]; then
        rm -f -- "${FFI_WHY:?}"
    elif [[ "$(cat "${FFI_WHY}" 2>/dev/null)" != "$1" ]]; then
        mkdir -p "$(dirname "${FFI_WHY}")"
        printf '%s\n' "$1" > "${FFI_WHY}"
    fi
}

# The newest release's sealing class among the sites here, root's own file.
ffi_source() {
    local site f v best="" best_v=""
    while read -r site; do
        f="${FS_ROOT}${site}/public_html/includes/MlKem768.php"
        [[ -f "${f}" && ! -L "${f}" ]] || continue
        if [[ "${RUN_SYSTEM}" == 1 ]]; then
            # Root's file in a tree that is root's by its owner record: a
            # folder on the way that is someone else's could swap the file
            # between this look and the copy.
            [[ "$(stat -c '%u' "${f}" 2>/dev/null)" == 0 ]] || continue
            # With no way to read the owner record there is no source.
            declare -F joinery_tree_owner_record >/dev/null || continue
            [[ "$(joinery_tree_owner_record "${site}" 2>/dev/null)" == root ]] || continue
        fi
        grep -q '^class MlKem768 {$' "${f}" && grep -q "BOUND_CLASS = 'JoineryMlKemBound'" "${f}" || continue
        v="$(head -n 1 "${FS_ROOT}${site}/public_html/VERSION" 2>/dev/null | tr -cd '0-9.')"
        if [[ -z "${best}" || "$(printf '%s\n%s\n' "${best_v:-0}" "${v:-0}" | sort -V | tail -n 1)" != "${best_v:-0}" ]]; then
            best="${f}"; best_v="${v}"
        fi
    done < <(sbx_sites)
    [[ -n "${best}" ]] && printf '%s' "${best}"
}

# Remove the settings files; a restart of each service that had one. The copy
# stays: nothing loads it without the settings.
ffi_remove() {
    local v f removed=1
    while read -r v; do
        f="${FS_ROOT}/etc/php/${v}/fpm/conf.d/${FFI_INI_FILE}"
        [[ -e "${f}" ]] || continue
        rm -f -- "${f:?}"
        removed=0
        sbx_restart "${v}" || warn "php${v}-fpm did not come back after its start-up binding was removed"
    done < <(sbx_versions)
    rm -f -- "${FFI_PROVING:?}" "${FFI_SILENT_FILE:?}"
    return "${removed}"
}

php_ffi_preload() {
    local src tmp v changed=0 copy_changed=0 why="" site sites versions unproven=0 was_on=0 old_copy_bad=0
    [[ "${IN_CONTAINER}" == 0 && "${MACHINE}" == 0 ]] || return 0
    if [[ "${RUN_SYSTEM}" == 1 ]]; then
        [[ "${HAVE_SYSTEMD}" == 1 ]] || return 0
    else
        [[ -n "${JOINERY_HOUSEKEEPING_SANDBOX:-}" ]] || return 0
    fi
    [[ -n "$(sbx_versions)" ]] || return 0

    if [[ -e "${SBX_OFF}" ]]; then
        why="${SBX_OFF#"${FS_ROOT}"} is there"
    fi
    if [[ -n "${why}" ]]; then
        if ffi_remove; then
            say "PHP's start-up binding was removed: ${why}"
        fi
        ffi_why "${why}"
        return 0
    fi
    if sbx_failure_holds "${FFI_FAILED}" "PHP's start-up binding"; then
        say "PHP binds libraries from any page: the start-up binding failed its proof on this release ($(sed -n '2p' "${FFI_FAILED}"))"
        ffi_why "it failed its proof on release $(head -n 1 "${FFI_FAILED}" | tr -cd '0-9.a-z'): $(sed -n '2p' "${FFI_FAILED}")"
        return 0
    fi

    # Every site here must hand its sealing to the start-up class, not only
    # the newest: a site whose class does not would lose sealing outright,
    # since its own class may not bind once only start-up code may.
    mapfile -t sites < <(sbx_config_sites)
    for site in "${sites[@]}"; do
        if ! grep -qs "BOUND_CLASS = 'JoineryMlKemBound'" "${FS_ROOT}${site}/public_html/includes/MlKem768.php"; then
            why="the site $(basename "${site}") has a sealing class that does not hand off to the start-up class (an older release, or a tree missing a file)"
            ffi_remove && say "PHP's start-up binding was removed: ${why}"
            ffi_why "${why}"
            return 0
        fi
    done

    if [[ "${RUN_SYSTEM}" == 1 && -f "${SCRIPT_DIR}/_tree_trust.sh" ]]; then
        # shellcheck source=_tree_trust.sh
        . "${SCRIPT_DIR}/_tree_trust.sh"
    fi
    src="$(ffi_source)" || true
    if [[ -z "${src}" ]]; then
        # No release here carries the hand-off yet: On stays, as before.
        why="no site here has a sealing class of root's that hands off to the start-up class"
        ffi_remove && say "PHP's start-up binding was removed: ${why}"
        ffi_why "${why}"
        return 0
    fi

    # Was binding on already, and is the copy it loads missing or broken?
    # Sealing has then been unavailable since PHP last started, which the
    # repair below must say out loud.
    while read -r v; do
        [[ -f "${FS_ROOT}/etc/php/${v}/fpm/conf.d/${FFI_INI_FILE}" ]] && was_on=1
    done < <(sbx_versions)
    if [[ "${was_on}" == 1 ]] && ! php -l "${FS_ROOT}${FFI_DIR}/${FFI_COPY_NAME}" >/dev/null 2>&1; then
        old_copy_bad=1
    fi

    # The copy: the class under its other name, checked, then moved into place
    # whole. PHP loads it at start, so a half-written file must never be seen.
    mkdir -p "${FS_ROOT}${FFI_DIR}"
    tmp="$(mktemp "${FS_ROOT}${FFI_DIR}/.copy.XXXXXX")"
    sed 's/^class MlKem768 {$/class JoineryMlKemBound {/' "${src}" > "${tmp}"
    if ! grep -q '^class JoineryMlKemBound {$' "${tmp}" || ! php -l "${tmp}" >/dev/null 2>&1; then
        rm -f -- "${tmp:?}"
        warn "PHP's start-up binding: the copy of ${src#"${FS_ROOT}"} does not parse; the one in place stays"
        return 0
    fi
    if ! cmp -s "${tmp}" "${FS_ROOT}${FFI_DIR}/${FFI_COPY_NAME}"; then
        chmod 644 "${tmp}"
        mv -fT "${tmp}" "${FS_ROOT}${FFI_DIR}/${FFI_COPY_NAME}"
        copy_changed=1
        if [[ "${old_copy_bad}" == 1 ]]; then
            warn "the class PHP binds libraries through at start-up was missing or broken and has been put back; sealing was unavailable on every site here since PHP last started"
        fi
    else
        rm -f -- "${tmp:?}"
    fi
    tmp="$(mktemp)"
    cat > "${tmp}" <<EOF
<?php
// Written by host_housekeeping.sh (Joinery) - edits here do not survive.
// Loaded once when PHP-FPM starts (opcache.preload). A copy that is missing
// or broken is skipped: PHP starts, and sealing says it is unavailable.
\$f = '${FFI_DIR}/${FFI_COPY_NAME}';
if (is_file(\$f) && extension_loaded('ffi')) {
    try {
        require \$f;
    } catch (Throwable \$e) {
        error_log('joinery start-up binding skipped: ' . \$e->getMessage());
    }
}
EOF
    install_file "${FS_ROOT}${FFI_DIR}/${FFI_PRELOAD_NAME}" "${tmp}" && copy_changed=1
    printf '; Written by host_housekeeping.sh (Joinery) - edits here do not survive.\n; Only code loaded when PHP starts may bind a system library (section 13).\nffi.enable=preload\nopcache.preload=%s/%s\nopcache.preload_user=%s\n' \
        "${FFI_DIR}" "${FFI_PRELOAD_NAME}" "${SBX_WEB_USER}" > "${tmp}"
    [[ -e "${FFI_PROVING}" ]] && unproven=1
    mapfile -t versions < <(sbx_versions)
    for v in "${versions[@]}"; do
        if install_file "${FS_ROOT}/etc/php/${v}/fpm/conf.d/${FFI_INI_FILE}" "${tmp}" || [[ "${copy_changed}" == 1 || "${unproven}" == 1 ]]; then
            changed=1
            sbx_note_silent_sites
            mkdir -p "$(dirname "${FFI_PROVING}")" && : > "${FFI_PROVING}"
            if ! sbx_restart "${v}"; then
                SBX_PROOF_WHY="php${v}-fpm did not start with the start-up binding"
                changed=2
                break
            fi
        fi
    done
    rm -f "${tmp}"

    if [[ "${changed}" == 0 ]]; then
        if sbx_recheck_silent "${FFI_SILENT_FILE}" "that sealing works" 'bound=1' 'sealing=ok'; then
            ffi_why
            return 0
        fi
    elif [[ "${changed}" == 1 ]] && sbx_prove "that sealing works" 'bound=1' 'sealing=ok'; then
        rm -f -- "${FFI_PROVING:?}"
        sbx_keep_silent "${FFI_SILENT_FILE}"
        say "PHP binds system libraries only at start-up: the service was restarted and every site asked proved that sealing works"
        ffi_why
        return 0
    fi
    ffi_remove || true
    mkdir -p "$(dirname "${FFI_FAILED}")"
    printf '%s\n%s\n' "$(sbx_release)" "${SBX_PROOF_WHY}" > "${FFI_FAILED}"
    warn "PHP's start-up binding was taken back: ${SBX_PROOF_WHY}. It is not written again on this release (${FFI_FAILED#"${FS_ROOT}"})"
    ffi_why "it failed its proof on release $(sbx_release): ${SBX_PROOF_WHY}"
    FAILED=1
}
php_ffi_preload

section_mark "14. PostgreSQL runs inside a fence"

# --- 14. PostgreSQL runs inside a fence --------------------------------------
# specs/php_service_sandbox.md D9. The database already runs as its own user,
# listens on loopback and holds no shell; this takes the rest of the machine
# away from it: a read-only disk but for its data folder, its socket folder
# and its log folder, a temp folder of its own, no /home, no devices, no
# memory that is both writable and executable.
#
# That last one stops the query compiler, which then fails a query outright
# where the planner chose to compile it. So the same step writes, per cluster,
# conf.d/joinery-jit.conf: jit off, and a compiler library that does not
# exist, so a session that turns jit back on runs uncompiled with no error.
#
# One settings file PER CLUSTER this section has named,
# postgresql@VER-NAME.service.d/joinery-sandbox.conf, with that cluster's own
# folders. Never one for postgresql@.service: that would land on a cluster
# made later (pg_createcluster, an OS upgrade's pg_upgradecluster) before any
# run had given it a data folder to write or turned its compiler off, and it
# would not start. A cluster not yet seen is simply unfenced until a run
# fences and proves it.
#
# Only a running cluster whose own files change is restarted, once; it must
# then answer: a CHECKPOINT (it can write its data folder) and jit off. One
# that does not: every file is removed, the fenced clusters restarted, the
# run fails, and a mark holds the fence off for this release, as for PHP.
# A stopped cluster gets no new file: it is fenced by the first run that
# finds it running, so every fence is a proven one.
#
#   /etc/joinery/postgresql-sandbox.off   no fence here, and any is removed
PGS_UNITS="${FS_ROOT}/etc/systemd/system"
PGS_DROPIN_NAME="joinery-sandbox.conf"
PGS_JIT_NAME="joinery-jit.conf"
PGS_OFF="${FS_ROOT}/etc/joinery/postgresql-sandbox.off"
PGS_FAILED="${FS_ROOT}/var/lib/joinery/postgresql-sandbox.failed"
PGS_PROVING="${FS_ROOT}/var/lib/joinery/postgresql-sandbox.proving"
# Why a cluster here is not fenced, in one line, for the host report.
PGS_WHY_FILE="${FS_ROOT}/var/lib/joinery/postgresql-sandbox.why"
PGS_PROOF_SECONDS=30

pgs_why() {  # [REASON]
    if [[ -z "${1:-}" ]]; then
        rm -f -- "${PGS_WHY_FILE:?}"
    elif [[ "$(cat "${PGS_WHY_FILE}" 2>/dev/null)" != "$1" ]]; then
        mkdir -p "$(dirname "${PGS_WHY_FILE}")"
        printf '%s\n' "$1" > "${PGS_WHY_FILE}"
    fi
}

# Every cluster here this section can name: "VERSION NAME CONFDIR", one a line.
pgs_clusters() {
    local conf ver name
    for conf in "${FS_ROOT}"/etc/postgresql/*/*/postgresql.conf; do
        [[ -f "${conf}" && ! -L "${conf}" ]] || continue
        name="$(basename "$(dirname "${conf}")")"
        ver="$(basename "$(dirname "$(dirname "${conf}")")")"
        [[ "${ver}" =~ ^[0-9]{1,2}(\.[0-9]{1,2})?$ && "${name}" =~ ^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$ ]] || continue
        printf '%s %s %s\n' "${ver}" "${name}" "$(dirname "${conf}")"
    done
}

# One setting's last value in a cluster's postgresql.conf.
pgs_setting() {  # CONFDIR NAME
    sed -nE "s/^[[:space:]]*$2[[:space:]]*=[[:space:]]*'?([^'#[:space:]]*)'?.*/\1/p" "$1/postgresql.conf" 2>/dev/null | tail -n 1
}

# A cluster's port and data folder as PostgreSQL's own tools resolve them
# (included files too): "PORT DATADIR". A fixture reads the settings file.
pgs_facts() {  # VERSION NAME CONFDIR
    local port data
    if [[ "${RUN_SYSTEM}" == 1 ]] && command -v pg_lsclusters >/dev/null 2>&1; then
        read -r port data < <(pg_lsclusters -h 2>/dev/null | awk -v v="$1" -v n="$2" '$1 == v && $2 == n { print $3, $6 }')
    else
        port="$(pgs_setting "$3" port)"
        data="$(pgs_setting "$3" data_directory)"
    fi
    [[ "${port}" =~ ^[0-9]{2,5}$ ]] || port=5432
    printf '%s %s\n' "${port}" "${data}"
}

# A folder the database may be given to write: a real folder that is the
# database user's own. The links that name these sit in a folder the database
# itself owns, so a link alone is not taken at its word.
pgs_own_folder() {  # PATH (without FS_ROOT)
    [[ "$1" =~ ^/[A-Za-z0-9/_.-]+$ && -d "${FS_ROOT}$1" && ! -L "${FS_ROOT}$1" ]] || return 1
    [[ "${RUN_SYSTEM}" != 1 ]] && return 0
    [[ "$(stat -c %U "$1" 2>/dev/null)" == postgres ]]
}

# The folders one cluster writes: its data folder, where a tablespace points
# (only a folder that holds a PG_* folder, as a real tablespace does) and a
# moved write-ahead log. One a line. Fails, printing the reason in their
# place, when the data folder cannot be read: without it the fence would stop
# the cluster starting.
pgs_write_paths() {  # VERSION NAME DATADIR
    local data="$3" link target
    if ! pgs_own_folder "${data}"; then
        printf 'the data folder of cluster %s/%s could not be read from its settings' "$1" "$2"
        return 1
    fi
    {
        printf '%s\n' "${data}"
        for link in "${FS_ROOT}${data}"/pg_tblspc/* "${FS_ROOT}${data}/pg_wal"; do
            [[ -L "${link}" ]] || continue
            target="$(readlink -f "${link}" 2>/dev/null)" || continue
            target="${target#"${FS_ROOT}"}"
            pgs_own_folder "${target}" || continue
            if [[ "$(basename "${link}")" != pg_wal ]]; then
                compgen -G "${FS_ROOT}${target}/PG_*" >/dev/null || continue
            fi
            printf '%s\n' "${target}"
        done
    } | sort -u
}

pgs_dropin_text() {  # paths on stdin
    local path
    printf '# Written by host_housekeeping.sh (Joinery) - edits here do not survive.\n'
    printf '# The fence around this PostgreSQL cluster. To take it off this machine:\n'
    printf '#   touch /etc/joinery/postgresql-sandbox.off\n'
    printf '[Service]\n'
    printf 'NoNewPrivileges=yes\nProtectSystem=strict\n'
    while read -r path; do
        [[ -n "${path}" ]] && printf 'ReadWritePaths=-%s\n' "${path}"
    done
    printf 'ReadWritePaths=-/run/postgresql\nReadWritePaths=-/var/log/postgresql\n'
    printf 'PrivateTmp=yes\nProtectHome=yes\nPrivateDevices=yes\nProtectProc=invisible\n'
    printf 'ProtectKernelTunables=yes\nProtectKernelModules=yes\nProtectKernelLogs=yes\nProtectControlGroups=yes\n'
    printf 'ProtectClock=yes\nProtectHostname=yes\n'
    printf 'RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6\nRestrictNamespaces=yes\nRestrictRealtime=yes\nRestrictSUIDSGID=yes\n'
    printf 'LockPersonality=yes\nSystemCallArchitectures=native\nMemoryDenyWriteExecute=yes\n'
}

# Whether one cluster is running now.
pgs_is_running() {  # VERSION NAME
    if [[ "${RUN_SYSTEM}" != 1 ]]; then
        [[ "$(sbx_fixture pg)" != "stopped" && "$(sbx_fixture pgdown)" != "$1-$2" ]]
        return
    fi
    systemctl is-active --quiet "postgresql@$1-$2"
}

# Restart each cluster of LIST ("VERSION NAME CONFDIR KIND" a line). The
# first that does not restart is named in PGS_WHY.
pgs_restart() {  # LIST
    local ver name dir kind rc=0
    while read -r ver name dir kind; do
        [[ -n "${ver}" ]] || continue
        if [[ "${RUN_SYSTEM}" != 1 ]]; then
            say "(fixture) postgresql@${ver}-${name} would be restarted"
            continue
        fi
        if ! systemctl restart "postgresql@${ver}-${name}" >/dev/null 2>&1; then
            [[ -n "${PGS_WHY}" ]] || PGS_WHY="cluster ${ver}/${name} did not restart"
            rc=1
        fi
    done <<< "$1"
    return "${rc}"
}

# Every cluster of LIST answers within PGS_PROOF_SECONDS. KIND says what is
# asked of it: "fenced" must write its data folder (a CHECKPOINT) and have
# the query compiler off; "bare", one whose fence was just removed, must
# only checkpoint.
pgs_prove() {  # LIST
    local ver name dir kind port data out deadline jit_now jit_lib
    PGS_WHY=""
    deadline=$(( $(date +%s) + PGS_PROOF_SECONDS ))
    while read -r ver name dir kind; do
        [[ -n "${ver}" ]] || continue
        if [[ "${RUN_SYSTEM}" != 1 ]]; then
            # The stand-in answers as the files say: the compiler is off only
            # where the compiler file is.
            if [[ "$(sbx_fixture pg)" == "silent" || "$(sbx_fixture pg)" == "broken" ]] || [[ "${kind}" == fenced && ! -f "${dir}/conf.d/${PGS_JIT_NAME}" ]]; then
                PGS_WHY="cluster ${ver}/${name} did not answer"
                return 1
            fi
            if [[ "${kind}" == fenced && "$(sbx_fixture pg)" == "jiton" ]]; then
                warn "PostgreSQL ${ver}/${name}: jit is not off inside the fence - a setting read after conf.d turns it on (ALTER SYSTEM, postgresql.auto.conf in the data folder?). The fence stays and nothing is compiled; remove the setting"
                FAILED=1
            fi
            continue
        fi
        read -r port data < <(pgs_facts "${ver}" "${name}" "${dir}")
        while :; do
            if [[ "${kind}" == fenced ]]; then
                # A cluster that checkpoints inside the fence has passed: the
                # fence did not stop it. The compiler's setting is looked at
                # and said, never a reason to take the fence back - a database
                # session can turn it on (ALTER SYSTEM, read after conf.d), and
                # would take the fence off with it. It runs nothing compiled
                # either way: jit_provider names a library that does not exist.
                if out="$(timeout 10 runuser -u postgres -- psql -X -q -v ON_ERROR_STOP=1 -p "${port}" -d postgres -Atc 'CHECKPOINT' -c 'SHOW jit' -c 'SHOW jit_provider' 2>/dev/null </dev/null)"; then
                    jit_now="$(tail -n 2 <<< "${out}" | head -n 1)"; jit_lib="$(tail -n 1 <<< "${out}")"
                    if [[ "${jit_now}" != "off" || "${jit_lib}" != "joinery_none" ]]; then
                        if [[ "${jit_lib}" == "joinery_none" ]]; then
                            warn "PostgreSQL ${ver}/${name}: jit is '${jit_now}' inside the fence - a setting read after conf.d turns it on (ALTER SYSTEM, postgresql.auto.conf in the data folder?). The fence stays and nothing is compiled (jit_provider is still joinery_none); remove the setting"
                        else
                            warn "PostgreSQL ${ver}/${name}: jit is '${jit_now}' and jit_provider is '${jit_lib}' inside the fence - settings read after conf.d changed them (ALTER SYSTEM, postgresql.auto.conf in the data folder?). The fence stays; a query PostgreSQL chooses to compile will fail inside it. Remove the settings"
                        fi
                        FAILED=1
                    fi
                    break
                fi
            else
                timeout 10 runuser -u postgres -- psql -X -q -p "${port}" -d postgres -Atc 'CHECKPOINT' >/dev/null 2>&1 </dev/null && break
            fi
            if [[ "$(date +%s)" -ge "${deadline}" ]]; then
                PGS_WHY="cluster ${ver}/${name} did not answer a checkpoint within ${PGS_PROOF_SECONDS} seconds"
                return 1
            fi
            sleep 1
        done
    done <<< "$1"
    return 0
}

# Remove one cluster's two files. 0 when something was removed.
pgs_remove_one() {  # VERSION NAME CONFDIR
    local removed=1 d="${PGS_UNITS}/postgresql@$1-$2.service.d"
    if [[ -e "${d}/${PGS_DROPIN_NAME}" ]]; then
        rm -f -- "${d:?}/${PGS_DROPIN_NAME:?}"
        rmdir "${d}" 2>/dev/null || true
        removed=0
    fi
    if [[ -e "$3/conf.d/${PGS_JIT_NAME}" ]]; then
        host_files_owner_remove "${3:?}/conf.d/${PGS_JIT_NAME:?}"
        removed=0
    fi
    return "${removed}"
}

# The running clusters that carry a settings file: what a removal restarts.
pgs_fenced_running() {
    local ver name dir
    while read -r ver name dir; do
        [[ -e "${PGS_UNITS}/postgresql@${ver}-${name}.service.d/${PGS_DROPIN_NAME}" || -e "${PGS_UNITS}/postgresql@.service.d/${PGS_DROPIN_NAME}" ]] || continue
        pgs_is_running "${ver}" "${name}" && printf '%s %s %s bare\n' "${ver}" "${name}" "${dir}"
    done < <(pgs_clusters)
}

# Take the fence off the machine: every cluster's settings file (a dropped
# cluster's too, and the one-for-all file an earlier build wrote) and compiler
# file, then restart LIST. 0 when something was removed.
pgs_remove() {  # LIST
    local ver name dir f removed=1
    for f in "${PGS_UNITS}"/postgresql@*.service.d/"${PGS_DROPIN_NAME}" "${PGS_UNITS}/postgresql@.service.d/${PGS_DROPIN_NAME}"; do
        [[ -e "${f}" ]] || continue
        rm -f -- "${f:?}"
        rmdir "$(dirname "${f}")" 2>/dev/null || true
        removed=0
    done
    while read -r ver name dir; do
        if [[ -e "${dir}/conf.d/${PGS_JIT_NAME}" ]]; then
            host_files_owner_remove "${dir:?}/conf.d/${PGS_JIT_NAME:?}"
            removed=0
        fi
    done < <(pgs_clusters)
    rm -f -- "${PGS_PROVING:?}"
    if [[ "${removed}" == 0 ]]; then
        [[ "${RUN_SYSTEM}" == 1 ]] && systemctl daemon-reload >/dev/null 2>&1
        pgs_restart "$1" || true
    fi
    return "${removed}"
}

# A backup or restore under way: a restart would kill it.
pgs_busy() {
    if [[ "${RUN_SYSTEM}" != 1 ]]; then
        [[ "$(sbx_fixture pg)" == "busy" ]]
        return
    fi
    pgrep -x 'pg_dump|pg_dumpall|pg_restore|pg_basebackup' >/dev/null 2>&1
}

postgresql_sandbox() {
    local why="" gone_jit ver name dir work paths port data any=0 f n=0 unfenced="" stale=0 unproven=0 restart="" differs has had tb down
    PGS_WHY=""
    if [[ "${RUN_SYSTEM}" != 1 ]]; then
        sbx_fixture pg >/dev/null || return 0
    else
        [[ "${IN_CONTAINER}" == 0 ]] || return 0
        command -v systemctl >/dev/null 2>&1 || return 0
    fi
    for f in "${FS_ROOT}"/etc/postgresql/*/*/postgresql.conf; do
        [[ -e "${f}" || -L "${f}" ]] && any=1
    done
    [[ "${any}" == 1 ]] || return 0

    if [[ -e "${PGS_OFF}" ]]; then
        why="${PGS_OFF#"${FS_ROOT}"} is there"
    fi
    if [[ -n "${why}" ]]; then
        if pgs_remove "$(pgs_fenced_running)"; then
            say "the PostgreSQL fence was removed: ${why}"
        fi
        pgs_why "${why}"
        return 0
    fi
    if sbx_failure_holds "${PGS_FAILED}" "the PostgreSQL fence"; then
        say "no PostgreSQL fence: it failed its proof on this release ($(sed -n '2p' "${PGS_FAILED}"))"
        pgs_why "it failed its proof on release $(head -n 1 "${PGS_FAILED}" | tr -cd '0-9.a-z'): $(sed -n '2p' "${PGS_FAILED}")"
        return 0
    fi

    # A cluster folder this section cannot name is left alone, and said: the
    # host report counts it as a cluster with no fence.
    for f in "${FS_ROOT}"/etc/postgresql/*/*/postgresql.conf; do
        [[ -e "${f}" || -L "${f}" ]] || continue
        name="$(basename "$(dirname "${f}")")"; ver="$(basename "$(dirname "$(dirname "${f}")")")"
        grep -qxF "${ver} ${name} $(dirname "${f}")" <<< "$(pgs_clusters)" \
            || unfenced="cluster folder ${ver//[^A-Za-z0-9._-]/_}/${name//[^A-Za-z0-9._-]/_} has a name or settings file this section cannot read"
    done

    # A run killed between its first file and the end of its proof left this:
    # every running cluster is then restarted and proven again.
    [[ -e "${PGS_PROVING}" ]] && unproven=1

    # What each cluster should have, built aside first, so whether anything
    # differs is known before a file is touched. The plan's lines:
    #   write VER NAME DIR N     running, fenceable, its files differ
    #   remove VER NAME DIR      cannot be fenced and carries files
    # and the restart list: the running clusters among those, or every
    # running cluster when a killed run left its mark.
    work="$(mktemp -d)"
    : > "${work}/plan"
    while read -r ver name dir; do
        n=$((n + 1))
        why=""
        has=0
        [[ -e "${PGS_UNITS}/postgresql@${ver}-${name}.service.d/${PGS_DROPIN_NAME}" ]] && has=1
        had="${has}"
        [[ -e "${dir}/conf.d/${PGS_JIT_NAME}" ]] && had=1
        grep -qE "^[[:space:]]*include_dir[[:space:]]*=[[:space:]]*'conf\.d'" "${dir}/postgresql.conf" 2>/dev/null \
            || why="cluster ${ver}/${name} does not read a conf.d folder, so its compiler cannot be turned off"
        if [[ -z "${why}" ]]; then
            read -r port data < <(pgs_facts "${ver}" "${name}" "${dir}")
            # On failure what it printed is the reason.
            paths="$(pgs_write_paths "${ver}" "${name}" "${data}")" || why="${paths}"
        fi
        if [[ -n "${why}" ]]; then
            unfenced="${why}"
            if [[ "${had}" == 1 ]]; then
                printf 'remove %s %s %s\n' "${ver}" "${name}" "${dir}" >> "${work}/plan"
                pgs_is_running "${ver}" "${name}" && restart+="${ver} ${name} ${dir} bare"$'\n'
            elif [[ "${unproven}" == 1 ]] && pgs_is_running "${ver}" "${name}"; then
                restart+="${ver} ${name} ${dir} bare"$'\n'
            fi
            continue
        fi
        pgs_dropin_text <<< "${paths}" > "${work}/${n}.dropin"
        printf "# Written by host_housekeeping.sh (Joinery) - edits here do not survive.\n# The query compiler cannot run under PostgreSQL's fence (no memory that is\n# both writable and executable). The second line makes it unavailable, so a\n# session that turns jit on runs its query uncompiled instead of failing.\njit = off\njit_provider = 'joinery_none'\n" > "${work}/${n}.jit"
        differs=0
        cmp -s "${work}/${n}.dropin" "${PGS_UNITS}/postgresql@${ver}-${name}.service.d/${PGS_DROPIN_NAME}" || differs=1
        cmp -s "${work}/${n}.jit" "${dir}/conf.d/${PGS_JIT_NAME}" || differs=1
        [[ -e "${PGS_UNITS}/postgresql@.service.d/${PGS_DROPIN_NAME}" ]] && differs=1
        if ! pgs_is_running "${ver}" "${name}"; then
            # A stopped cluster gets no new file and keeps any it has: it is
            # fenced by the first run that finds it running, so every fence
            # is a proven one. Its line never takes the place of another's.
            [[ "${differs}" == 1 && -z "${unfenced}" ]] && unfenced="cluster ${ver}/${name} is not running; it is fenced when a run finds it running"
            continue
        fi
        if [[ "${differs}" == 1 ]]; then
            printf 'write %s %s %s %s\n' "${ver}" "${name}" "${dir}" "${n}" >> "${work}/plan"
            restart+="${ver} ${name} ${dir} fenced"$'\n'
        elif [[ "${unproven}" == 1 ]]; then
            restart+="${ver} ${name} ${dir} fenced"$'\n'
        fi
    done < <(pgs_clusters)
    # A settings file whose cluster is gone. Removed; nothing runs under it.
    for f in "${PGS_UNITS}"/postgresql@?*.service.d/"${PGS_DROPIN_NAME}"; do
        [[ -e "${f}" ]] || continue
        name="$(basename "$(dirname "${f}")")"; name="${name#postgresql@}"; name="${name%.service.d}"
        grep -qE "^${name%%-*} ${name#*-} " <<< "$(pgs_clusters)" && continue
        rm -f -- "${f:?}"; rmdir "$(dirname "${f}")" 2>/dev/null || true
        stale=1
    done
    [[ "${stale}" == 1 && "${RUN_SYSTEM}" == 1 ]] && systemctl daemon-reload >/dev/null 2>&1
    # pg_dropcluster leaves a file it does not know: the compiler file would
    # sit there for a cluster made later under the same name.
    # These folders are the database user's: removed as that user.
    for gone_jit in "${FS_ROOT}"/etc/postgresql/*/*/conf.d/"${PGS_JIT_NAME}"; do
        [[ -e "${gone_jit}" && ! -e "$(dirname "$(dirname "${gone_jit}")")/postgresql.conf" ]] || continue
        host_files_owner_remove "${gone_jit:?}" || continue
        host_files_owner_rmdir "$(dirname "${gone_jit}")" && host_files_owner_rmdir "$(dirname "$(dirname "${gone_jit}")")" || true
    done
    pgs_why "${unfenced}"
    if [[ ! -s "${work}/plan" && -z "${restart}" ]]; then
        # The one-for-all file with no running cluster under it: just removed.
        if [[ -e "${PGS_UNITS}/postgresql@.service.d/${PGS_DROPIN_NAME}" ]] && [[ -z "$(pgs_fenced_running)" ]]; then
            rm -f -- "${PGS_UNITS:?}/postgresql@.service.d/${PGS_DROPIN_NAME:?}"
            rmdir "${PGS_UNITS}/postgresql@.service.d" 2>/dev/null || true
        fi
        rm -rf -- "${work:?}"
        return 0
    fi
    if [[ -n "${restart}" ]] && pgs_busy; then
        rm -rf -- "${work:?}"
        say "the PostgreSQL fence waits: a backup or restore is running, and the change restarts the database. The next run does it"
        [[ -n "${unfenced}" ]] || pgs_why "a change waits for a running backup or restore to finish"
        return 0
    fi

    # From here a killed run is found by the next: the mark comes first.
    mkdir -p "$(dirname "${PGS_PROVING}")"
    : > "${PGS_PROVING}"
    rm -f -- "${PGS_UNITS:?}/postgresql@.service.d/${PGS_DROPIN_NAME:?}"
    rmdir "${PGS_UNITS}/postgresql@.service.d" 2>/dev/null || true
    while read -r f ver name dir n; do
        if [[ "${f}" == remove ]]; then
            pgs_remove_one "${ver}" "${name}" "${dir}" && say "the PostgreSQL fence was removed from cluster ${ver}/${name}"
            continue
        fi
        # conf.d is the database user's folder: written as that user.
        if ! cmp -s "${work}/${n}.jit" "${dir}/conf.d/${PGS_JIT_NAME}" || [[ -L "${dir}/conf.d/${PGS_JIT_NAME}" ]]; then
            host_files_owner_write "${dir}/conf.d/${PGS_JIT_NAME}" < "${work}/${n}.jit" \
                || warn "PostgreSQL ${ver}/${name}: ${dir}/conf.d/${PGS_JIT_NAME} could not be written (a link in its place, or in conf.d's?)"
        fi
        install_file "${PGS_UNITS}/postgresql@${ver}-${name}.service.d/${PGS_DROPIN_NAME}" "${work}/${n}.dropin" || true
    done < "${work}/plan"
    rm -rf -- "${work:?}"
    [[ "${RUN_SYSTEM}" == 1 ]] && systemctl daemon-reload >/dev/null 2>&1

    if [[ -z "${restart}" ]]; then
        # Files removed from stopped clusters only: nothing to restart.
        rm -f -- "${PGS_PROVING:?}"
        return 0
    fi
    if pgs_restart "${restart}" && pgs_prove "${restart}"; then
        rm -f -- "${PGS_PROVING:?}"
        if grep -q ' fenced$' <<< "${restart}"; then
            say "PostgreSQL runs inside its fence: $(grep -c ' fenced$' <<< "${restart}") cluster(s) restarted and answered"
        fi
        return 0
    fi
    [[ -n "${PGS_WHY}" ]] || PGS_WHY="a cluster did not restart"
    why="${PGS_WHY}"
    # Everything fenced comes off; what is restarted is what was just
    # restarted (one of those may be down now) and every other running
    # cluster that carried a fence.
    tb="$(printf '%s\n%s\n' "$(sed -E 's/ (fenced|bare)$/ bare/' <<< "${restart}")" "$(pgs_fenced_running)" | sed '/^$/d' | sort -u)"
    pgs_remove "${tb}" || true
    # A cluster that does not run without the fence either was not stopped by
    # the fence (its own settings do not load, its disk is full). No mark is
    # left: a mark holds the fence off for a whole release, which would let
    # whoever can break the database's settings take its fence off with them.
    # A stopped cluster is fenced, and proven, by the first run that finds it
    # running.
    down=""
    while read -r ver name dir _; do
        [[ -n "${ver}" ]] || continue
        if [[ "${RUN_SYSTEM}" != 1 ]]; then
            [[ "$(sbx_fixture pg)" == "broken" ]] && down+="${ver}/${name} "
        elif ! pgs_is_running "${ver}" "${name}"; then
            down+="${ver}/${name} "
        fi
    done <<< "${tb}"
    if [[ -n "${down}" ]]; then
        warn "PostgreSQL cluster ${down% } does not start, with the fence or without it (${why}), so the fence is not the cause. Its fence is off while it is stopped and is written again by the first run that finds it running"
        pgs_why "cluster ${down% } does not start, with the fence or without it: ${why}"
        FAILED=1
        return 0
    fi
    mkdir -p "$(dirname "${PGS_FAILED}")"
    printf '%s\n%s\n' "$(sbx_release)" "${why}" > "${PGS_FAILED}"
    warn "the PostgreSQL fence was taken back: ${why}. It is not written again on this release (${PGS_FAILED#"${FS_ROOT}"})"
    pgs_why "it failed its proof on release $(sbx_release): ${why}"
    FAILED=1
}
postgresql_sandbox

section_mark ""

if [[ "${FAILED}" == 1 ]]; then
    exit 1
fi
exit 0
