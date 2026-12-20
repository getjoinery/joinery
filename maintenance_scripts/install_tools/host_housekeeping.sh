#!/usr/bin/env bash
#
# host_housekeeping.sh - keep the guard in front of this host correct: fail2ban
# configured and RUNNING, and Apache logging the real client, so that a ban
# lands on an attacker and never on a proxy.
#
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
SECTION_NAME=""
SECTION_T0="$(date +%s.%N)"
section_mark() {
    local now
    now="$(date +%s.%N)"
    if [[ -n "${SECTION_NAME}" ]]; then
        awk -v n="${SECTION_NAME}" -v a="${SECTION_T0}" -v b="${now}" \
            'BEGIN { d = b - a; if (d < 0) d = 0; printf "housekeeping: %s took %.1fs\n", n, d }'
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
    for _hook in JOINERY_HOUSEKEEPING_ROOT JOINERY_HOUSEKEEPING_NO_SYSTEMCTL; do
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
    cat "${src}" > "${dest}"
    chmod 644 "${dest}"
    return 0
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
                && ! printf '%s\n' "${appended}" | grep -qvE '^[[:space:]]*(\[[A-Za-z0-9_-]+\][[:space:]]*|(enabled|bantime|findtime|maxretry)[[:space:]]*=.*)$' \
                && ! printf '%s\n' "${appended}" | grep -oE '^\[[A-Za-z0-9_-]+\]' | grep -qvE '^\[(sshd|apache-auth|apache-badbots|apache-noscript|apache-overflows)\]$'; then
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
        if [[ "${F2B_CHANGED}" == 1 ]] || ! systemctl is-active --quiet fail2ban; then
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
    # tuned. A version whose fpm directory exists and holds no php.ini is one
    # somebody moved aside; one with no template to rebuild from is named.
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
        [[ "${php_ver}" =~ ^[0-9]+\.[0-9]+$ ]] || continue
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
            # A leftover directory of a PHP version no longer installed:
            # named, and not a failure of every converge. A reclaim of a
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
; site vhost's /fpm-status (Require local) by the agent's web_workers word,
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
    [[ "${php_ver}" =~ ^[0-9]+\.[0-9]+$ ]] || continue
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
    if [[ "${changed}" == 1 && "${RUN_SYSTEM}" == 1 ]]; then
        if [[ "${HAVE_SYSTEMD}" == 1 ]]; then
            systemctl reload "php${php_ver}-fpm" >/dev/null 2>&1 \
                || warn "php${php_ver}-fpm could not be reloaded - the status page answers at its next start"
        elif [[ -s "/run/php/php${php_ver}-fpm.pid" ]]; then
            # A site container: no systemd, the supervisor runs PHP-FPM.
            # USR2 is PHP-FPM's own graceful reload.
            kill -USR2 "$(cat "/run/php/php${php_ver}-fpm.pid")" 2>/dev/null \
                || warn "php${php_ver}-fpm could not be reloaded - the status page answers at its next start"
        fi
    fi
done
rm -f "${fpm_status_tmp}"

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
    if compgen -G "${FS_ROOT}/etc/php/*/fpm/pool.d" >/dev/null; then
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
    done < "${hba}"
    [[ "${method}" == "md5" || "${method}" == "scram-sha-256" ]] || method="scram-sha-256"

    if [[ "${IN_CONTAINER}" == 1 ]]; then
        if gw="$(pg_container_gateway)"; then
            printf '# joinery-local-only: the Docker host, through the site'"'"'s loopback-published port\n' >> "${kept}"
            printf 'host    all             all             %-23s %s\n' "${gw}/32" "${method}" >> "${kept}"
        else
            warn "PostgreSQL ${pg_ver}: no default route in ${FS_ROOT}/proc/net/route, so the Docker host is not admitted"
        fi
    fi

    if ! cmp -s "${kept}" "${hba}"; then
        [[ -e "${hba}.pre-local-only" ]] || cp -p "${hba}" "${hba}.pre-local-only"
        cat "${kept}" > "${hba}"
        say "PostgreSQL ${pg_ver}: pg_hba.conf answers only locally now ($removed network rule(s) removed); the original is ${hba}.pre-local-only"
        if [[ "${RUN_SYSTEM}" == 1 ]]; then
            if [[ "${HAVE_SYSTEMD}" == 1 ]]; then
                systemctl reload postgresql >/dev/null 2>&1 || warn "PostgreSQL could not be reloaded - the rules apply at its next start"
            else
                service postgresql reload >/dev/null 2>&1 || warn "PostgreSQL could not be reloaded - the rules apply at its next start"
            fi
        fi
    fi
    rm -f "${kept}"

    # listen_addresses: a container listens on its own interface, the way its
    # host reaches it. A pin this script wrote before it knew a Podman
    # container for one (1.19) left that container answering only itself
    # from its next PostgreSQL start; it is removed and PostgreSQL restarted
    # on the address postgresql.conf names.
    if [[ "${IN_CONTAINER}" == 1 && -f "${pg_dir}/conf.d/99-joinery-local-only.conf" ]] \
            && grep -qF "# Managed by host_housekeeping.sh" "${pg_dir}/conf.d/99-joinery-local-only.conf"; then
        rm -f "${pg_dir}/conf.d/99-joinery-local-only.conf"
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
                mkdir -p "${pg_dir}/conf.d"
                printf '# Managed by host_housekeeping.sh: PostgreSQL answers only locally.\n%s\n' "${want}" > "${dropin}"
                chmod 644 "${dropin}"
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
        write_sysctl_file "${NETWORK_SYSCTL_CONF}" "No spoofed source, redirect or source route accepted; SYN floods met with cookies." "${NETWORK_SETTINGS[@]}"
        align_ufw_sysctl
        # Each value read back from the running kernel.
        if [[ "${RUN_SYSTEM}" == 1 ]]; then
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

section_mark ""

if [[ "${FAILED}" == 1 ]]; then
    exit 1
fi
exit 0
