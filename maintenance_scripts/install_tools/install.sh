#!/usr/bin/env bash
#VERSION 3.87 - a dormant copy in a container is refused when another site on its host already serves its address (or
#               its www name), as a new site is; both ask the www name too. A core archive older than the tree the
#               install runs from is not laid over it
#VERSION 3.86 - server and docker asked for --encrypted-data-root stop where the data root cannot be made encrypted: one that
#               stands already without it, a host that holds data, one with Docker on it, or a container. They said so at most, and went on.
#               A data root is encrypted with the install or never
#VERSION 3.85 - what it downloads is unpacked as root's own files, whatever owners and modes the archive names, and a
#               theme's or plugin's archive has to hold its one folder and nothing else (unpack_download)
#VERSION 3.84 - site refuses a name its database account cannot take (a hyphen, a digit first, over 41 characters)
#               before doing anything: it installed half of the site and then stopped at site_db_role.sh
#VERSION 3.83 - the line a failed DNS setup leaves in the site's error log is written as the web user, whose folder it is
#               A site image's joinery.start covers its health check too (_site_supervisor.sh)
#VERSION 3.82 - A release, theme or plugin fetched for a site is unpacked beside the tree and goes into it only
#               once its signature holds (package_verified). A core that does not is left out, and the site is built
#               from this installer's own copy; a theme or plugin that does not ends the install, before anything of
#               the site is made or removed, with the package named. Composer is a fixed version, checked by its sha256.
#VERSION 3.81 - a yes or no is asked with nothing piped into grep -q: under pipefail that now and then read as no
#VERSION 3.80 - site on a site that is here already: its agent is held between two jobs before its container stops, so no
#              job it had just been handed is lost with it
#VERSION 3.79 - .htaccess is off in every folder, and the SOAP extension is not installed: nothing here uses either
#VERSION 3.78 - PostgreSQL's settings files (pg_hba.conf, pg_ident.conf, postgresql.conf, conf.d) are read and written as the
#              database user, who owns their folder, never by root: root wrote and chowned through a folder where that
#              user could plant a link naming any file on the machine (_host_files.sh host_files_owner_write)
#VERSION 3.77 - server makes the data root right after the system update, before any of its packages: a root
#              disk too small for one is refused with nothing installed; PHP-FPM's wait for it is written once PHP is in
#VERSION 3.76 - a Docker site whose first setup failed in its container (config/site_init_failed) fails the install
#VERSION 3.75 - the closing note on SSH login says that trying it three times bans the address for an hour (fail2ban)
#VERSION 3.74 - every run sets umask 022 first: a caller's 077 made the site root, config and the container build context root-only,
#               so the admin password and the plugin bundle (run as www-data) failed on a fresh install. A site stopped for the port
#               check is started again on any way out before its container is removed (an answered n, a refusal). apt retries a
#               failed fetch five times (80joinery-retries). An install whose admin account got no password says so in its summary
#               and exits 1 (config/admin_password_not_set, written by _site_init.sh); a re-run tries the password again
#VERSION 3.73 - server and docker turn SSH login off for every account, the sudo account's included: PermitRootLogin no
#               and DenyUsers * in 00-joinery-root-login.conf, or in a block of their own first in sshd_config where it
#               has no Include. A run at a terminal shows the note first and goes on only on Confirm
#               (confirm_sealed_install); the one-key root-login question is gone. --keep-root-login keeps the older
#               rules, and so does a server whose first boot kept root key login (ssh_login_kept). server reads -y
#               wherever it is typed. site --beta-root-access is accepted and does nothing
#               (specs/remove_emergency_root_access.md).
#VERSION 3.72 - server, docker and site (a new site; one already here is warned) refuse a kernel older than Linux 6.12 (kernel_floor_check), the floor of the
#              parser jail's fence: below it a site installed and answered while no uploaded file was
#              processed. Ubuntu 26.04 as a container on an older host passed the release check with the
#              host's kernel. --allow-old-kernel proceeds with a warning.
#VERSION 3.71 - What a site container's first boot reads (the admin password, the mail and backup keys, the DNS
#              credential) reaches it as a root-only file put into the container before it starts
#              (/etc/joinery/first_boot_inputs), which _site_init.sh reads and deletes. It was the container's
#              environment (--env-file), which the engine keeps for the container's life: every exec had it,
#              and every rebuild carried it into the next container. A container made before this keeps
#              them in its environment until it is next rebuilt (run_spec_save_env drops them then).
#VERSION 3.70 - Apache's Server header is the one word Apache: no version, no operating system
#          (host_files_write_apache_banner, conf zz-joinery-banner)
#VERSION 3.69 - server and docker turn swap on (compressed memory, host_swap.sh) before anything is installed,
#               not only in housekeeping at the end: the install is when a small machine is shortest of
#               memory (81 MB left of 939 measured, with no swap). A machine under 1 GB is warned, not
#               refused: the install goes on, and the warning says what running out looks like
#VERSION 3.68 - server and docker remove the parts of Ubuntu a server does not use, before anything is installed
#               (slim_os): on a virtual machine the hardware firmware and kernel headers, with Ubuntu's
#               virtual-machine kernel package put in first so kernel updates keep arriving; snap where no
#               snap is installed; the firmware updater, tracing tools and Amazon libraries; the package
#               cache. 1.4 GiB of disk on a new machine. --no-slim keeps them. Only a machine nothing of
#               Joinery's is on yet is slimmed (--slim for one already set up), and a removal that would
#               take any package off its list is not made
#VERSION 3.67 - server makes its data root on a small root disk: it asks for a first size down to 1 GiB
#               and its root disk keeps a fixed 3 GiB (joinery_data_root.sh create --server), since Postgres and
#               the mail queue start small and the root disk holds only the system and the code. A container
#               host keeps the 4 GiB floor its images need and the reserve it had
#VERSION 3.66 - A site image is labelled with the hash of the start command copied into it (joinery.start), so the
#               nightly replacement finds a site whose start command is not this release's (specs/no_plugin_root.md B7)
#VERSION 3.65 - Every certificate is asked for with an elliptic-curve key (--key-type ecdsa), not left to
#               certbot's default
#VERSION 3.64 - A bare-metal site asks for its certificate before the summary, as a container site does, so the
#               summary's addresses, its credentials file and its deferred-certificate notice see it (they said
#               http and never named a deferred certificate); the quiet summary names the scheme too
#VERSION 3.63 - The closing summary names a required theme that did not install (themes=), with the re-run
#VERSION 3.62 - The base takes its package fixes from base-apt/ where the host keeps them out of its own apt (a container
#               host on another Ubuntu than the fixes', install_package_fixes.sh 1.6)
#VERSION 3.61 - The closing summary names plugins the bundle did not install, with the command that runs it again
#VERSION 3.60 - The closing summary names the admin address only when the site set it: a refused one is
#               said as refused (from the credentials file), not printed as the sign-in address
#VERSION 3.59 - A deferred certificate's lines name http://DOMAIN/https-status and joinery-https-check, and the
#               ports a firewall in front of the server must allow
#VERSION 3.58 - No postgres password (specs/postgres_superuser_peer_auth.md): root signs in as postgres over the
#               socket by peer through the joinery_admin map in pg_ident.conf, and server leaves the role with no
#               password. Neither server nor site asks for, generates, records or passes one; --password-file,
#               POSTGRES_PASSWORD and a password positional are accepted and not used. A container's env file
#               carries none
#VERSION 3.57 - site at a keyboard requires the admin password (asked again on a wrong answer) and asks for an optional
#               admin email: sign-in then takes the address or admin. Keys typed ahead are discarded first, so an
#               Enter left by a one-key yes/no question (the server step's root-login one) answers neither
#VERSION 3.56 - site at a keyboard asks for the admin password (empty generates one, as before): a chosen
#               password is not written to admin_credentials.txt and not replaced at first sign-in
#VERSION 3.55 - server records the postgres password whatever its source (prompt, --password-file,
#               POSTGRES_PASSWORD, generated), after PostgreSQL holds it, so a bare-metal site adopts it.
#               Only a generated one was recorded, so `server` run at a keyboard and then `site` failed at
#               createdb with password authentication failed.
#VERSION 3.54 - site --services-url=URL: where this site buys email and backup storage (services_url), set by a
#               management node that sells them, so its owner is sent to the store that built the site.
#               site --mail-hostname=NAME: the name the site's own mail server receives at (mailbox_mail_hostname),
#               so its first DNS list carries the MX record.
#VERSION 3.53 - build-base builds the site containers' base with this host's package fixes ahead of Ubuntu
#               (install_package_fixes.sh pinned --base): each pinned source's fix, list and pin are copied
#               into the image at their final paths and stay there, and the image is labelled
#               joinery.package_fixes with what it took (specs/package_fixes_ahead_of_ubuntu.md WP4)
#VERSION 3.52 - site --admin-first-name=, --admin-last-name=, --admin-timezone=: the admin account is born with its
#               owner's name and timezone when whoever ordered the site knows them.
#VERSION 3.51 - site --no-manager-backups: a managed site whose management node keeps no backup storage for it says so
#               (manager_backups = none), and offers its owner where backups go.
#VERSION 3.50 - --no-mail-server (server, site): a bare-metal server with no mail server of its own. server installs no
#               Postfix and binds no mail directories; site records local_mail_server = none, which the mail
#               installer reads, so nothing installs one later. Mail arrives through a relay, as for a container.
#VERSION 3.49 - colours only on a terminal: captured output carries no escape codes
#VERSION 3.48 - a multi-tenant host's data root takes the whole givable disk at install (create all), so the
#               sites' disk allowances, promised out of its size, fit: a 4th Starter site was refused (B4)
#VERSION 3.47 - --new-site-only marks its install unfinished (/etc/joinery/new-site/NAME) until it ends: a run
#               killed outright leaves the mark beside its remains, and the next run of that install clears
#               them instead of being refused for ever; a container engine that does not answer is a refusal,
#               never "no such site" (a dormant copy's name check too)
#VERSION 3.46 - --new-site-only also refuses a domain another site on this host serves, and a run that fails
#               after its name was proved free removes what it made (remove_account.sh), so a retry starts clean
#VERSION 3.45 - site --new-site-only (a host agent's new site): a site of that name already here (container, run
#               spec or volume) is refused instead of rebuilt, and a busy port is refused instead of swapped for
#               another the management node never hears of; a dormant copy in a container refuses a busy port too
#VERSION 3.44 - site --admin-password-stdin reads the admin account's first password from one line of
#               stdin, as shown elsewhere (JOINERY_ADMIN_PASSWORD_SHOWN): the host agent's fresh site install
#               has no environment to pass it in, and argv is visible to every process (starter_tier.md)
#VERSION 3.43 - every site container has a state volume (SITE_state at /var/lib/joinery/sites): root's
#               record of the site and its converger log, kept across a rebuild (_site_run_spec.sh 1.19)
#VERSION 3.42 - The closing summary says the site connects as its own database role and where the postgres
#               password is kept (config/db_admin.php, root-only), not that it is in Globalvars_site.php (WP4)
#VERSION 3.41 - The agent runs on every site and Docker host: --enable-agent is accepted and changes
#               nothing, --management-node=URL asks to join on its own, and a Docker site's agent
#               installer runs inside its container at the end of the install
#VERSION 3.40 - server requires Ubuntu 26.04 or later, compared as a version (spec post_quantum_sealing R8);
#               the FPM php.ini gets ffi.enable=On
#VERSION 3.39 - site --help names every backup provider, with the region or endpoint it asks for
#VERSION 3.38 - the admin login summary, its credentials file and the email first-task line name https
#               once a CA-signed certificate is in place (B145)
#VERSION 3.37 - the admin login summary names the username admin; an address is optional (spec optional_username)
#VERSION 3.36 - a name that reached this box and failed HTTP-01 is no longer reported as not reaching it, with or
#               without a DNS-01 provider (reviewer2 on B111).
#VERSION 3.35 -ensure_placeholder_cert: every certificate attempt mints a site's missing placeholder first, so a
#               container host (whose proxy vhosts nothing re-renders) never needs an operator step; the reach probe's
#               'no TLS handshake' advice named a render_vhost.sh a host does not have (B110).
#VERSION 3.34 -site --beta-root-access: the site offers its owner the emergency root access checkbox
#               (JOINERY_BETA_ROOT_ACCESS, the beta_root_access_offered setting; spec beta_break_glass_root_access 4.1).
#VERSION 3.33 - root SSH login is off by default, root's keys included, on install.sh server and (for the
#               first time) install.sh docker: one function, configure_ssh_access, hardens sshd for both,
#               out of do_server_setup (BASE_IMAGE_VERSION 2.3). Run under sudo, that account keeps its access;
#               otherwise a run with a terminal asks once, defaulting to off. --keep-root-login keeps the
#               older rules (key-only when root holds keys, root's password left alone when it is the only
#               way in), and removes this script's drop-in from an earlier run when there is nothing to set.
#               A main-file root-login line sshd refuses is put back as it was, not left in place
#               (specs/beta_break_glass_root_access.md section 2).
#VERSION 3.32 - a start that is not a login (a systemd unit, cron, cloud-init) leaves HOME unset, and Composer refuses
#               to run without it: the running account's home stands in (B104)
#VERSION 3.31 - server sizes PHP-FPM's workers from the machine (tune_php_fpm.sh) beside PostgreSQL's memory:
#               the packaged pool allowed 5 whatever the machine. site refuses a second site directly on a
#               machine that already has one: a machine is one site, and several sites share a machine as
#               containers, each with workers of its own (specs/php_fpm_sizing_bare_metal.md).
#VERSION 3.30 - arm_ssl_retry_unless_issued: setup_ssl.sh arms the retry timer whenever no CA-signed
#               certificate is in place after it runs, as its message says; a copy's switch ran it once,
#               before the name reached the copy, and nothing asked again (B67)
#VERSION 3.29 - provision_origin_cert names the certificate's domains without certbot's -d flags in what it
#               prints (B54)
#VERSION 3.28 - provision_origin_cert says it kept a certificate certbot found valid and not yet due, rather
#               than that it issued one (C7's B51)
#VERSION 3.27 - provision_origin_cert adopts a certificate a copy carried from its old Docker host (no ACME account
#               travels) under this machine's own account, so it keeps serving and renews here (C7's B49)
#VERSION 3.26 - build-base --memory=SIZE bounds the build's steps (the nightly replacement passes it on a
#               host whose memory is the sites'). site on a site recreate_site.sh is replacing (its lock
#               held, or its mark under an hour old) is refused before anything stops, and site holds
#               that lock itself for its run (closed for every container it starts), so a replacement
#               cannot begin during it (reviewer2 G5); a rebuilt site's nightly-replacement hold is
#               lifted, as a successful replacement lifts it.
#               build-base --fresh pulls Ubuntu's image again and uses no cached layer, so the server setup's
#               apt upgrade really runs (multi_tenant_host_hardening B7, D9). Every site image is labelled
#               with the id of the base it was built on (joinery.base_id), which the nightly replacement
#               (site_refresh.sh) reads to tell which sites still run on an older base; the build is one
#               function (build_site_image) the install and recreate_site.sh both call.
#VERSION 3.25 - docker --site-engine refuses a machine that is not the engine's Ubuntu release before it
#               makes the data root (install_site_engine.sh preflight; site_container_engine B30). A build
#               on the engine names both OCI hook folders (--hooks-dir), which podman build does not read
#               from the engine's containers.conf: it loaded them from the implicit folders, warning on
#               every step, and a Podman that drops those would build without the walls check (B25).
#VERSION 3.24 - server and docker take --no-tpm2 with --encrypted-data-root: the TPM2 chip never opens the
#               data root, and every boot asks for its key, so a machine taken whole stays locked (B43).
#               site refuses <name>_test beside a site <name>: that name is the site's test site, and a
#               site made under it would be read as one (one_data_root B1, reviewer2 D5).
#VERSION 3.23 - site --release-tree-only builds the site from the tree install.sh came from and nothing else:
#               no core archive laid over it and no theme, plugin or bundle fetched, refused without
#               the tree's signed manifest or with --activate. The host agent's site_install passes it,
#               having verified that tree, so a copy runs the release it was installed at and no code
#               the management node served unsigned (reviewer2 WP5 R1). A dormant container copy uses the
#               host's installed site_quiet_host (joinery-site-quiet), refused when host housekeeping has
#               not installed it, and a copy that could not be started quiet is removed whole (R2, R5).
#VERSION 3.22 - A dormant copy can be a container (specs/site_container_engine.md D9): site --docker
#               --dormant on a host whose sites run on the site container engine. Its own state goes
#               into its container before its first start and its host records it quiet
#               (site_quiet_host.sh), whose hook gives it the table that keeps its web user off the
#               network; its start holds its cron; it gets the host's proxy with the placeholder
#               certificate and no certificate attempt, and is proven serving through its look path.
#               A site its host holds quiet is never rebuilt.
#VERSION 3.21 - The engine is run and looked for by its command (site_engine_bin: /usr/local/bin/podman by
#               path, whatever PATH holds; reviewer2 T3). The agent's identity is carried across a rebuild on the site container engine by unpacking
#               the engine's archive on the host: it carries the site's own host ids, which the
#               id-mapped helper could not set (reviewer2 V1, tar: Cannot change ownership); the
#               volume's root takes the folder's owner and mode (S2), and a copy that dies part way
#               fails the carry (S3).
#               install.sh docker refuses a host with the site container engine on it (reviewer2 R5).
#               install.sh docker --site-engine sets the outbound limits and makes the disk pool, so
#               --disk holds on the site container engine (docker_disk_pool.sh 2.5); a site rebuilt
#               there removes the untagged images earlier builds left.
#               is_docker counts /run/.containerenv (the site container engine's mark) beside /.dockerenv.
#               install.sh list reads an image's name as install.sh gave it (site_engine_image), so
#               the site container engine's sites are listed (B12: Podman reads them back as
#               localhost/joinery-...).
#VERSION 3.20 - The reach probe is placed in a site's container through site_engine, so a name on a
#               site container engine host can be found to reach it (it always failed there: B10,
#               site_container_engine release proof on 0.8.494); the hints after a site install
#               name the engine itself, never this script's site_engine function. Were a tree
#               ever without _site_engine.sh, it refuses every engine call on a machine with the
#               site container engine instead of sending them to Docker (B11).
#VERSION 3.19 - A host's sites run on the engine _site_engine.sh names (specs/site_container_engine.md
#               WP2): every container command in the site path, the base build and the listings
#               goes through site_engine; on the site container engine an image is built in Docker's
#               format with no cache, a new site takes its own id block into its run spec, the
#               helper that carries the agent's identity runs under the site's ids, and --disk is
#               refused until the engine's disk pool (WP3). install.sh docker --site-engine makes
#               a new host on the engine instead of Docker: the data root, the engine (install_site_engine.sh
#               converge), the host's restrictions, --multi-tenant's walls, housekeeping and the agent.
#               Opt-in until WP3 and WP4; Docker hosts are as they were.
#VERSION 3.18 - docker remaps user ids on every new host, not only with --multi-tenant, so root in any
#               container is an unprivileged host uid (multi_tenant_host_hardening D11); it writes the
#               host's restrictions directory refusing nothing (host_restrictions.sh init), which a
#               site on a remapping host needs; --multi-tenant adds the walls, the reboot policy and
#               its restrictions. A host Docker is already on is not changed.
#VERSION 3.17 - server writes no network sysctl file of its own: host_housekeeping.sh writes
#               /etc/sysctl.d/99-security.conf on every machine, Docker hosts included
#               (multi_tenant_host_hardening D1).
#VERSION 3.16 - Swap is compressed memory (host_swap.sh), not an encrypted /swapfile: dm-crypt over a
#               loop device over a file locked a 1 GB machine up under memory pressure (B32).
#VERSION 3.15 - server no longer appends its four rare network modules to
#               /etc/modprobe.d/blacklist-rare-network.conf: host_housekeeping.sh writes that file
#               whole on every machine, Docker hosts included (gvisor_site_sandbox_trial B2).
#VERSION 3.14 - docker --multi-tenant on a Docker host with no sites gives Docker's data-root the
#               project id Docker numbers its layer caps above before the restart that turns
#               remapping on, so the folders that restart makes carry it (docker_disk_pool.sh 2.4).
#VERSION 3.13 - install.sh docker --multi-tenant writes the host's restrictions (host_restrictions.sh:
#               unsigned_packages=refuse), which every site container mounts read-only; install.sh site
#               refuses, before it builds anything, on a remapping host without them
#               (specs/host_restrictions.md D7).
#VERSION 3.12 - docker installs the release's own support bundle through the agent (joinery-agent bundle install),
#               so a host that never joins a management node has its host converger and data-root tick.
#VERSION 3.11 - --encrypted-data-root places the release's agent binary first (no unit, no identity), checked
#              against the manifest's hash of the unpacked binary; it was unpacked into /run, which is noexec
#VERSION 3.10 - install.sh server|docker --encrypted-data-root --recovery-public-key=KEY: the data root is born on a
#              LUKS2 volume whose break-glass copy is sealed to KEY; the agent binary is placed first, switched off
#              (specs/hosted_data_promise_disk_encryption.md WP3).
#VERSION 3.09 - Every new host keeps its data on the data root (specs/one_data_root.md WP2, D4). install.sh server
#               makes it and binds Postgres, the Postfix queue and rspamd onto it before their packages are
#               installed; install.sh docker makes it for Docker's data on every new Docker host, not only a
#               multi-tenant one. --data-root=SIZE|DEVICE gives the first size or a device on both, and replaces
#               --disk-pool. A host that already keeps data in those places keeps it there and says so. A site's
#               disk allowance (site --disk) asks docker_disk_pool.sh can-cap: a data root with remapping on.
#VERSION 3.08 - (review: the daemon.json loader fails, not recurses, when its helper is missing.)
#               install.sh docker --disk-pool=SIZE makes the host's data root (joinery_data_root.sh, specs/one_data_root.md
#               WP1): XFS at /srv/joinery with project quotas, starting at SIZE and grown as it fills, with Docker's
#               data-root at /srv/joinery/docker. daemon.json's merge lives in _docker_daemon_json.sh, shared with
#               docker_disk_pool.sh.
#VERSION 3.07 - JOINERY_ADMIN_PASSWORD_SHOWN reaches _site_init.sh (the container env file included): a supplied
#               password a management node shows its owner is replaced at first sign-in
#VERSION 3.06 - install.sh site (--enable-agent --management-node) prints SITE_AGENT_KEY=<16 hex>: the site agent's key once it has
#               staged it (waits up to 90s; absent if it does not appear), so the plane can recognise that agent's join
#               (the auto_approve_provisioned_joins spec WP1)
#VERSION 3.05 - install.sh site-limits SITENAME [--memory] [--cpus] [--disk] changes a site's limits
#               without a rebuild (sysadmin_tools/site_limits.sh, WP6). install.sh docker --disk-pool=SIZE puts /var/lib/docker on a disk pool of its own
#               (docker_disk_pool.sh: an XFS file system with project quotas, in a file of SIZE
#               on the root disk), before Docker's first start, so each site's disk can be
#               capped (specs/multi_tenant_docker_hosts.md WP4). With --multi-tenant only, and on
#               a host Docker is not on yet.
#VERSION 3.04 - site refuses a name that is not 2 to 50 of a-z, 0-9, _ and - (starting with a
#               letter or digit) before doing anything: Docker takes no one-letter container
#               name, so site a built its image and then failed at docker run. A site's own
#               outbound figures record who set them (outbound_set_by=plane with
#               --outbound-set-by=plane), where that flag wrote a line the run spec refused.
#VERSION 3.03 - The outbound limits' figures are settable at install time
#               (specs/node_outbound_and_transfer.md WP5): --outbound-ceiling=MBIT|off,
#               --outbound-conn-rate=N, --outbound-conn-burst=N and --outbound-open-conns=N set
#               the machine's own on docker and server (the host file) and a container site's own
#               on site (its run spec, kept by a rebuild like --memory). site also takes
#               --outbound-notice-gb=N, the monthly notice setting's first figure.
#VERSION 3.02 - install.sh docker --multi-tenant installs Apache and the proxy's default site,
#               which answers a name no site on the host claims with a plain page and a
#               certificate of its own (proxy_default_site.sh; specs/multi_tenant_docker_hosts.md
#               WP8). A site's proxy vhost (default_proxy_vhost.conf 1.05) shows a suspended
#               page while its mark exists (the suspended_page word). On a host with the default
#               site, a site whose name would take its place is refused.
#VERSION 3.01 - Every install carries outbound connection limits (outbound_limits.sh, the host's
#               joinery-limits unit; specs/node_outbound_and_transfer.md WP3): install.sh docker
#               limits each site on its own network, install.sh server the web server's user,
#               and install.sh site and the move script bring a new site under them.
#               --no-outbound-limits on docker and server turns them off.
#VERSION 3.00 - install.sh docker --multi-tenant walls sites off from the host and from each other
#               and sets the host to reboot after a kernel update (multi_tenant_host.sh;
#               specs/multi_tenant_docker_hosts.md WP5), on a fresh host and an existing one.
#               A host whose walls cannot be installed is refused before its agent joins.
#VERSION 2.99 - A container site runs on a network of its own, an IPv4 subnet and a private IPv6
#               /64 (specs/node_outbound_and_transfer.md WP2): recorded in its run spec, created
#               before anything is stopped, kept by every rebuild. install.sh docker blocks the
#               database ports over IPv6 as well as IPv4.
#VERSION 2.98 - install.sh docker --multi-tenant: Docker remaps user ids (userns-remap), so root in
#               a site container is an unprivileged user on the host. Set before Docker first
#               starts, or on a Docker host with no containers and no volumes yet; never under
#               existing sites (specs/multi_tenant_docker_hosts.md WP5 item 3). Docker's apt key is
#               written with gpg --batch --yes, so a host that once had Docker can install it again.
#               daemon.json is merged as JSON by one helper (docker_daemon_json_set); the BuildKit
#               policy no longer edits it with sed.
#VERSION 2.97 - The PHP step also installs libjpeg-turbo-progs (BASE_IMAGE_VERSION 2.2): its djpeg
#               lets the site decode a large JPEG already shrunk, at a fraction of the memory a
#               full decode takes (specs/image_decode_memory.md WP3). Missing, the site still
#               decodes in full.
#VERSION 2.96 - The base image carries no Postfix (BASE_IMAGE_VERSION 2.1): a site container receives
#               mail through a relay, and nothing in it sends through a local mail server
#               (specs/multi_tenant_docker_hosts.md WP9). A bare-metal server keeps Postfix.
#VERSION 2.95 - --cpus and --pids-limit for a site container (specs/multi_tenant_docker_hosts.md
#               WP3), recorded in the run spec like --memory. A new site gets a ceiling of 512
#               processes; a rebuild keeps the spec's. A ceiling above the CPUs Docker counts is
#               refused before anything stops, and a bad value is named as the option's or the run
#               spec's. A limit given for a bare-metal site is refused, not ignored.
#VERSION 2.94 - A site container is run from its run spec, /etc/joinery/sites/{site}/run_spec on the
#               host (_site_run_spec.sh; specs/multi_tenant_docker_hosts.md WP0). A rebuild keeps
#               the memory budget the spec records unless --memory says otherwise; a container
#               created before specs existed has its spec read from it once, before it is removed.
#               --memory takes any size Docker takes, checked before anything stops, and none lifts
#               the budget. Ports and volumes install.sh does not publish itself are kept.
#VERSION 2.93 - The server step installs Postfix without opendkim: rspamd is the one program that
#               checks and signs mail, and the mailbox installer brings it (specs/mail_checking_in_rspamd.md)
#VERSION 2.92 - The Clone path is gone: no --clone-from, --clone-key or JOINERY_CLONE_KEY; a site
#               moves to a new server by a site copy (specs/site_copy.md WP9)
#VERSION 2.91 - The closing site check reads the Location header as sent: a front page that sends a
#               new visitor to /login is a responding site, not a redirect to the bare IP (specs/site_copy.md B30)
#VERSION 2.90 - --copy-of-key=BASE64 (specs/site_copy.md WP4): a dormant copy records its source's agent public
#               key beside copy_of, the one key copy_import trusts an export from. Required with --copy-of
#VERSION 2.89 - The dormant step holds the host runner lock while it writes and asserts the state
#VERSION 2.88 - site takes --dormant --copy-of=NODE_ID (specs/site_copy.md WP5): a bare-metal install
#               that makes no certificate attempt and ends quiet (`quiet copy`, _site_state.sh), the
#               target of a site copy. Refused beside any other site on the machine.
#VERSION 2.87 - write_universal_vhost substitutes no address: the bare-metal template answers on
#               any address (default_virtualhost.conf 2.08, specs/site_copy.md B25)
#VERSION 2.86 - A site's database port is published on 127.0.0.1, always. The declared
#              exception is gone (specs/dns_resolvers_read_over_https.md WP7): scrolldaddy's
#              DNS resolvers read the site over HTTPS with a scoped key, so no machine reads
#              a Joinery database over the network. config/postgres_access.conf is no
#              longer read, and the DOCKER-USER rule no longer counts exemptions.
#VERSION 2.85 - A core-archive download from an upgrade server that does not answer falls
#               back to the archive copy, as it always said it would. The metadata fetch
#               was a plain assignment under set -e, so a failed curl ended the install
#               with no message. Rebuilding getjoinery, the default upgrade server, while
#               its writes were stopped hit it (specs/fleet_ubuntu_2604_postgres_upgrade.md B24).
#VERSION 2.84 - The Docker base image is 2.0: Ubuntu 26.04, PHP 8.5, PostgreSQL 18. New sites are
#              born on it. An existing site's rebuild is refused while its database is
#              PostgreSQL 16, and rebase_site_container.sh moves it (rehearsed 2026-09-24).
#              A bare-metal install writes the release verification key before
#              _site_init.sh, which installs the plugin bundle that key verifies.
#VERSION 2.83 - The base image build carries _host_files.sh beside install.sh. install.sh server
#              loads it, so since 2.78 building joinery-base failed on any host that had
#              none: a new Docker host could not install its first site. Every apt index
#              update goes through apt_update, which retries: a mirror mid-sync serves an
#              index whose size its Release file disagrees with, and one such answer
#              failed the whole install.
#VERSION 2.82 - A Docker site the host proxy fronts publishes its web port on 127.0.0.1, which
#              is all the proxy uses: on every interface it was a plain-HTTP way in from the
#              internet around HTTPS and the host's fail2ban (Docker's published ports bypass
#              ufw). A site with no domain has no proxy and keeps its port on every
#              interface. A site whose config/postgres_access.conf declares `publish
#              <address>` has its database port published there instead of 127.0.0.1, so a
#              rebuild keeps the machines that read it connected; an address that is not
#              this host's is refused before the old container is touched. Port checks and
#              the container list read a binding on any address.
#VERSION 2.81 - No user1 on a new server: server setup creates no account, copies no key and
#              grants no sudo. Root SSH login after hardening: keys only when root
#              already holds keys, off when the install runs under sudo from an ordinary
#              account (that account keeps its access), left as it was when root has
#              only its password. A container image's PostgreSQL admits loopback only;
#              host_housekeeping.sh adds the Docker host at container start and keeps
#              every site's database answering only locally.
#VERSION 2.80 - A clone's export key is read from JOINERY_CLONE_KEY and never reaches a
#              command line: it crosses to the container in the 0600 env file with the
#              other _site_init.sh inputs, to _site_init.sh on bare metal in the
#              environment, and to the manifest request in a 0600 header file. It was
#              an argument to docker run, to _site_init.sh and to curl, where any process
#              on the machine could read it. --clone-key is still accepted from a person
#              and moved into the environment at once.
#VERSION 2.79 - A site container carries its agent's identity on a volume (`_agent`, at
#              /etc/joinery-agent): the credential lived in the writable layer, so any
#              rebuild brought the agent back unpaired. A rebuild of a container that
#              predates the volume seeds it from the old container before removing it.
#              A rebuild whose database volume holds another PostgreSQL major than the
#              image carries is refused before the old container is touched: the image
#              would mount a cluster its server cannot open, and the site would not start.
#VERSION 2.78 - mpm_event.conf, the journal cap and the php.ini tuning come from _host_files.sh,
#              the one definition host_housekeeping.sh also uses (writing each when absent), so
#              install day and repair day run the same code (specs/agent_recipes_and_vocabulary.md).
#VERSION 2.77 - A host with no agent artifact is told to re-run install.sh docker from a current
#              tree, not to run install_agent.sh --siteless by hand: the Docker install is the one
#              moment a host agent is placed (specs/docker_host_agent.md install rule, pinned).
#VERSION 2.76 - fail2ban is configured by host_housekeeping.sh, the installer the host
#               timer also runs. The inline recipe copied jail.conf to jail.local and
#               appended a second [sshd]; fail2ban 1.0.2 refuses a repeated section, so
#               every 24.04 host ran with the service failed from install day
#               (specs/post_release_fleet_defects.md B2).
#VERSION 2.75 - Writes config/release_verify_keys on a bare-metal install whose
#               tree ships no agent bundle to read the key from: fetched once
#               from <upgrade server>/utils/upgrade?serve-verify-key=1, over
#               TLS only, root:root 0644 (specs/package_signing.md WP1). Trust
#               on first use - the same trust the install just placed in the
#               code it downloaded from there. Root verifies every package
#               against that file before it goes into the tree.
#VERSION 2.74 - Review round 1 of specs/implemented/tls_and_origin_trust.md. WP12: the
#               placeholder certificate (_placeholder_cert.sh) is minted by
#               write_universal_vhost in both modes, so the :443 host answers
#               from the first minute and an edge that redirects the HTTP-01
#               challenge to https can deliver it (B10). name_reaches_here
#               tells 526 (the edge on Strict refusing the placeholder, rc 2)
#               from 525 or no answer (this box completed no handshake: the
#               placeholder is missing, rc 3). www resolves through
#               name_resolves (getent), which never mistakes a CNAME target
#               for an address. The by-hand setup_ssl.sh path is printed
#               resolved, not as a glob.
#VERSION 2.73 - The server step asserts certbot.timer (or the cron.d file) after
#               installing certbot instead of inheriting it from the package
#               (specs/implemented/tls_and_origin_trust.md WP5): a change of install method
#               cannot silently leave every new node with a certificate that
#               never renews.
#VERSION 2.72 - The installer issues for every install (specs/implemented/tls_and_origin_trust.md
#               WP10, B7 and B8). HTTP-01 is attempted whenever the name REACHES
#               this box - proven by name_reaches_here, which fetches a nonce
#               through the name - not only when it resolves to this box's own
#               address. Behind Cloudflare the name never resolved here, so the
#               installer gave up on HTTP-01 for a reason that was never true
#               and every Cloudflare-first install ended with no certificate,
#               which a Full (Strict) flip then took dark. www.<domain> joins
#               the lineage whenever it resolves and reaches here, because
#               Strict rejects a www the certificate does not name. When the
#               edge is already Strict and this box holds no certificate, the
#               probe sees the https hop refused and says so.
#VERSION 2.71 - certbot never edits the vhost (specs/implemented/tls_and_origin_trust.md
#               WP1a). Both issuance paths are certonly with a deploy hook that
#               reloads Apache; the certificate lands at the path the vhost
#               template's <IfFile> :443 block reads, and the hook is recorded
#               as renew_hook so every renewal reloads too. certbot's Apache
#               installer inserted an Include line into the domain's vhost on
#               every renewal, which made the rendered vhost stop matching the
#               renderer's record, so template changes stopped landing on that
#               box; render_vhost.sh 1.6 heals existing lineages the same way.
#VERSION 2.70 - The server setup step no longer chowns /var/www to www-data
#               (specs/read_only_tree.md). Sites get their permissions from
#               fix_permissions.sh, which _site_init.sh already runs at the end
#               of every site install; the blanket recursive chown here reached
#               past it and made every file the PHP pool executes writable by
#               the PHP pool.
#VERSION 2.69 - The host converger (specs/host_converger.md) is installed by the
#               installers runner this script already runs at the end of a site
#               install: a root timer that keeps a self-hosted box's host
#               converged after browser upgrades. No new step here.
#VERSION 2.68 - Swap is encrypted with a per-boot random key (crypttab + systemd-cryptsetup,
#               nofail so a bad line never keeps a box from booting) and is a flat 1 GB on
#               every box: the old 2 GB was never derived, and no node has used more than
#               half a gigabyte. apport is disabled: it keeps core dumps whatever the rlimit
#               says. (specs/vault_exposure_quick_fixes.md Q5)
#VERSION 2.68 - Three optional services `site` can be handed cross to _site_init.sh
#               on every path: a kept DNS credential (JOINERY_DNS_CREDENTIAL), a
#               sending key that sets email up (JOINERY_MAIL_API_KEY), and a
#               bucket that becomes the backup target (JOINERY_BACKUP_*). On
#               Docker every JOINERY_* input crosses into the container from one
#               list, which also carries JOINERY_INSTALL_BUNDLE for the first
#               time. The closing summary reads config/install_services.txt and
#               says what was set up and what the wizard will still ask for; the
#               first-task email notice is printed only when email is not done.
#VERSION 2.67 - The closing summary tells a DNS failure from a DNS wait. A
#               first-boot installer that tried to write the record and was
#               refused for a reason waiting will not change hands the outcome
#               in JOINERY_DNS_OUTCOME; the summary then
#               says "DNS setup failed" with the reason and writes the same
#               line to the site's error log, instead of "point it here
#               whenever you are ready".
#VERSION 2.66 - The pre-install DNS check compares per address family, like the
#               certificate step already does. It asked ifconfig.me bare, which a
#               dual-stack host answers with its IPv6 address, so a domain whose
#               A record pointed here was told it did not, naming an address no
#               A record could ever hold. The site table's DOMAIN column reads
#               the key the config actually carries (webDir) and was blank on
#               every install.
#VERSION 2.65 - The post-install check asks the address the vhost is bound to.
#               It probed http://localhost/, but the bare-metal vhosts bind to
#               the box's primary IP, so the probe matched no vhost and every
#               healthy install ended on "Site returned HTTP 403 - may need
#               manual verification".
#VERSION 2.64 - The '-' password placeholder (generate one) no longer draws the
#  'password passed as a command-line argument' warning: it is not a password.
#VERSION 2.63 - host-harden is gone. Its housekeeping (fail2ban SSH jail, journal cap,
#               BuildKit GC, orphaned build dirs, encrypted swap, apport off, btmp) runs on every docker and
#               server install as host_housekeeping, unprompted and ungated, since none of
#               it can lock anyone out. Turning password login off was the only step that
#               needed a gate; the management node does that itself with sshd drop-in
#               commands when it retires a provisioned machine's install password, and a
#               self-hosted machine keeps its owner's password login. (keyless_provisioning.md)
#VERSION 2.62 - The postgres password can be any string. The ALTER USER
#               statement reaches psql on stdin with the password as a SQL
#               literal (quotes doubled), so no shell ever parses it; the
#               interactive read keeps backslashes; the one place the password
#               is printed uses printf, not echo -e. The matching config-file
#               change is _site_init.sh 2.9 / _write_site_config.php.
#VERSION 2.61 - A clone whose source refuses or fails the manifest request says
#               which (HTTP code and meaning) instead of dying under set -e with
#               a bare exit 22, because the guard after a failing command
#               substitution never ran.
#VERSION 2.60 - A fresh install carries the release's signed tree manifest
#               (RELEASE_MANIFEST + .sig) to the site root, bare-metal and
#               Docker alike, and the core overlay brings the manifest of the
#               release it actually applied. Without it the node's agent refuses
#               every script primitive — apply_update included — so a fresh
#               node could never take the upgrade that would have fixed it.
#VERSION 2.59 - The deferred-SSL retry timer is armed before the summary, so a
#               quiet (plane-driven) install arms it too; on a Docker host it
#               runs the host agent's bundled setup_ssl.sh first and the
#               extracted release until that bundle lands, so the archive an
#               install leaves behind is no longer load-bearing. The docker site
#               summary prints CONTAINER_PORT=N for the management node that
#               drove it. (ssh_single_bootstrap.md WP1, B1)
#VERSION 2.58 - The host agent's join no longer blocks the docker install:
#               it is lodged with --no-wait and the running agent finishes it
#               when approved. docker mode takes --node-name=NAME so the plane's
#               pending list shows a name, not "localhost"; a site container
#               gets --hostname SITENAME for the same reason. (keyless_provisioning.md)
#VERSION 2.57 - install.sh site takes --management-node=URL: with --enable-agent
#               the site's agent asks to join that plane in the same step (docker:
#               inside the container; bare metal: on the host), so a plane-built
#               site's join request arrives without a human at a terminal. The
#               join is still a request the plane's operator approves. (keyless_provisioning.md B1)
#VERSION 2.56 - Keyless provisioning: docker mode installs the siteless host
#               agent (and joins it with --management-node=URL); the docker
#               site path honours --enable-agent inside the container; and
#               host-harden accepts --agent-managed so a keyless machine whose
#               access path is its joined agent can be hardened. (keyless_provisioning.md)
#VERSION 2.55 - PostgreSQL memory is sized per container at container start,
#               not baked into the base image. do_server_setup is what
#               `docker build` runs (Dockerfile.base), so a value computed
#               there is the BUILD host's RAM, frozen into the image and
#               shipped to every container on every host. The tuner now
#               refuses to size from a machine it does not own, and
#               `site --memory=SIZE` gives a container the budget it reads.
#VERSION 2.54 - PostgreSQL memory is sized from the machine by
#               sysadmin_tools/tune_postgres_memory.sh (shared_buffers 20% of RAM,
#               effective_cache_size 50%, as a conf.d drop-in) instead of a fixed 64MB.
#VERSION 2.53 - Docker sites receive the admin email, admin password and
#              upgrade server. _site_init.sh runs inside the container on first
#              boot, so the host-side exports never reached it: --admin-email,
#              JOINERY_ADMIN_PASSWORD and UPGRADE_SERVER were silently dropped,
#              leaving the account at admin@example.com with no recorded
#              upgrade source. They now cross in the run-time env file beside
#              POSTGRES_PASSWORD.
#VERSION 2.52 - The deferred-certificate retry timer compares addresses per
#              family. Every Linode is dual-stack and prefers IPv6, so a bare
#              curl ifconfig.me reported an IPv6 address, the domain had only an
#              A record, and the comparison never matched: a box entitled to a
#              certificate waited for one forever while saying it was waiting.
#              provision_origin_cert already asked per family; arm_ssl_retry.sh
#              was written later and did not
#VERSION 2.51 - A corrupt grub-pc answer in the Linode image no longer kills the
#              install. The image ships grub-pc/install_devices holding the
#              literal string "multiselect" -- the template type, not a value --
#              so the first grub-pc upgrade tries to install a bootloader to
#              /multiselect, fails, and takes the whole unattended install with
#              it. The value is cleared before apt upgrade runs. Setting
#              install_devices_empty alone does not work: the postinst reads it
#              only when the device list is empty, and a bogus string is not
#              empty. See specs/publish_delivers_what_it_promises.md.
#VERSION 2.50 - Unmatched requests reach an empty directory, not the tree that
#              holds every site. Apache's main server answers anything no vhost
#              claims, and its built-in DocumentRoot is /var/www/html — the
#              parent of every site's logs, config and scripts. mod_ssl is on
#              from the start so the box listens on 443 immediately, while the
#              :443 vhost only exists once a certificate does; until then every
#              request on that port fell through and the tree was readable in
#              cleartext. See specs/apache_no_cert_443_exposure.md.
#VERSION 2.49 - The deferred-certificate retry timer is installed by
#              sysadmin_tools/arm_ssl_retry.sh rather than written out here. A
#              restore that lands a site on a different domain has to arm the
#              same machinery for its new name, and two copies of a retry loop
#              that talks to a rate-limited CA is one copy too many.
#VERSION 2.48 - Generated credentials are named by where they live, not printed.
#              The server summary, the site summary and the admin-login block
#              all echoed their value, so every unattended install left working
#              credentials in its own log. The one exception is a generated
#              postgres password that could not be recorded anywhere: that is
#              still printed, since the alternative is losing it.
#VERSION 2.47 - A default bare-metal install reaches its own database. `server`
#              generated a postgres password and recorded it; `site` then
#              generated a second one and never read the record, so the schema
#              load authenticated with a credential the running server had never
#              held and the install died. `site` now adopts the recorded
#              password on bare metal, and still mints a per-site one for
#              Docker, where each container owns its own PostgreSQL.
#VERSION 2.46 - Origin certificates issue on dual-stack hosts. The HTTP-01
#              decision compared `curl ifconfig.me` against the domain's A
#              record, but curl answers with the IPv6 address on any host that
#              has one, so the two never matched: the box fell through to
#              DNS-01 and issued nothing. Both families are now asked for
#              explicitly, and either one reaching this host is enough.
#VERSION 2.45 - The PHP extension list survives an extension that stops being
#              packaged. PHP 8.5 compiles OPcache in, so Ubuntu 26.04 ships no
#              php8.5-opcache; asking for it failed the whole apt transaction
#              and left the box with no pgsql, mbstring or gd either. The list
#              is now filtered to what the release packages, the install's exit
#              code is read, and the modules themselves are verified against
#              `php -m` afterwards - which is the actual requirement, and the
#              only form of it that a built-in extension can satisfy.
#VERSION 2.44 - `server` gets the password handling the header has always
#              described and `site` has always had: --password-file, then
#              POSTGRES_PASSWORD, then auto-generation, with the prompt reserved
#              for a real keyboard. It used to prompt unconditionally, so
#              `install.sh -y server` under nohup/cron/an agent read EOF, called
#              that an empty password and exited 1 without installing anything.
#              A generated password is written to /root/.joinery_postgres_password
#              (0600), which is where `site --password-file` and the install job
#              already look for it.
#VERSION 2.43 - Every prompt has an answer when nobody is at the keyboard: EOF
#              takes the prompt's default instead of killing the script under
#              set -e, and destructive prompts default to refuse. -y/--yes and
#              -q/--quiet work after the subcommand as well as before it; an
#              unknown flag is a stop, never a silent discard. The post-start
#              health probe asks for the site by its configured domain and
#              treats a redirect to an https:// nobody set up as a failure.
#              DEBIAN_FRONTEND is set once for the whole script.
#VERSION 2.42 - The help text reads its version from the header above instead
#              of a hand-kept copy, which had drifted to 2.7 and told anyone
#              running --help they had a script 34 releases older than theirs.
#VERSION 2.41 - The database password never enters the image. It was a
#              --build-arg promoted to ENV, so docker inspect and docker
#              history kept it; now it arrives at run time via --env-file.
#VERSION 2.40 - The database password no longer has to travel in argv, where
#              ps exposes it to every account on the box. It goes to
#              _site_init.sh in the environment, and a positional one warns.
#VERSION 2.39 - PostgreSQL config this script creates gets an explicit mode
#              rather than the caller umask. A 0600 drop-in stops the server
#              starting at all, and the install then fails somewhere else.
#VERSION 2.38 - A package apt removed but did not purge no longer reads as
#              installed. dpkg -s exits 0 for it; the Status field does not.
#VERSION 2.37 - PostgreSQL logs connections and the address they came from, via
#              a conf.d drop-in. Successful logins were not logged at all and
#              failures carried no client address, so a box under attack could
#              report how many attempts it refused but not whether any had
#              succeeded. Found the hard way: the dev box was answering
#              password attempts from the public internet with no way to tell
#              whether any had worked.
#VERSION 2.36 - The generated pg_hba.conf names scram-sha-256, which is what the
#              roles on these boxes have held since PostgreSQL 14 defaulted
#              password_encryption to it - md5 was a word that had stopped
#              meaning anything, and PostgreSQL 18 deprecates it. The method is
#              one variable, so the rules and the post-password restore cannot
#              describe different things, and both seds match the method as a
#              field rather than as an exact line. A restore that does not take
#              is now a stop: sed exits 0 on no match, so the box was otherwise
#              left granting trust on the postgres socket with nothing said.
#VERSION 2.35 - The server setup no longer names a PHP version anywhere. It
#              detects one - keeping the box's existing PHP if it has one, else
#              asking apt what it would install - and derives every package,
#              service, Apache conf and ini path from it. An undetectable
#              version and a missing fpm ini are both stops: each would have
#              configured /etc/php//fpm/ and reported success. The OS gate
#              accepts 24.04 and 26.04, and reads as what has been tested rather
#              than what the script can express, which is what it now is.
#VERSION 2.34 - Stop installing php-imap. PHP 8.4 unbundled ext/imap to PECL, so
#              no distro ships php8.5-imap and the whole apt install would abort
#              on 26.04 over an extension nothing in the platform uses. Inbound
#              mail speaks IMAP through bytestream/horde-imap-client, which is
#              pure PHP; the one ext/imap caller was a manual email-analysis
#              tool, which now reports the extension as absent instead of
#              telling the operator to install a package that no longer exists.
#VERSION 2.33 - The forward-only guard covers bare metal too, not just Docker.
#              An install over an existing bare-metal site rsyncs the archive
#              onto the live tree with no --delete, so an older archive merges
#              rather than replaces: shared files roll back, newer-release files
#              stay, and VERSION names the older release — a tree no release
#              shipped, against a forward-migrated database. With -y there was
#              no prompt at all. The guard runs before the overwrite prompt, so
#              a refusal has touched nothing, and --wipe-data is not a bypass
#              there (it deletes volumes, of which bare metal has none).
#VERSION 2.32 - Only default_Globalvars_site.php goes into a site image's
#              config/, never the directory wholesale. A release archive holds
#              just the template, but `install.sh site` run from a live site
#              directory copied that site's Globalvars_site.php — database
#              password, secret_box_key — along with any signing, provisioning
#              or relay keys kept beside it, into an image layer. It also broke
#              the new site: a Globalvars_site.php in the image makes the
#              container skip _site_init.sh, so no database is ever created.
#              .dockerignore allowlists config/ for the same reason.
#VERSION 2.31 - Two data-loss fixes and one silent-breakage fix:
#              (1) A rebuild only deletes data volumes under --wipe-data. The
#              interactive path deleted every volume — database, uploads,
#              storage, config, backups — on a plain yes to a rebuild prompt,
#              ignoring the flag that exists to gate exactly that, and undoing
#              the 2.29 guard for sites whose code is on a volume. Both removal
#              sites now share one ALL_SITE_VOLUMES list.
#              (2) Declared PHP extensions are installed at every container
#              start, not just on bare metal. They are apt packages in the
#              writable layer, so a rebuild dropped them; composer validation
#              then failed and update_database was skipped in silence.
#              _install_declared_dependencies.sh is the shared implementation.
#VERSION 2.30 - Site code lives on named volumes (spec
#              container_rebuild_never_downgrades, part 2 phase A): public_html,
#              vendor and maintenance_scripts each get one, so removing and
#              recreating a container no longer discards the code an in-place
#              upgrade wrote. Docker seeds a new volume from the image and
#              leaves a populated one alone, which is the roll-forward rule the
#              spec asked for. The 2.29 guard now skips sites whose code volume
#              is already populated, since a rebuild there cannot write code.
#VERSION 2.29 - A site rebuild refuses unless it can prove it moves the site's
#              code forward (spec container_rebuild_never_downgrades, part 1).
#              Site code lives in the container's writable layer, so a rebuild
#              from a stale archive root drops months-old code onto a database
#              that has already migrated forward. The check compares the
#              running container's VERSION against the archive's with sort -V
#              semantics, runs before anything stops or removes the container,
#              refuses when either version is unreadable, is skipped by
#              --wipe-data, and is overridden only by --allow-downgrade.
#VERSION 2.28 - BASE_IMAGE_VERSION 1.1 -> 1.2. The 2.27 SAPI switch changed
#              do_server_setup (packages and Apache modules), which is exactly
#              what the base image bakes — without the bump, a container build
#              reuses joinery-base:1.1 and ships mod_php no matter what this
#              script now says.
#VERSION 2.27 - PHP serves via php-fpm (event MPM + proxy_fcgi), never mod_php:
#              the AI chat async turn path needs fastcgi_finish_request(),
#              which only the fpm SAPI provides. mod_php/prefork silently
#              disabled live streaming and turn activity on every install.
#              Package list drops libapache2-mod-php8.3, php.ini tuning moved
#              to the fpm SAPI, prefork tuning replaced by event tuning.
#VERSION 2.26 - Core half of spec linode_stackscript:
#              (1) UPGRADE_SERVER defaults to https://getjoinery.com — the
#              published one-liner handed every public install a dev build.
#              (2) `server` hard-fails off Ubuntu 24.04 (PHP 8.3 paths are
#              hardcoded throughout, so continuing produced a half-configured
#              box), with --allow-unsupported-os to proceed anyway.
#              (3) php.ini gets date.timezone = UTC, matching the CLI and
#              Docker defaults and the platform's UTC-in-the-database doctrine.
#              (4) A deferred certificate now installs a self-disabling systemd
#              timer that resolves the domain before each certbot attempt, so a
#              site whose DNS lands later gets HTTPS with no operator action.
#              (5) `site` takes --admin-email=, passed to _site_init.sh.
#VERSION 2.25 - Three installer defects (spec installer_defects):
#              (1) `site` no longer aborts when a domain's DNS isn't pointing
#              here yet — it warns, installs on HTTP, and names setup_ssl.sh in
#              the summary. provision_origin_cert was already failure-tolerant
#              and the vhost guards :443 with <IfFile>, so the gate was the only
#              thing turning "no cert yet" into "no site".
#              (2) `server` derives a reachable SSH account (new
#              derive_ssh_access) before disabling root login, mirroring root's
#              keys to user1 with NOPASSWD sudo, or declining to touch
#              PermitRootLogin when nothing else can reach the box. Also stops
#              actively enabling PasswordAuthentication.
#              (3) The summary prints the per-site admin password that
#              _site_init.sh now generates, replacing the seeded default.
#VERSION 2.24 - Postgres is local-only by default. Bare metal: listen_addresses
#              = localhost + loopback-only pg_hba (no 0.0.0.0/0 rule). Docker:
#              the container DB port publish binds 127.0.0.1 (docker's iptables
#              bypass ufw, so an unbound -p exposed every container's Postgres
#              to the internet regardless of firewall); in-container Postgres
#              still listens on '*' for the bridge path, pg_hba scoped to
#              172.16.0.0/12. Nothing in the managed flow connects to Postgres
#              remotely — jobs run over SSH / docker exec.
#VERSION 2.23 - Bare-metal firewall no longer opens 5432 to the world. Nothing
#              in the managed flow connects to Postgres remotely (jobs run
#              psql/pg_dump on the node over SSH), so the rule was pure attack
#              surface. Found on the first bare-metal customer-cloud node.
#VERSION 2.22 - Declared-dependency install (spec plugin_dependency_installation):
#               new install_declared_dependencies() reads the deployed source's
#               dependency declarations via utils/list_dependencies.php --apt and
#               installs the PHP extensions it emits, replacing reliance on the
#               hardcoded bootstrap list for anything the code declares. Wired
#               into the bare-metal site path (the Docker path gets the same
#               step at image build via Dockerfile.template). Bare-metal site
#               builds also run _plugin_installers_start.sh (the generalized
#               successor of _mail_stack_start.sh) after _site_init.sh.
#VERSION 2.21 - Add www redirect vhost to all generated proxy configs so that
#               www.domain requests redirect to https://domain instead of
#               falling through to the default vhost (wrong site).
#               Extracted write_proxy_conf() helper to avoid duplicating the
#               vhost template across three code paths.
#VERSION 2.19 - Fix domain argument parsing: when no password is given and DOMAIN_NAME is already
#               set, a port-like arg (all digits) now correctly goes to PORT instead of
#               overwriting DOMAIN_NAME (bug: ./install.sh -y site foo 1.2.3.4 8080 set webDir=8080).
#VERSION 2.18 - Right-size Apache MPM prefork (ServerLimit/MaxRequestWorkers 50, MaxConnectionsPerChild 2000)
#               and Postgres shared_buffers (128MB -> 64MB) for low-traffic container sites.
#VERSION 2.17 - Rebuild safety: preflight-stop the target container before the port check
#               so rebuilds of a running site don't auto-pick a stray alternate port;
#               cd out of BUILD_DIR before removing it to avoid getcwd() warnings.
#
# Usage:
#   ./install.sh docker [--management-node=URL] [--node-name=NAME] [--multi-tenant] [--data-root=SIZE|DEVICE] [--encrypted-data-root --recovery-public-key=KEY [--no-tpm2]] [--no-outbound-limits] [--keep-root-login] [OUTBOUND FIGURES]  # Install Docker + the siteless host agent (joins URL if given, as NAME)
#                       SSH login is turned off for every account (--keep-root-login keeps it; server too)
#                       Docker keeps its data on the host's data root, /srv/joinery/docker: XFS with project
#                       quotas, made before Docker's first start and grown as it fills
#                       Root in a container is not root on the host (userns-remap) on every new Docker host,
#                       so each site's disk can be capped (site --disk)
#                       --multi-tenant: the walls between sites, a reboot after kernel updates and the
#                                       restrictions for strangers' sites; a fresh host, or one with no sites yet
#                       --data-root=SIZE|DEVICE: the data root's first size (16G), or a spare device for it
#                       --site-engine: the site container engine (our own Podman build) in Docker's place,
#                                      each site with its own block of ids; a new host only, opt-in
#                                      until its admin scripts and agent words land
#                       --no-outbound-limits: no connection limits and no UDP drop for this host's sites
#                       OUTBOUND FIGURES: --outbound-ceiling=MBIT|off --outbound-conn-rate=N
#                       --outbound-conn-burst=N --outbound-open-conns=N (the machine's own; server takes them too)
#   ./install.sh build-base                          # One-time per host: build joinery-base image
#   ./install.sh server [--allow-unsupported-os] [--data-root=SIZE|DEVICE] [--encrypted-data-root --recovery-public-key=KEY [--no-tpm2]] [--no-outbound-limits] [--keep-root-login] [--no-slim|--slim] [OUTBOUND FIGURES]  # One-time: set up bare-metal server
#                       --encrypted-data-root: the data root on a LUKS2 volume, its key sealed to the recovery key
#                       --no-tpm2: a TPM2 chip never opens it; every boot asks for the key
#                       whose public half KEY is (specs/hosted_data_promise_disk_encryption.md)
#                       Postgres, the mail queue and rspamd keep their data on the host's data root, /srv/joinery
#   ./install.sh site SITENAME [DOMAIN] [PORT]      # Create a site (auto-generates password)
#   ./install.sh list                                # List existing sites
#   ./install.sh site-limits SITENAME [--memory=SIZE] [--cpus=N] [--disk=SIZE]  # Change a site's limits, no rebuild
#
# Global Options:
#   -y, --yes     Auto-accept all prompts (non-interactive mode)
#   -q, --quiet   Suppress most output, show only errors and final status
#
# Site Options:
#   --admin-email=EMAIL    Address for the site's admin account (default none: it signs in as admin)
#   --activate THEME       Set active theme after installation
#   --with-test-site       Create companion test site (bare-metal only)
#   --management-node=URL  Have the site's agent ask to join that management node
#                          (a request its operator approves; nothing is enrolled here)
#   --no-ssl               Skip automatic SSL certificate setup
#   --themes               Download themes/plugins from distribution server
#   --upgrade-server=URL   Override default distribution server
#
# Database access:
#   No database password is asked for or kept. root signs in to PostgreSQL as
#   postgres over the local socket by who it is (peer), and each site connects
#   as its own role, whose password is in its Globalvars_site.php.
#   --password-file and POSTGRES_PASSWORD= are accepted and not used.
#
# SSL Behavior:
#   SSL is automatically configured when a domain name is provided (not localhost/IP).
#   DNS must point to this server for SSL setup to succeed.
#   Use --no-ssl to skip SSL setup.
#
# Examples:
#   sudo ./install.sh site mysite mysite.com 8080
#
#   # Skip SSL setup
#   sudo ./install.sh site mysite mysite.com --no-ssl
#
# See INSTALL_README.md for complete documentation.

set -e  # Exit on error
set +H  # Disable history expansion (prevents ! in passwords from being interpreted)

# The tree, the container build context and the folders made here are read by
# www-data; a caller's restrictive umask (077) made them root-only. Secret files
# are given their own modes where they are written.
umask 022

# A start that is not a login (a systemd unit, cron, cloud-init) leaves HOME
# unset, and Composer refuses to run without it: the running account's home
# stands in, for this script and every one it runs.
if [ -z "${HOME:-}" ]; then
    HOME="$(getent passwd "$(id -un)" | cut -d: -f6)"
    export HOME="${HOME:-/root}"
fi

# Every apt call this script makes must be answerable without a terminal.
# Set once, globally, so a new apt line cannot reintroduce a debconf prompt
# mid-install (iptables-persistent asked "Save current IPv4 rules?" on every
# non-interactive run before this was global).
export DEBIAN_FRONTEND=noninteractive

# Get the directory where this script is located
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Which engine runs this host's sites (_site_engine.sh, specs/site_container_engine.md
# D7): the site and host paths call it through site_engine. Every tree that carries
# install.sh carries the helper beside it (the release, the base image's build, the
# agent's support bundle); were one ever without it, it answers Docker only where
# the site container engine is not installed, and refuses every engine call where
# it is, rather than sending them to Docker (B11).
if [ -f "$SCRIPT_DIR/_site_engine.sh" ]; then
    . "$SCRIPT_DIR/_site_engine.sh"
else
    site_engine_is_podman() { [ -L "${SITE_ENGINE_ROOT:-${JOINERY_SITE_ENGINE_ROOT:-}}/usr/local/lib/joinery-site-engine/current" ] || [ -e "${SITE_ENGINE_ROOT:-${JOINERY_SITE_ENGINE_ROOT:-}}/usr/local/lib/joinery-site-engine/current" ]; }
    site_engine_kind() {
        if site_engine_is_podman; then
            echo "install.sh: this machine's sites run on the site container engine, and there is no _site_engine.sh beside $SCRIPT_DIR/install.sh; nothing was done" >&2
            return 1
        fi
        echo docker
    }
    site_engine() { local kind; kind="$(site_engine_kind)" || return 1; command "$kind" "$@"; }
    site_engine_image() { printf '%s\n' "${1#localhost/}"; }
    site_engine_bin() { site_engine_kind; }
fi
# A build on the site engine never trusts the layer cache (a second site's build
# reused the first site's layers, build arguments and all) and keeps the health
# check, which only the Docker image format carries (D6). It names the hook
# folders the engine's containers.conf lists (install_site_engine.sh), which
# podman build does not read from there (B25).
site_engine_build_flags() {
    if site_engine_is_podman; then
        printf '%s\n' --format docker --no-cache \
            --hooks-dir /usr/share/containers/oci/hooks.d --hooks-dir /etc/containers/oci/hooks.d
    fi
}

#==============================================================================
# GLOBAL CONSTANTS
#==============================================================================

# joinery-base image tag. Bump when Dockerfile.base or do_server_setup changes
# (Ubuntu version, PHP version, new apt packages, new system config, etc.).
# After bumping: run './install.sh build-base' on each host, then rebuild sites.
BASE_IMAGE_VERSION="2.3"

# The Composer every new server gets. Raise both together: the sha256 is the one
# getcomposer.org lists for the version, and its GitHub release says the same.
COMPOSER_VERSION="2.11.4"
COMPOSER_SHA256="564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de"

# What an older `install.sh server` left: the postgres role's password, root-only.
# Nothing reads it for a new install (the role has no password; root signs in by
# peer). host_housekeeping.sh deletes it once the machine is switched over.
POSTGRES_PASSWORD_RECORD="/root/.joinery_postgres_password"

# Everything _site_init.sh reads from the environment. On bare metal these are
# simply inherited; on Docker they are written to a root-only file put into the
# container before it starts (do_site_docker), because a host-side export never
# reaches first boot. _site_init.sh reads that file and deletes it: nothing of
# it is the container's environment.
SITE_INIT_ENV_INPUTS=(
    JOINERY_ADMIN_EMAIL JOINERY_ADMIN_PASSWORD JOINERY_ADMIN_PASSWORD_SHOWN JOINERY_INSTALL_BUNDLE
    JOINERY_ADMIN_FIRST_NAME JOINERY_ADMIN_LAST_NAME JOINERY_ADMIN_TIMEZONE
    JOINERY_DNS_CREDENTIAL
    JOINERY_MAIL_API_KEY JOINERY_MAIL_PROVIDER JOINERY_MAIL_FROM
    JOINERY_BACKUP_BUCKET JOINERY_BACKUP_KEY_ID JOINERY_BACKUP_KEY
    JOINERY_BACKUP_PROVIDER JOINERY_BACKUP_REGION JOINERY_BACKUP_ENDPOINT
    JOINERY_OUTBOUND_NOTICE_GB JOINERY_NO_MAIL_SERVER JOINERY_NO_MANAGER_BACKUPS
    JOINERY_SERVICES_URL JOINERY_MAIL_HOSTNAME
)

# The folder do_site_docker writes a container's first boot inputs in (the admin
# password and keys among them) is removed on every way out of this script: the
# ways do_site_docker writes, and the script's exit, whatever caused it.
FIRST_BOOT_STAGE=""
first_boot_stage_drop() {
    [ -z "$FIRST_BOOT_STAGE" ] || rm -rf "$FIRST_BOOT_STAGE"
    FIRST_BOOT_STAGE=""
}

# This script's own version, read from the newest #VERSION header above rather
# than restated here, so the number the help text prints is the number the file
# actually carries. A second copy drifts the moment someone bumps the header.
INSTALLER_VERSION="$(sed -n 's/^#VERSION \([0-9][0-9.]*\).*/\1/p' "${BASH_SOURCE[0]}" | head -1)"
[ -n "$INSTALLER_VERSION" ] || INSTALLER_VERSION="unknown"

#==============================================================================
# GLOBAL FLAGS (parsed before command dispatch)
#==============================================================================

ASSUME_YES=0      # -y/--yes: Auto-accept all prompts (never deletes volumes on its own)
WIPE_DATA=0       # --wipe-data: Also delete data volumes when removing an existing container (requires -y)
ALLOW_DOWNGRADE=0 # --allow-downgrade: Rebuild a site even when the archive's code is older than what it is running
QUIET_MODE=0      # -q/--quiet: Suppress most output
CLOUDFLARE_PROXY=0  # Set to 1 if domain is behind Cloudflare proxy
SSL_DEFERRED=0      # Set to 1 when DNS wasn't ready, so the closing summary can say so
SSH_ROOT_LOGIN=""        # Set by derive_ssh_access: prohibit-password, no, or empty (leave as is)
SSH_REACHABLE_ACCOUNT="" # Set by derive_ssh_access: the account that keeps access
SSH_SEALED=0             # Set by derive_ssh_access: 1 when SSH login is turned off for every account
SLIM=auto                # server, docker: a new machine loses what a server does not use; --no-slim (no)
                         # keeps every package, --slim (yes) slims a machine that is already set up
KEEP_ROOT_LOGIN=0        # --keep-root-login (server, docker): the older root-login rules, not SSH off for everyone

# --memory=SIZE: the memory budget for a site container, in Docker's own syntax
# (512m, 2g). Empty means unlimited, which is Docker's default and stays the
# default here — a limit that arrives uninvited OOM-kills a site that was
# fitting fine. It is worth setting on any host running more than one
# container: it is the only thing that tells a container how much of a shared
# host is actually its own, and PostgreSQL's memory is sized from it at start
# (Dockerfile.template CMD -> sysadmin_tools/tune_postgres_memory.sh). Without
# it that sizing is skipped and PostgreSQL keeps its packaged settings.
# A rebuild without the flag keeps the budget the site's run spec records
# (_site_run_spec.sh); --memory=none lifts it.
CONTAINER_MEMORY=""
CONTAINER_MEMORY_GIVEN=0

# --cpus=N: a hard ceiling in cores (1.0 is at most one core). Empty means
# none. Sharing under load needs no flag: Docker gives every container equal
# weight, so a busy host divides its CPU between the sites that want it.
# PostgreSQL's parallel workers follow the ceiling (tune_postgres_memory.sh
# reads cpu.max).
CONTAINER_CPUS=""
CONTAINER_CPUS_GIVEN=0

# --pids-limit=N: a ceiling on the container's processes and threads, so a
# fork bomb stops there instead of filling the host's process table. A new
# site gets 512: an idle site runs 54 to 75 processes and threads (docker-prod
# and a fresh site, 2026-10-05), and Apache, PHP-FPM and PostgreSQL at their
# packaged maximums stay under it.
# Below the floor a site could not start at all. Both, like --memory, are
# recorded in the run spec, so a rebuild keeps them; none lifts either.
CONTAINER_PIDS=""
CONTAINER_PIDS_GIVEN=0
CONTAINER_PIDS_DEFAULT=512
CONTAINER_PIDS_FLOOR=128

# --disk=SIZE: the site's disk allowance (4G), over all of its volumes but
# backups and deploy, on a multi-tenant host (install.sh docker --multi-tenant:
# its data root holds the allowances, docker_disk_pool.sh). Refused on any
# other host: a cap that silently does nothing is worse than none. Kept in the
# run spec like --memory; none lifts it.
CONTAINER_DISK=""
CONTAINER_DISK_GIVEN=0

# --outbound-ceiling=MBIT|off, --outbound-conn-rate=N, --outbound-conn-burst=N,
# --outbound-open-conns=N: the outbound limits' figures (outbound_limits.sh,
# specs/node_outbound_and_transfer.md WP5). On docker and server they are the
# machine's own, written to /etc/joinery/outbound_limits.json; on site, that
# container site's own, kept in its run spec as --memory is: a rebuild without
# the flag keeps the figure, and default takes it back to the machine's. None
# given: the built-in figures (200 Mbit/s; 20 a second, bursts to 100; 256
# open), so an owner who never thinks about bandwidth is protected anyway.
# Held as the flags outbound_limits.sh takes.
OUTBOUND_FIGURE_ARGS=()
# --outbound-notice-gb=N (site): the monthly notice setting's figure
# (outbound_monthly_notice_gb), a site setting rather than a limit.
OUTBOUND_NOTICE_GB=""
# --no-mail-server (server, site): this bare-metal machine gets no mail server
# of its own (no Postfix, no rspamd, port 25 never opened). Its site receives
# through a relay and says so in its config (local_mail_server = none).
NO_MAIL_SERVER=0
# --no-manager-backups (site): the management node this site joins keeps no
# backup storage for it (a site on its buyer's own cloud account, bought
# without our backups). The site then offers its owner the ordinary choice of
# where backups go, instead of saying its management node takes them
# (manager_backups = none).
NO_MANAGER_BACKUPS=0
# --services-url=URL (site): the Joinery deployment this site buys email and
# backup storage from (services_url). A management node that sells them names
# itself, so the site's Connect button goes to the store that built it.
SERVICES_URL=""
# --mail-hostname=NAME (site): the name this site's own mail server receives
# at (mailbox_mail_hostname). Named at the build, the site's DNS list carries
# its MX record from the start. Not for a site with no mail server of its own.
MAIL_HOSTNAME=""

# Takes one outbound figure flag into OUTBOUND_FIGURE_ARGS, refusing a value
# that is not one in plain words. 1 when ARG is not such a flag.
consume_outbound_flag() {  # ARG
    local name value kind
    # The management node that creates the machine says so (JobCommandBuilder):
    # the figures are its, and each site's settings page sends the admin to it.
    if [ "$1" = "--outbound-set-by=plane" ]; then
        OUTBOUND_FIGURE_ARGS+=("--by=plane")
        return 0
    fi
    case "$1" in
        --outbound-ceiling=*)    name=ceiling;    kind=ceiling ;;
        --outbound-conn-rate=*)  name=conn-rate;  kind=count ;;
        --outbound-conn-burst=*) name=conn-burst; kind=count ;;
        --outbound-open-conns=*) name=open-conns; kind=count ;;
        *) return 1 ;;
    esac
    value="${1#*=}"
    if [ "$kind" = ceiling ]; then
        [[ "$value" == off || "$value" == default || "$value" =~ ^[1-9][0-9]{0,5}$ ]] \
            || { print_error "--outbound-ceiling=${value} is not a speed ceiling: a whole number of Mbit/s (200), off, or default"; exit 1; }
    else
        [[ "$value" == default || "$value" =~ ^[1-9][0-9]{0,6}$ ]] \
            || { print_error "--outbound-${name}=${value} is not a figure: a whole number (20), or default"; exit 1; }
    fi
    OUTBOUND_FIGURE_ARGS+=("--${name}=${value}")
}

# Global flags are honoured wherever they appear: `install.sh docker -y` and
# `install.sh -y docker` mean the same thing. Subcommands route stray
# arguments through here; returns 1 for anything that is not a global flag so
# the caller can stop with a message rather than silently discard it.
# The names of installed packages matching each dpkg pattern given, one a line.
slim_installed() {
    dpkg-query -W -f='${db:Status-Abbrev} ${Package}\n' "$@" 2>/dev/null | awk '$1 == "ii" { print $2 }' | sort -u
}

# Everything a slimming purge may take: the packages slim_os names, and what
# only they needed on Ubuntu's server image. A purge that would take anything
# else does not run. apt removes what depends on a purged package without
# asking (boto3 takes awscli; the firmware takes any other kernel's update
# package), and --auto-remove takes whatever else the machine no longer
# needs, so the list is read from a simulation first.
SLIM_MAY_GO='^(linux-firmware.*|firmware-sof-signed|linux-generic|linux-image-generic|linux-headers-.*|linux-libc-dev|amd64-microcode|intel-microcode|thermald|upower|libupower-glib.*|usbmuxd|libimobiledevice.*|libusbmuxd.*|libplist.*|bpfcc-tools|bpftrace|bpftool|python3-bpfcc|libbpfcc.*|python3-netaddr|ieee-data|libc6-dev|libc-dev-bin|libcrypt-dev|manpages-dev|rpcsvc-proto|libclang.*|libllvm.*|ubuntu-kernel-accessories|snapd|fwupd.*|libfwupd.*|linux-perf|linux-tools-.*|libdebuginfod.*|python3-boto3|python3-botocore|python3-s3transfer|python3-jmespath|python3-dateutil|python3-six|sos|python3-pexpect|python3-ptyprocess|python3-magic|libmagic1.*|libmagic-mgc)$'

# Purge the installed packages among the patterns given, and what only they
# needed, when the simulation takes nothing outside SLIM_MAY_GO. Never fails
# the install: a group that will not go is said, with what stopped it, and kept.
slim_purge() {  # WHAT PATTERN...
    local what="$1" pkgs would other; shift
    pkgs="$(slim_installed "$@")"
    [ -n "$pkgs" ] || return 0
    # shellcheck disable=SC2086
    would="$(DEBIAN_FRONTEND=noninteractive apt-get -s purge --auto-remove $pkgs 2>/dev/null | awk '$1 == "Purg" || $1 == "Remv" { print $2 }' | sort -u)"
    if [ -z "$would" ]; then
        print_warning "Could not work out what removing ${what} would take; it stays"
        return 0
    fi
    other="$(printf '%s\n' "$would" | grep -Ev "$SLIM_MAY_GO" | tr '\n' ' ' | sed 's/ $//')"
    if [ -n "$other" ]; then
        print_info "Kept: ${what}. Removing it would also remove ${other}"
        return 0
    fi
    # shellcheck disable=SC2086
    if DEBIAN_FRONTEND=noninteractive apt-get purge -y -qq --auto-remove $pkgs > /dev/null 2>&1; then
        print_info "Removed: ${what}"
    else
        print_warning "Could not remove ${what}; it stays"
    fi
}

# A machine nothing of Joinery's is on yet: no data root, no site, no
# container engine. Slimming is for that machine. One that already serves is
# its owner's, and is slimmed only when asked (--slim).
slim_new_machine() {
    local rc=0
    [ -f "$SCRIPT_DIR/joinery_data_root.sh" ] || return 1
    bash "$SCRIPT_DIR/joinery_data_root.sh" check > /dev/null 2>&1 || rc=$?
    [ "$rc" -eq 2 ] || return 1
    [ -z "$(ls -d /var/www/html/*/public_html 2>/dev/null | head -n 1)" ] || return 1
    ! command -v docker > /dev/null 2>&1 && ! command -v dockerd > /dev/null 2>&1 && ! command -v podman > /dev/null 2>&1
}

# Ubuntu's server image carries what a server never uses: firmware for
# hardware a virtual machine does not have, kernel headers, snap, a firmware
# updater. Measured on a new 26.04 machine: 2.6 GiB before, 1.2 GiB after. Run
# before anything is installed, so the install has the room. --no-slim keeps
# everything; --slim slims a machine that is not new.
#
# The order matters. linux-firmware is a dependency of linux-image-generic,
# the package through which kernel updates arrive; removing the firmware alone
# removes that too and the kernel is never updated again. linux-image-virtual
# is the same kernel without the firmware, so it goes in first, and the
# firmware is left alone if it did not.
slim_os() {
    if [ "$SLIM" = "no" ]; then
        print_info "Ubuntu keeps every package it came with (--no-slim)"
        return 0
    fi
    # A container (the base image's build) has no kernel or firmware of its own.
    if [ -f /.dockerenv ] || [ -f /run/.containerenv ] || systemd-detect-virt --quiet --container 2>/dev/null; then return 0; fi
    command -v apt-get > /dev/null 2>&1 && command -v dpkg-query > /dev/null 2>&1 || return 0
    if [ "$SLIM" != "yes" ] && ! slim_new_machine; then
        print_info "Ubuntu's packages are left as they are: this machine is already set up (--slim removes what a server does not use)"
        return 0
    fi
    print_step "Removing the parts of Ubuntu a server does not use (--no-slim keeps them)..."
    local before after
    before=$(df -BM --output=used / 2>/dev/null | tail -n 1 | tr -dc '0-9')
    if systemd-detect-virt --quiet --vm 2>/dev/null; then
        if [ -n "$(slim_installed linux-image-generic)" ]; then
            apt_update -qq > /dev/null 2>&1 || true
            if DEBIAN_FRONTEND=noninteractive apt-get install -y -qq linux-image-virtual > /dev/null 2>&1 \
                && [ -n "$(slim_installed linux-image-virtual)" ]; then
                slim_purge "hardware firmware (a virtual machine has none of that hardware)" \
                    linux-generic linux-image-generic 'linux-firmware*' firmware-sof-signed
            else
                print_warning "Ubuntu's virtual-machine kernel package could not be installed; the hardware firmware stays"
            fi
        elif [ -n "$(slim_installed linux-image-virtual)" ] || [ -z "$(slim_installed 'linux-image-*')" ]; then
            # Kernel updates do not come through the firmware's package here.
            slim_purge "hardware firmware (a virtual machine has none of that hardware)" 'linux-firmware*' firmware-sof-signed
        fi
        # Kernel headers are for building kernel modules; kept where one is built.
        if [ -z "$(ls -A /var/lib/dkms 2>/dev/null)" ]; then
            slim_purge "kernel headers" linux-headers-generic linux-headers-virtual 'linux-headers-*'
        fi
        slim_purge "the firmware updater" fwupd
    else
        print_info "This is not a virtual machine: its hardware firmware and kernel headers stay"
    fi
    # snap, only where snap itself says nothing is installed: a snapd that is
    # down or still starting answers nothing too, and purging it deletes every
    # snap and its data.
    local snaps
    if [ -n "$(slim_installed snapd)" ] && snaps="$(snap list 2>/dev/null)" \
        && [ -z "$(printf '%s\n' "$snaps" | sed 1d)" ] \
        && [ -z "$(ls /var/lib/snapd/snaps/*.snap 2>/dev/null | head -n 1)" ]; then
        slim_purge "snap (no snap is installed)" snapd
    fi
    slim_purge "kernel tracing tools and Amazon libraries" linux-perf 'linux-tools-*' python3-boto3 python3-botocore sos
    apt-get clean > /dev/null 2>&1 || true
    after=$(df -BM --output=used / 2>/dev/null | tail -n 1 | tr -dc '0-9')
    if [ -n "$before" ] && [ -n "$after" ] && [ "$before" -gt "$after" ]; then
        print_success "Ubuntu slimmed: $(( before - after )) MB freed"
    else
        print_success "Ubuntu slimmed: nothing more to remove"
    fi
    return 0
}

# A small machine's memory, before anything is installed. Swap first: it is
# compressed memory (host_swap.sh, which housekeeping runs again at the end),
# and the install is when a small machine needs it. Then a warning under 1 GB
# and never a refusal: Joinery is tested from 1 GB, and a smaller machine may
# well finish.
early_memory() {
    if [ -f /.dockerenv ] || [ -f /run/.containerenv ] || systemd-detect-virt --quiet --container 2>/dev/null; then return 0; fi
    local mem_mb swap_mb
    mem_mb=$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo 2>/dev/null)
    swap_mb=$(awk '/^SwapTotal:/ { print int($2 / 1024) }' /proc/meminfo 2>/dev/null)
    if [ "${swap_mb:-0}" -eq 0 ] && [ -f "$SCRIPT_DIR/host_swap.sh" ]; then
        print_step "Turning swap on for the install (compressed memory)..."
        if bash "$SCRIPT_DIR/host_swap.sh" > /dev/null 2>&1; then
            print_success "Swap: compressed memory (zram)"
        else
            print_warning "Swap could not be turned on yet; the install goes on without it"
        fi
    fi
    # A "1 GB" machine reports about 950 MB.
    if [ -n "$mem_mb" ] && [ "$mem_mb" -lt 900 ]; then
        print_warning "This machine has ${mem_mb} MB of memory. Joinery is tested from 1 GB."
        print_warning "The install goes on. If it stops with 'Killed', or a step fails for no reason it gives, the machine ran out of memory: use one with 1 GB or more."
    fi
    return 0
}

consume_global_flag() {
    case "$1" in
        -y|--yes) ASSUME_YES=1 ;;
        -q|--quiet) QUIET_MODE=1 ;;
        *) return 1 ;;
    esac
}

#==============================================================================
# HELPER FUNCTIONS (from docker_install_master.sh)
#==============================================================================

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color
[ -t 1 ] && [ -t 2 ] || { RED=''; GREEN=''; YELLOW=''; BLUE=''; CYAN=''; NC=''; }  # colours only on a terminal

print_header() {
    [ "$QUIET_MODE" -eq 1 ] && return
    echo ""
    echo -e "${BLUE}═══════════════════════════════════════════════════════════════${NC}"
    echo -e "${BLUE}  $1${NC}"
    echo -e "${BLUE}═══════════════════════════════════════════════════════════════${NC}"
    echo ""
}

print_step() {
    [ "$QUIET_MODE" -eq 1 ] && return
    echo -e "${GREEN}[STEP]${NC} $1"
}

print_info() {
    [ "$QUIET_MODE" -eq 1 ] && return
    echo -e "${BLUE}[INFO]${NC} $1"
}

# The site agent's key, for the plane that built this machine. The agent stages its
# key a moment after it starts and the join is lodged; agent_control.php
# --status prints it as "key fingerprint:" in groups of four. Waits up to 90
# seconds, prints SITE_AGENT_KEY=<16 hex> when it appears, nothing when it does
# not. A missing line only costs the automation of that join, never the install.
# Arguments: the command that runs agent_control.php --status.
emit_site_agent_key() {
    local waited=0 line key
    while [ "$waited" -lt 90 ]; do
        line=$("$@" 2>/dev/null | grep -i '^ *key fingerprint:' | head -1) || line=""
        key=$(printf '%s' "$line" | sed 's/^[^:]*://; s/[[:space:]]//g' | tr 'A-F' 'a-f')
        if grep -Eq '^[0-9a-f]{16}$' <<< "$key"; then
            echo "SITE_AGENT_KEY=$key"
            return 0
        fi
        sleep 5
        waited=$((waited + 5))
    done
    return 0
}

print_warning() {
    # Warnings always shown (even in quiet mode)
    echo -e "${YELLOW}[WARN]${NC} $1"
}

# apt-get update, tried up to four times 30 seconds apart. A mirror mid-sync
# serves an index whose size does not match its Release file ("Mirror sync in
# progress?"), apt fails the whole update, and it clears within minutes.
apt_update() {
    local attempt
    for attempt in 1 2 3 4; do
        apt-get update "$@" && return 0
        [ "$attempt" -lt 4 ] || break
        print_warning "apt-get update failed (attempt ${attempt} of 4); retrying in 30 seconds"
        sleep 30
    done
    return 1
}

print_error() {
    # Errors always shown (even in quiet mode)
    echo -e "${RED}[ERROR]${NC} $1"
}

print_success() {
    [ "$QUIET_MODE" -eq 1 ] && return
    echo -e "${GREEN}[OK]${NC} $1"
}

# Final summary output (always shown, even in quiet mode)
print_final() {
    echo -e "$1"
}

#==============================================================================
# ADMIN CREDENTIAL REPORTING
#==============================================================================

# _site_init.sh gives every fresh site its own admin password and, unless the
# password was supplied through JOINERY_ADMIN_PASSWORD, writes it to
# config/admin_credentials.txt. Surface it here so the operator does not have to
# know the file exists.
#
# $1 = path to the credentials file
# $2 = optional command for reading it (default cat; docker sites need docker exec)
# $3 = optional command to show the operator for re-reading it later
# A site install stops a running container before its port check. Until that
# container is removed, any way out of the run (an answered n, a refusal)
# starts it again, so the site is left as it was found.
restart_site_stopped_for_port_check() {
    local name="${STOPPED_FOR_PORT_CHECK:-}"
    [ -n "$name" ] || return 0
    STOPPED_FOR_PORT_CHECK=""
    if site_engine start "$name" > /dev/null 2>&1 5>&-; then
        print_info "$name started again"
    else
        print_error "$name could not be started again: $(site_engine_kind) start $name"
    fi
}

# What _site_init.sh wrote when it could not give the admin account a password
# (config/admin_password_not_set, one line: the reason), or nothing.
#
# $1 = path to the credentials file (the marker sits beside it)
# $2 = command prefix to read it (default: cat; pass "docker exec NAME cat")
admin_password_not_set_reason() {
    local reader="${2:-cat}"
    $reader "$(dirname "$1")/admin_password_not_set" 2>/dev/null | head -n 1 || true
}

# The last word of an install whose admin account has no password: it failed.
#
# $1 = the reason (admin_password_not_set_reason); empty returns at once
fail_install_admin_password_not_set() {
    [ -n "$1" ] || return 0
    print_error "The install did not finish: no admin password was set ($1)."
    if [ -n "${NEW_SITE_CLEANUP_NAME:-}" ]; then
        # A new site that did not finish is removed whole on the way out.
        print_error "The new site is being removed, as one that did not finish is. Run this install again once the reason above is put right."
    else
        print_error "The admin account is locked, so nobody can sign in. Run this install again: it tries once more."
    fi
    exit 1
}

print_admin_login() {
    local cred_path="$1"
    local reader="${2:-cat}"
    local show_cmd="${3:-cat $cred_path}"
    local password=""
    local email=""

    password=$($reader "$cred_path" 2>/dev/null | grep '^Password: ' | cut -d' ' -f2- || true)
    local refused=""
    email=$($reader "$cred_path" 2>/dev/null | grep '^Email: ' | cut -d' ' -f2- | sed 's/^ *//' || true)
    refused=$($reader "$cred_path" 2>/dev/null | grep '^The address asked for was not set' || true)
    # The address asked for is the account's only when the site did not refuse it
    # (_site_init.sh records a refusal in the credentials file).
    [ -n "$email" ] || [ -n "$refused" ] || email="${JOINERY_ADMIN_EMAIL:-}"

    local not_set=""
    not_set="$(admin_password_not_set_reason "$cred_path" "$reader")"
    if [ -n "$not_set" ]; then
        # Nothing was set, the address included: name no login that does not work.
        local tool_run="${reader% cat}"
        [ "$reader" = "cat" ] && tool_run="" || tool_run="${tool_run/ exec / exec -it } "
        echo -e "Admin login: ${RED}no admin password was set${NC}"
        echo "  $not_set"
        if [ -n "${NEW_SITE_CLEANUP_NAME:-}" ]; then
            # This run removes a new site that did not finish: no command for a site about to be gone.
            echo "  The new site is removed at the end of this run. Run this install again once the reason is put right."
        else
            echo "  The admin account is locked: nobody can sign in until it has a password."
            echo "  Run this install again, which tries once more, or set one by hand:"
            echo -e "  ${BLUE}sudo ${tool_run}php $(dirname "$(dirname "$cred_path")")/maintenance_scripts/sysadmin_tools/reset_admin_password.php --user-id=1${NC}"
        fi
        echo ""
        print_services_outcome "$(dirname "$cred_path")/install_services.txt" "$reader"
        return 0
    fi

    echo "Admin login:"
    echo -e "  Username: ${YELLOW}admin${NC}"
    if [ -n "$email" ]; then
        echo -e "  Email:    ${YELLOW}${email}${NC}"
    fi
    if [ -n "$refused" ]; then
        echo -e "  ${YELLOW}${refused}${NC}"
    fi
    if [ -n "$password" ]; then
        # The password already lives in the credentials file, so printing it
        # here buys nothing and costs a working login sitting in the install
        # log — which is exactly the file that gets tailed, shipped to a ticket
        # and pasted into chat. Point at the file instead; the operator is one
        # command away from it, and that command needs root.
        echo -e "  Password: ${YELLOW}stored in ${cred_path}${NC}"
        echo ""
        echo "You will be asked to choose a new password at first sign-in."
        echo -e "To read it: ${BLUE}sudo ${show_cmd}${NC}"
    else
        echo -e "  Password: ${YELLOW}the one supplied at install time${NC}"
    fi
    echo ""
    print_services_outcome "$(dirname "$cred_path")/install_services.txt" "$reader"
}

# What _site_init.sh did with the optional services it was handed (its
# config/install_services.txt: mail=, backup=, dns_credential=, plugins=, themes=, each done:,
# failed: or skipped:), and the email first-task notice when email is not
# done. A failed service names what the setup wizard will ask for again.
#
# $1 = path to the services file
# $2 = optional command for reading it (docker sites need docker exec)
print_services_outcome() {
    local services_path="$1"
    local reader="${2:-cat}"
    local mail_outcome="" backup_outcome="" plugins_outcome="" themes_outcome=""
    themes_outcome=$($reader "$services_path" 2>/dev/null | sed -n 's/^themes=//p' | head -1 || true)
    mail_outcome=$($reader "$services_path" 2>/dev/null | sed -n 's/^mail=//p' | head -1 || true)
    backup_outcome=$($reader "$services_path" 2>/dev/null | sed -n 's/^backup=//p' | head -1 || true)
    plugins_outcome=$($reader "$services_path" 2>/dev/null | sed -n 's/^plugins=//p' | head -1 || true)

    case "$mail_outcome" in
        done:*)
            echo -e "Email:   ${GREEN}${mail_outcome#done: }${NC}"
            echo "         The setup wizard will ask you to confirm a test message arrived."
            ;;
        failed:*)
            echo -e "Email:   ${RED}NOT set up${NC} — ${mail_outcome#failed: }"
            echo "         The setup wizard will ask for the key again."
            ;;
    esac
    case "$backup_outcome" in
        done:*)
            echo -e "Backups: ${GREEN}${backup_outcome#done: }${NC}"
            echo "         The setup wizard will ask you to create the recovery key that turns them on."
            ;;
        failed:*)
            echo -e "Backups: ${RED}bucket NOT set${NC} — ${backup_outcome#failed: }"
            echo "         The setup wizard will ask for the bucket again."
            ;;
    esac
    case "$plugins_outcome" in
        failed:*)
            echo -e "Plugins: ${RED}NOT all installed${NC} — ${plugins_outcome#failed: }"
            ;;
    esac
    case "$themes_outcome" in
        failed:*)
            echo -e "Themes:  ${RED}NOT installed${NC} — ${themes_outcome#failed: }"
            ;;
    esac
    if [ -n "$mail_outcome$backup_outcome$plugins_outcome$themes_outcome" ]; then
        echo ""
    fi
    case "$mail_outcome" in
        done:*) ;;
        *) print_email_setup_notice ;;
    esac
}

# Configuring an email provider is the first task on any new deployment, and
# the one that decides whether a forgotten password is a nuisance or a locked
# door. Said whenever email was not set up during the install rather than
# only when it looks unconfigured: a detection rule that guesses wrong is
# worse than one extra line for an admin who has already done it.
print_email_setup_notice() {
    echo -e "${YELLOW}First task: set up email${NC}"
    echo -e "  ${BLUE}$(site_scheme "$DOMAIN_NAME")://${DOMAIN_NAME}/admin/admin_settings_email${NC}"
    echo ""
    echo "  This site cannot send mail until you name a provider, and password reset"
    echo "  is how you get back in if the admin password is ever lost. Most hosts"
    echo "  block outbound port 25, so a mail server on this machine will not deliver."
    echo ""
}

#==============================================================================
# SSH ACCESS DERIVATION
#==============================================================================

# Does this run keep SSH login? --keep-root-login says so. So does a server a
# management node made whose first boot kept root key login: its first boot
# writes 00-joinery-agent-managed.conf and root's keys BEFORE it runs this
# script (site_first_boot.sh), and DenyUsers below would lock those keys out,
# since every file's DenyUsers adds up and none outranks another. Read here,
# not passed as a flag, so it holds when an older management node installs
# this archive. SSHD_ETC is the gate's fixture; nothing in production sets it.
ssh_login_kept() {
    [ "$KEEP_ROOT_LOGIN" -eq 1 ] && return 0
    local managed="${SSHD_ETC:-/etc/ssh}/sshd_config.d/00-joinery-agent-managed.conf"
    [ -f "$managed" ] \
        && grep -qiE '^[[:space:]]*PermitRootLogin[[:space:]]+(prohibit|without)-password[[:space:]]*$' "$managed"
}

# Is root without a password (locked, or none set)? The usual case on images
# that sign in by key only; there the provider's console does not log in
# either. Unknown counts as having one. ROOT_PASSWD_STATUS is the gate's fixture.
root_has_no_password() {
    local st="${ROOT_PASSWD_STATUS:-$(passwd -S root 2>/dev/null | awk '{print $2}')}"
    [ "$st" = "L" ] || [ "$st" = "LK" ] || [ "$st" = "NP" ]
}

# install.sh server and install.sh docker, before anything else: say that SSH
# login goes off at the end, and at a terminal go on only on Confirm. Not
# shown where nothing is turned off (ssh_login_kept, a container). With -y or
# no terminal the note is printed and the run goes on.
confirm_sealed_install() {
    is_docker && return 0
    ssh_login_kept && return 0
    echo ""
    echo -e "${YELLOW}NOTE: Joinery is intended to have the entire OS to itself and to run sealed.${NC}"
    echo "At the end of the install, ssh login to this Linux OS will be disabled."
    if root_has_no_password; then
        echo "Root has no password on this machine, so its console will not let you in either."
    fi
    echo "To keep ssh login, stop here and run the install again with --keep-root-login."
    if [ "$ASSUME_YES" -eq 1 ] || [ ! -t 0 ]; then
        echo ""
        return 0
    fi
    local answer=""
    read -r -p "Type 'Confirm' to continue. " answer || true
    echo ""
    if [ "${answer,,}" != "confirm" ]; then
        print_error "Nothing was changed. To install and keep SSH login, run again with --keep-root-login."
        exit 1
    fi
}

# Work out what SSH login becomes once the server is hardened, without
# creating any account. Sets:
#
#   SSH_ROOT_LOGIN         prohibit-password | no | "" (leave it as it is)
#   SSH_REACHABLE_ACCOUNT  who keeps access (informational)
#   SSH_SEALED             1 when SSH login is turned off for every account
#
# The default is SSH login off for everyone: root and every other account, by
# password or by key, the account this run was started from with sudo
# included. confirm_sealed_install said so before anything ran. The
# provider's web console is not SSH and still logs in where root has a
# password.
#
# A run that keeps SSH login (ssh_login_kept) follows the older rules:
#
#   1. Root holds keys in /root/.ssh/authorized_keys - root keeps key login and
#      loses password login (prohibit-password).
#   2. Running under sudo from an ordinary account - root login is turned off.
#   3. Neither (root reached by password, no key) - the password is the only
#      way in, and root login is left as it is.
derive_ssh_access() {
    SSH_ROOT_LOGIN=""
    SSH_REACHABLE_ACCOUNT=""
    SSH_SEALED=0

    if ! ssh_login_kept; then
        SSH_ROOT_LOGIN="no"
        SSH_SEALED=1
        return 0
    fi

    local sudo_account=""
    if [ -n "${SUDO_USER:-}" ] && [ "$SUDO_USER" != "root" ]; then
        sudo_account="$SUDO_USER"
    fi

    # ROOT_AUTHORIZED_KEYS and SSHD_ETC are the gate's fixtures; nothing in
    # production sets them.
    if [ -s "${ROOT_AUTHORIZED_KEYS:-/root/.ssh/authorized_keys}" ]; then
        SSH_ROOT_LOGIN="prohibit-password"
        SSH_REACHABLE_ACCOUNT="root (its SSH keys)"
        print_info "Root holds SSH keys - root keeps key login, password login is turned off"
        return 0
    fi

    if [ -n "$sudo_account" ]; then
        SSH_ROOT_LOGIN="no"
        SSH_REACHABLE_ACCOUNT="$sudo_account"
        print_info "Running under sudo as '$sudo_account' - that account keeps its own SSH access"
        return 0
    fi

    echo ""
    print_warning "This run is not from a sudo account and root holds no SSH key, so root password login is the only way into this server."
    print_warning "It is being left enabled; fail2ban limits guessing."
    echo ""
    return 0
}

# install.sh server and install.sh docker: sshd's hardening, the same on a
# bare-metal server and a Docker host. Kept out of do_server_setup, which the
# joinery-base image build runs and hashes; an image has no sshd of its own.
configure_ssh_access() {
    if is_docker; then
        print_info "Docker detected - skipping SSH hardening"
        return 0
    fi
    print_step "Configuring SSH security..."
    local etc="${SSHD_ETC:-/etc/ssh}"
    cp "$etc/sshd_config" "$etc/sshd_config.backup"

    derive_ssh_access

    sed -i 's/#PubkeyAuthentication yes/PubkeyAuthentication yes/' "$etc/sshd_config"
    sed -i 's/#PermitEmptyPasswords no/PermitEmptyPasswords no/' "$etc/sshd_config"
    sed -i 's/PermitEmptyPasswords yes/PermitEmptyPasswords no/' "$etc/sshd_config"
    sed -i 's/#MaxAuthTries 6/MaxAuthTries 3/' "$etc/sshd_config"
    sed -i 's/#ClientAliveInterval 0/ClientAliveInterval 300/' "$etc/sshd_config"
    sed -i 's/#ClientAliveCountMax 3/ClientAliveCountMax 2/' "$etc/sshd_config"

    # The settings that can lock the operator out. Everything above is
    # applied unconditionally; these follow what derive_ssh_access found.
    #
    # sshd takes the FIRST value it reads for PermitRootLogin, and Ubuntu's
    # sshd_config includes sshd_config.d/*.conf at its top, so a provider's
    # drop-in outranks anything written in the main file. The settings go in
    # a drop-in that sorts first. Where sshd_config has no such Include they
    # go first in the main file, in a block between two comment lines of
    # their own: a line added at the end can fall inside a Match block, and
    # no comment shares a line with a setting, since words after DenyUsers *
    # could be read as more names. Every run takes its earlier block and
    # drop-in away before writing, so a later --keep-root-login run reopens
    # SSH. sshd -t checks the result before the restart, and a configuration
    # sshd refuses is put back as it was rather than left to lock anyone out.
    local dropin="$etc/sshd_config.d/00-joinery-root-login.conf"
    local begin='# joinery install: begin' end='# joinery install: end'
    local has_include=0 had_dropin=0 had_block=0
    local main_before dropin_before
    main_before="$(mktemp)"
    dropin_before="$(mktemp)"
    cp "$etc/sshd_config" "$main_before"
    if [ -f "$dropin" ]; then
        had_dropin=1
        cp "$dropin" "$dropin_before"
    fi
    grep -qE '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config\.d/\*\.conf' "$etc/sshd_config" && has_include=1
    # The block is this script's only when both of its lines are there, begin
    # before end. A begin line with no end after it (a hand edit, a write cut
    # short) is left alone: deleting from it would take the rest of the file.
    local begin_at end_at
    begin_at="$(grep -nxF "$begin" "$etc/sshd_config" | head -1 | cut -d: -f1)"
    end_at="$(grep -nxF "$end" "$etc/sshd_config" | head -1 | cut -d: -f1)"
    if [ -n "$begin_at" ] && [ -n "$end_at" ] && [ "$begin_at" -lt "$end_at" ]; then
        had_block=1
    elif [ -n "$begin_at" ] || [ -n "$end_at" ]; then
        print_warning "sshd_config holds half of this script's SSH login block (a '${begin}' or '${end}' line without the other); it is left as it is — remove it by hand"
    fi

    local settings=()
    [ -z "$SSH_ROOT_LOGIN" ] || settings+=("PermitRootLogin ${SSH_ROOT_LOGIN}")
    [ "$SSH_SEALED" -eq 0 ] || settings+=("DenyUsers *")

    [ "$had_block" -eq 0 ] || sed -i "${begin_at},${end_at}d" "$etc/sshd_config"
    rm -f "$dropin"
    if [ "${#settings[@]}" -gt 0 ]; then
        if [ "$has_include" -eq 1 ]; then
            install -d -m 755 "$etc/sshd_config.d"
            {
                echo '# Written by install.sh: SSH login after hardening.'
                printf '%s\n' "${settings[@]}"
            } > "$dropin"
            chmod 644 "$dropin"
        else
            local main_new
            main_new="$(mktemp)"
            {
                echo "$begin"
                printf '%s\n' "${settings[@]}"
                echo "$end"
                cat "$etc/sshd_config"
            } > "$main_new"
            cat "$main_new" > "$etc/sshd_config"
            rm -f "$main_new"
        fi
        if ! sshd -t 2>/dev/null; then
            cat "$main_before" > "$etc/sshd_config"
            if [ "$had_dropin" -eq 1 ]; then cp "$dropin_before" "$dropin"; else rm -f "$dropin"; fi
            print_warning "sshd refused the SSH login settings; SSH login is left as it was"
            SSH_ROOT_LOGIN=""
            SSH_SEALED=0
        fi
    elif [ "$had_dropin" -eq 1 ] || [ "$had_block" -eq 1 ]; then
        # Nothing to set (SSH login kept, root's password the only way in):
        # an earlier run's settings are this script's own, and leaving them
        # would keep SSH off. Without them the machine's own settings apply.
        print_info "Removed this script's SSH login settings from an earlier run: SSH login follows this machine's own sshd settings"
    fi
    rm -f "$main_before" "$dropin_before"

    service_restart ssh

    if [ "$SSH_SEALED" -eq 1 ]; then
        print_info "Trying to sign in over SSH three times gets your address banned for an hour (fail2ban): SSH then answers 'Connection refused'."
        if root_has_no_password; then
            print_warning "SSH login is now off for every account. To keep SSH login, re-run with --keep-root-login."
        else
            print_warning "SSH login is now off for every account. Your provider's web console still logs in as root (it is not SSH). To keep SSH login, re-run with --keep-root-login."
        fi
    elif [ -n "$SSH_ROOT_LOGIN" ]; then
        print_success "SSH security configured (PermitRootLogin ${SSH_ROOT_LOGIN}; ${SSH_REACHABLE_ACCOUNT} keeps access)"
    else
        print_success "SSH security configured (root login is as this machine's own sshd settings have it — see the warning above)"
    fi
}

#==============================================================================
# SSL SETUP FUNCTIONS
#==============================================================================

# Check if domain should have SSL configured
should_setup_ssl() {
    local domain="$1"
    local no_ssl="$2"

    # Skip if --no-ssl flag was passed
    if [ "$no_ssl" = true ]; then
        return 1
    fi

    # Skip for localhost
    if [ "$domain" = "localhost" ]; then
        return 1
    fi

    # Skip for IP addresses
    if [[ "$domain" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
        return 1
    fi

    return 0
}

# An install that came up on HTTP because DNS wasn't pointing here yet leaves
# behind a timer that keeps watching for it, so the certificate arrives on its
# own whenever the deployer gets to the cutover.
#
# The timer itself is armed by sysadmin_tools/arm_ssl_retry.sh, because a
# RESTORE that lands a site on a different domain has to arm exactly the same
# machinery for its new name — and two copies of a retry loop that talks to a
# rate-limited CA is one copy too many.
#
# $1 = domain, $2 = on-host path(s) to setup_ssl.sh for this install mode,
#      colon-separated and most durable first; the timer runs the first that
#      exists when it fires.
install_ssl_retry_timer() {
    local domain="$1"
    local ssl_script="$2"
    # SSL_RETRY_ARMER is the gate's fixture; nothing in production sets it.
    local armer="${SSL_RETRY_ARMER:-${SCRIPT_DIR}/../sysadmin_tools/arm_ssl_retry.sh}"

    [ -f "$armer" ] || return 1
    bash "$armer" "$domain" --setup-ssl "$ssl_script" > /dev/null 2>&1
}

# A certificate a CA signed is in place for $1. A self-signed one (issuer equal
# to subject: the placeholder, or one an operator dropped in) is not.
# SSL_LIVE_DIR is the gate's fixture; nothing in production sets it.
ca_cert_in_place() {
    local pem="${SSL_LIVE_DIR:-/etc/letsencrypt/live}/$1/fullchain.pem" issuer subject
    [ -f "$pem" ] || return 1
    issuer="$(openssl x509 -in "$pem" -noout -issuer 2>/dev/null | sed 's/^issuer=//')"
    subject="$(openssl x509 -in "$pem" -noout -subject 2>/dev/null | sed 's/^subject=//')"
    [ -n "$issuer" ] && [ "$issuer" != "$subject" ]
}

# The scheme the site serves $1 on: https once a CA-signed certificate is in
# place, http until then (the certificate the retry timer issues later turns on
# the http-to-https redirect, so an http link keeps working).
site_scheme() {
    if ca_cert_in_place "$1"; then echo https; else echo http; fi
}

# _site_init.sh writes config/admin_credentials.txt before the certificate step,
# so its addresses say http. Once the certificate is in place they name https,
# the address the operator will find the site at.
# $1 = path to the credentials file
# $2 = optional prefix that runs a command in the site (docker sites need docker exec)
credentials_name_site_scheme() {
    local cred_path="$1" runner="${2:-}"
    [ "$(site_scheme "$DOMAIN_NAME")" = https ] || return 0
    $runner sed -i "s#http://${DOMAIN_NAME//./\\.}/#https://${DOMAIN_NAME}/#g" "$cred_path" 2>/dev/null || true
}

# setup_ssl.sh's last step: with no CA-signed certificate in place for $1, the
# retry timer is armed to run $2 (that setup_ssl.sh) once the name reaches this
# box, which is what provision_origin_cert says will happen. A copy's switch
# runs setup_ssl.sh once, seconds after the record moves, while this box's own
# resolver can still name the old server; a dormant copy was installed with no
# timer, since its name was its source's until then.
arm_ssl_retry_unless_issued() {
    local domain="$1"
    ca_cert_in_place "$domain" && return 0
    if install_ssl_retry_timer "$domain" "$2"; then
        print_info "A retry timer asks every five minutes whether ${domain} reaches this box, and issues its certificate when it does."
        print_info "What it is waiting for: http://${domain}/https-status, or sudo joinery-https-check (a firewall in front of this server must allow 80 and 443)."
    else
        print_warning "No retry timer could be armed for ${domain}: run setup_ssl.sh ${domain} again once ${domain} reaches this box."
    fi
    return 0
}


# An install that came up on HTTP because DNS wasn't pointing here yet arms
# the retry timer HERE, before the summary and whether or not the run is quiet.
# A plane-driven install is always quiet, and arming from inside the verbose
# summary left every such box with no timer at all.
#
# $1 = colon-separated candidate paths to setup_ssl.sh for this install mode,
#      most durable first. The retry script runs the first one that exists at
#      the time it fires, so a path that does not exist yet (the host agent's
#      bundle, which lands when its join is approved) is still the right first
#      choice.
# Whatever the early DNS check guessed, the fact that decides whether the
# retry timer is armed is whether a certificate landed. A name that resolved
# to an edge and still could not be reached (an edge already on Strict, a
# provider we did not recognise) ends here the same as one that resolved
# nowhere: the timer asks again every five minutes at no cost.
#
# The install's summary and the first arming call run before the certificate
# step, so this arms the timer itself when it is the first to learn the
# certificate is missing, and says so in one line.
note_ssl_deferred_if_missing() {
    local domain="$1"
    [ -f "/etc/letsencrypt/live/${domain}/fullchain.pem" ] && return 0
    SSL_DEFERRED=1
    if [ "$SSL_RETRY_ARMED" -eq 0 ] && [ -n "$SSL_RETRY_CANDIDATES" ]; then
        arm_ssl_deferred_retry "$SSL_RETRY_CANDIDATES"
    fi
    if [ "$SSL_RETRY_ARMED" -eq 1 ]; then
        print_info "No certificate yet for ${domain}. A retry timer asks every five minutes whether the name reaches this box and issues one when it does."
        print_info "What it is waiting for: http://${domain}/https-status, or sudo joinery-https-check (a firewall in front of this server must allow 80 and 443)."
    else
        # The path a human runs by hand: the first candidate that exists now,
        # else the site's own copy.
        local by_hand="" candidate
        local -a candidates=()
        IFS=':' read -r -a candidates <<< "${SSL_RETRY_CANDIDATES:-}"
        for candidate in "${candidates[@]}"; do
            [ -f "$candidate" ] && { by_hand="$candidate"; break; }
        done
        [ -n "$by_hand" ] || by_hand="/var/www/html/${SITENAME:-<site>}/maintenance_scripts/sysadmin_tools/setup_ssl.sh"
        print_info "No certificate yet for ${domain}. Issue one with: sudo bash ${by_hand} ${domain}"
    fi
}

SSL_RETRY_ARMED=0
SSL_RETRY_CANDIDATES=""
arm_ssl_deferred_retry() {
    SSL_RETRY_CANDIDATES="$1"
    [ "$SSL_DEFERRED" -eq 1 ] || return 0
    [ "$SSL_RETRY_ARMED" -eq 1 ] && return 0
    if install_ssl_retry_timer "$DOMAIN_NAME" "$SSL_RETRY_CANDIDATES"; then
        SSL_RETRY_ARMED=1
    fi
}

# Closing reminder for an install that came up on HTTP. Printed in the summary
# so it survives a long scrollback. Prints only: the timer was armed by
# arm_ssl_deferred_retry, which does not depend on the summary being shown.
print_ssl_deferred_notice() {
    [ "$SSL_DEFERRED" -eq 1 ] || return 0
    # The path a human runs by hand: the first candidate that exists now, or
    # the last one named.
    local ssl_script="" candidate
    local -a candidates=()
    IFS=':' read -r -a candidates <<< "${SSL_RETRY_CANDIDATES:-}"
    for candidate in "${candidates[@]}"; do
        ssl_script="$candidate"
        [ -f "$candidate" ] && break
    done

    # A first-boot installer that tried to write the DNS record itself says how
    # that went in JOINERY_DNS_OUTCOME. "failed:" means it was refused for a
    # reason waiting will not change — a zone another account holds, a token
    # without the scope — and that is a failure to report, not a wait.
    if [[ "${JOINERY_DNS_OUTCOME:-}" == failed:* ]]; then
        local dns_reason="${JOINERY_DNS_OUTCOME#failed: }"
        echo -e "${RED}DNS setup failed: ${dns_reason}${NC}"
        echo -e "${YELLOW}No SSL certificate was issued — $DOMAIN_NAME does not point here, and nothing about that changes on its own.${NC}"
        echo "Your site is serving HTTP."
        echo ""
        echo "Point $DOMAIN_NAME at this server where its DNS is actually managed."
        if [ -n "${SITENAME:-}" ] && [ -d "/var/www/html/$SITENAME/logs" ]; then
            # As the web user, whose folder logs/ is.
            echo "[$(date -u '+%Y-%m-%d %H:%M:%S')] [INSTALL] DNS setup failed: ${dns_reason}" \
                | timeout 5 setpriv --reuid=www-data --regid=www-data --init-groups \
                    sh -c 'cat >> "$1"' sh "/var/www/html/$SITENAME/logs/error.log" 2>/dev/null || true
        fi
    else
        echo -e "${YELLOW}No SSL certificate was issued — DNS did not point here during install.${NC}"
        echo "Your site is serving HTTP."
        echo ""
    fi

    if [ "$SSL_RETRY_ARMED" -eq 1 ]; then
        if [[ "${JOINERY_DNS_OUTCOME:-}" == failed:* ]]; then
            echo "Once it points here, a certificate will be issued within a few minutes, on its own."
        else
            echo "Nothing further is needed. Point $DOMAIN_NAME at this server whenever you"
            echo "are ready and a certificate will be issued within a few minutes, on its own."
        fi
        echo ""
        echo -e "To watch it: ${BLUE}journalctl -fu joinery-ssl-retry@${DOMAIN_NAME}${NC}"
        echo -e "To issue one immediately: ${BLUE}sudo $ssl_script $DOMAIN_NAME${NC}"
    else
        echo "Once $DOMAIN_NAME resolves to this server, run:"
        echo -e "  ${BLUE}sudo $ssl_script $DOMAIN_NAME${NC}"
    fi
    echo ""
}

# Check if an IP address belongs to Cloudflare
# Returns 0 if IP is Cloudflare, 1 otherwise
is_cloudflare_ip() {
    local ip="$1"

    # Try to fetch current Cloudflare IP ranges
    local cf_ranges=$(curl -s --max-time 5 https://www.cloudflare.com/ips-v4 2>/dev/null)

    # Fallback to known ranges if fetch fails (updated Jan 2025)
    if [ -z "$cf_ranges" ]; then
        cf_ranges="173.245.48.0/20
103.21.244.0/22
103.22.200.0/22
103.31.4.0/22
141.101.64.0/18
108.162.192.0/18
190.93.240.0/20
188.114.96.0/20
197.234.240.0/22
198.41.128.0/17
162.158.0.0/15
104.16.0.0/13
104.24.0.0/14
172.64.0.0/13
131.0.72.0/22"
    fi

    # Use Python to check CIDR membership (Python3 is standard on Ubuntu)
    python3 -c "
import ipaddress
import sys

ip = ipaddress.ip_address('$ip')
ranges = '''$cf_ranges'''.strip().split('\n')

for cidr in ranges:
    cidr = cidr.strip()
    if cidr and ip in ipaddress.ip_network(cidr):
        sys.exit(0)
sys.exit(1)
" 2>/dev/null
}

# Check if DNS for domain points to this server
# Returns: 0 = points here, 1 = doesn't point here, 2 = Cloudflare proxy detected
check_dns_points_here() {
    local domain="$1"

    # Ask for each family explicitly, as provision_origin_cert does. A bare
    # `curl ifconfig.me` answers with whichever address the host prefers, and a
    # dual-stack host prefers IPv6 -- compared against an A record that never
    # matches, and the warning names an address no A record could hold.
    local server_ip4 server_ip6 dns_ip4 dns_ip6 server_ip dns_ip
    server_ip4=$(curl -4 -s --max-time 5 ifconfig.me 2>/dev/null || curl -4 -s --max-time 5 icanhazip.com 2>/dev/null || true)
    server_ip6=$(curl -6 -s --max-time 5 ifconfig.me 2>/dev/null || curl -6 -s --max-time 5 icanhazip.com 2>/dev/null || true)
    server_ip="${server_ip4:-$server_ip6}"
    if [ -z "$server_ip" ]; then
        print_warning "Could not determine server's public IP"
        return 1
    fi

    # Get DNS resolution for domain
    dns_ip4=$(dig +short A "$domain" 2>/dev/null | grep -E '^[0-9.]+$' | head -1 || true)
    dns_ip6=$(dig +short AAAA "$domain" 2>/dev/null | grep -E '^[0-9a-fA-F:]+$' | head -1 || true)
    dns_ip="${dns_ip4:-$dns_ip6}"
    if [ -z "$dns_ip" ]; then
        print_warning "DNS lookup failed for $domain"
        return 1
    fi

    # Either family reaching this host is enough.
    if { [ -n "$server_ip4" ] && [ "$server_ip4" = "$dns_ip4" ]; } \
       || { [ -n "$server_ip6" ] && [ "$server_ip6" = "$dns_ip6" ]; }; then
        return 0
    fi

    # Check if it's Cloudflare proxy
    if is_cloudflare_ip "$dns_ip"; then
        print_info "DNS for $domain points to Cloudflare proxy ($dns_ip)"
        CLOUDFLARE_PROXY=1
        return 2  # Special return code for Cloudflare
    fi

    # Neither direct nor Cloudflare
    print_warning "DNS for $domain points to $dns_ip, but this server is $server_ip"
    return 1
}

# Set up SSL for bare-metal site.
# The bare-metal vhost template (default_virtualhost.conf v2+) already declares
# the :443 vhost pointing at /etc/letsencrypt/live/${domain}/. We just need a
# cert at that path. provision_origin_cert tries LE HTTP-01 then LE DNS-01, and
# never fails the install: if neither path is available it returns having issued
# nothing, the <IfFile> guard stays unsatisfied, and the site serves HTTP until
# the retry timer succeeds.
setup_ssl_baremetal() {
    local domain="$1"

    print_step "Provisioning origin SSL certificate for $domain..."

    provision_origin_cert "$domain"

    # Reload Apache so the :443 vhost picks up the new cert.
    if apache2ctl configtest > /dev/null 2>&1; then
        systemctl reload apache2 || true
    else
        print_warning "apache2ctl configtest failed — review the vhost manually"
    fi
}

#==============================================================================
# UNIVERSAL VHOST + CERT PROVISIONING
#
# Every site installed by install.sh ends up with the same Apache vhost shape:
# port 80 with a CF-Visitor-guarded HTTP->HTTPS redirect, port 443 with SSL
# pointing at a fixed cert path. Whatever cert exists at that path (LE via
# HTTP challenge or LE via DNS challenge) makes the vhost load cleanly. With no
# cert the :443 block is skipped entirely, which is why the main server must not
# be able to serve anything. See specs/implemented/universal_apache_vhost.md.
#==============================================================================

# The placeholder certificate the :443 host reads until a real one lands
# (_placeholder_cert.sh, specs/implemented/tls_and_origin_trust.md WP12). Sourced here so
# setup_ssl.sh and render_vhost.sh see the same function.
if [ -f "${SCRIPT_DIR:-${BASH_SOURCE%/*}}/_placeholder_cert.sh" ]; then
    # shellcheck source=_placeholder_cert.sh
    . "${SCRIPT_DIR:-${BASH_SOURCE%/*}}/_placeholder_cert.sh"
fi

# Emit the universal vhost into a named conf file by sed-substituting one of
# the template files in install_tools/ (single source of truth per mode):
#
#   default_virtualhost.conf  — bare-metal sites (DocumentRoot + Directory)
#   default_proxy_vhost.conf  — Docker reverse-proxy sites (ProxyPass)
#
# Args:
#   $1 sitename       (filename base; conf is written to sites-available/${sitename}.conf)
#   $2 domain         (ServerName, cert filename)
#   $3 mode           ("baremetal" or "proxy")
#   $4 mode_argument  (baremetal: ignored (template uses {{SITE_NAME}}); proxy: localhost port)
write_universal_vhost() {
    local sitename="$1"
    local domain="$2"
    local mode="$3"
    local mode_arg="$4"

    local conf="/etc/apache2/sites-available/${sitename}.conf"
    local template

    case "$mode" in
        baremetal)
            template="${SCRIPT_DIR:-${BASH_SOURCE%/*}}/default_virtualhost.conf"
            ;;
        proxy)
            template="${SCRIPT_DIR:-${BASH_SOURCE%/*}}/default_proxy_vhost.conf"
            ;;
        *)
            print_error "write_universal_vhost: unknown mode '$mode'"
            return 1
            ;;
    esac

    if [ ! -f "$template" ]; then
        print_error "write_universal_vhost: template not found at $template"
        return 1
    fi

    # Substitute placeholders into the template. Neither template names an
    # address: every host answers on any address and is chosen by name.
    sed -e "s|{{DOMAIN_NAME}}|${domain}|g" \
        -e "s|{{SITE_NAME}}|${sitename}|g" \
        -e "s|{{PORT}}|${mode_arg}|g" \
        "$template" > "$conf"

    # Enable required modules for both modes; idempotent.
    a2enmod ssl headers rewrite > /dev/null 2>&1 || true
    if [ "$mode" = "proxy" ]; then
        a2enmod proxy proxy_http > /dev/null 2>&1 || true
    fi

    # The :443 host must answer from the first minute or an edge that
    # redirects the challenge to https can never deliver it (B10). Minted
    # before the site is enabled, so the first reload brings :443 up.
    if command -v mint_placeholder_cert > /dev/null 2>&1; then
        mint_placeholder_cert "$domain" || true
    fi

    a2ensite "${sitename}.conf" > /dev/null 2>&1 || true
}

# Detect the DNS provider for a domain by inspecting its zone NS records.
# Echoes a short provider tag (cloudflare/route53/linode/digitalocean) or
# nothing if the provider isn't recognised.
detect_dns_provider() {
    local domain="$1"
    # Walk up to the registrable zone if needed; `dig +short NS` on a subdomain
    # often returns nothing, so try the apex two-label form as a fallback.
    local ns
    ns=$(dig +short NS "$domain" @1.1.1.1 2>/dev/null | head -1)
    if [ -z "$ns" ]; then
        local apex
        apex=$(echo "$domain" | awk -F. '{print $(NF-1)"."$NF}')
        ns=$(dig +short NS "$apex" @1.1.1.1 2>/dev/null | head -1)
    fi
    [ -z "$ns" ] && return 0

    case "$ns" in
        *.ns.cloudflare.com.|*.ns.cloudflare.com)   echo "cloudflare" ;;
        *awsdns*)                                   echo "route53" ;;
        ns[1-5].linode.com.|ns[1-5].linode.com)     echo "linode" ;;
        ns[1-3].digitalocean.com.|ns[1-3].digitalocean.com) echo "digitalocean" ;;
        *) ;;
    esac
}

# The first address a name resolves to, IPv4 then IPv6, through any CNAME;
# nothing when it does not resolve. getent, not dig: a CNAME target made of
# hex letters is not an address, and getent only ever prints addresses.
name_resolves() {
    local name="$1" ip
    [ -n "$name" ] || return 0
    ip="$(getent ahostsv4 "$name" 2>/dev/null | awk '{print $1; exit}')"
    [ -n "$ip" ] || ip="$(getent ahostsv6 "$name" 2>/dev/null | awk '{print $1; exit}')"
    [ -n "$ip" ] && printf '%s' "$ip"
    return 0
}

# Ask for the site's front page by its configured domain, the way a visitor
# reaches it, at the base URL given ($1, no trailing slash). Sets HTTP_CODE and
# LOCATION: the Location header exactly as the site sent it. curl's redirect_url
# resolves a relative one against the probe address, so a front page that sends
# a new visitor to /login read as a redirect to the machine's bare IP.
probe_site_front() {
    local headers
    local -a cookie=()
    [ -n "${PROBE_COOKIE:-}" ] && cookie=(-H "Cookie: ${PROBE_COOKIE}")
    headers=$(curl -s -o /dev/null -D - -H "Host: $DOMAIN_NAME" ${cookie[@]+"${cookie[@]}"} "$1/" 2>/dev/null | tr -d '\r' || true)
    HTTP_CODE=$(printf '%s\n' "$headers" | awk 'NR == 1 { print $2 }')
    LOCATION=$(printf '%s\n' "$headers" | awk 'tolower($1) == "location:" { print $2; exit }')
    [ -n "$HTTP_CODE" ] || HTTP_CODE="000"
}

# Whether LOCATION keeps the visitor on this site: a path, or this site's own
# domain. Such a redirect is a site at work (a new site's front page sends a
# visitor to /login), not a fault.
redirect_stays_on_site() {
    case "$LOCATION" in
        //*) return 1 ;;
        /*) return 0 ;;
        "http://$DOMAIN_NAME"|"http://$DOMAIN_NAME/"*|"https://$DOMAIN_NAME"|"https://$DOMAIN_NAME/"*) return 0 ;;
        *) return 1 ;;
    esac
}

# Which site's vhost answers for a name, and how: echoes "<sitename> proxy" for
# a container served through the host's reverse proxy, "<sitename> direct" for
# a bare-metal site. www.<name> has no vhost of its own (the catch-all vhost
# redirects it to the apex), so it is answered by the apex's site.
site_serving_name() {
    local name="$1" conf
    for conf in /etc/apache2/sites-available/*.conf; do
        [ -f "$conf" ] || continue
        if grep -qE "^[[:space:]]*ServerName[[:space:]]+${name//./\\.}[[:space:]]*$" "$conf"; then
            if grep -q 'ProxyPass' "$conf"; then
                echo "$(basename "$conf" .conf) proxy"
            else
                echo "$(basename "$conf" .conf) direct"
            fi
            return 0
        fi
    done
    case "$name" in
        www.*) site_serving_name "${name#www.}"; return $? ;;
    esac
    return 1
}

# This box holds a certificate a site's :443 host can answer $1 with: its Let's
# Encrypt lineage or its placeholder (_placeholder_cert.sh), both kept under
# the apex, whose certificate names www too.
certificate_files_here() {
    local apex="${1#www.}"
    [ -f "${JOINERY_LETSENCRYPT_DIR:-/etc/letsencrypt}/live/${apex}/fullchain.pem" ] \
        || [ -f "${JOINERY_PLACEHOLDER_ROOT:-/etc/ssl/joinery}/${apex}/fullchain.pem" ]
}

# A site this box serves answers TLS with its placeholder until a real
# certificate lands. With neither, its :443 host is not configured at all, an
# edge's https hop completes no handshake, and the first challenge can never
# arrive. Every certificate attempt runs this before it probes, so the
# placeholder is minted here, on any box, and no operator step is needed: a
# container host's proxy vhosts are written once, at install, and nothing
# re-renders them. Apache is reloaded only when one was minted, so the retry
# timer can run this every five minutes. $1 = the apex.
ensure_placeholder_cert() {
    local domain="$1" minted
    command -v mint_placeholder_cert > /dev/null 2>&1 || return 0
    certificate_files_here "$domain" && return 0
    site_serving_name "$domain" > /dev/null 2>&1 || return 0
    if ! minted="$(mint_placeholder_cert "$domain" 2>&1)"; then
        print_warning "${domain} has no certificate here, and its placeholder could not be minted: ${minted:-the write failed}"
        return 0
    fi
    [ -n "$minted" ] || return 0
    print_info "${domain} had no certificate here, not even its placeholder; minted the placeholder so its :443 host answers TLS."
    if apache2ctl configtest > /dev/null 2>&1; then
        systemctl reload apache2 2>/dev/null || true
    else
        print_warning "Apache's configuration does not parse, so it was not reloaded to read the placeholder for ${domain}."
    fi
    return 0
}

# Does an HTTP request for a name land on this box? That is what HTTP-01
# actually requires, and it is true both when the name resolves here and when
# it resolves to an edge that forwards here (demo and orgs were issued through
# Cloudflare that way). Proven rather than inferred: a nonce is written where
# the site serves files, fetched through the name, and compared. Spends no
# Let's Encrypt budget, so it can be asked every five minutes forever.
#
# Returns 0 when the body matched. 1 when it did not. When the http hop
# reached something but the https hop it was redirected to did not, the edge's
# status says which of two things is wrong: 2 for 526 — an edge in Full
# (Strict) refusing the placeholder certificate, which only the owner can
# change by setting Full until the real certificate lands; 3 for 525 or no
# answer — the edge's https hop reached no site here. Every caller runs
# ensure_placeholder_cert first, so with a certificate file here that is the
# edge sending the name to another server, or Apache not answering on 443;
# with none, the placeholder could not be minted, and ensure_placeholder_cert
# said why. REACH_STATE names which of the three was seen: direct, edge, none.
#
# $1 = the name to probe. JOINERY_REACH_BASE_URL and JOINERY_REACH_DIR replace
# http://<name> and the site's static_files directory, so a test can run this
# in a temp root against a local server and never touch DNS.
REACH_STATE=""
name_reaches_here() {
    local name="$1" nonce dir file url body out code effective site kind sitename
    nonce="reach-$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    body="$nonce"
    out="$(mktemp)"

    if [ -n "${JOINERY_REACH_DIR:-}" ]; then
        kind="direct"
        dir="${JOINERY_REACH_DIR}"
    else
        site="$(site_serving_name "$name" 2>/dev/null || true)"
        if [ -z "$site" ]; then
            REACH_STATE="none"
            print_info "No vhost on this box answers for ${name}; it cannot reach here."
            rm -f "$out"
            return 1
        fi
        sitename="${site%% *}"
        kind="${site##* }"
        dir="/var/www/html/${sitename}/static_files"
    fi
    file="${dir}/${nonce}.txt"

    # Place the nonce where the vhost serves it: on disk for a bare-metal
    # site, inside the container for a proxied one (the host's tree is not
    # what the proxy forwards to).
    if [ "$kind" = "proxy" ]; then
        site_engine exec "$sitename" sh -c "mkdir -p '${dir}' && printf '%s' '${body}' > '${file}'" 2>/dev/null \
            || { REACH_STATE="none"; print_warning "Could not place the reach probe in container ${sitename}."; rm -f "$out"; return 1; }
    else
        mkdir -p "$dir" 2>/dev/null || true
        printf '%s' "$body" > "$file" 2>/dev/null \
            || { REACH_STATE="none"; print_warning "Could not write the reach probe at ${file}."; rm -f "$out"; return 1; }
        chmod 644 "$file" 2>/dev/null || true
    fi

    url="${JOINERY_REACH_BASE_URL:-http://${name}}/static_files/${nonce}.txt"
    # Follow redirects: an edge with "always HTTPS" answers 301 to https, and
    # the catch-all vhost sends www. to the apex. In Full mode the edge reaches
    # an origin without a certificate, so the https hop is fine there.
    local wout
    wout="$(curl -sL --max-time 10 -o "$out" -w '%{http_code} %{url_effective}' "$url" 2>/dev/null || true)"
    code="${wout%% *}"
    effective="${wout#* }"

    if [ "$kind" = "proxy" ]; then
        site_engine exec "$sitename" rm -f "$file" 2>/dev/null || true
    else
        rm -f "$file" 2>/dev/null || true
    fi

    local fetched
    fetched="$(head -c 200 "$out" 2>/dev/null || true)"
    rm -f "$out"

    if [ "$fetched" = "$body" ]; then
        # Reached. Direct or through an edge is a word for the log, not a gate.
        local dns_ip4 dns_ip6 server_ip4 server_ip6
        server_ip4=$(curl -4 -s --max-time 5 ifconfig.me 2>/dev/null || curl -4 -s --max-time 5 icanhazip.com 2>/dev/null || true)
        server_ip6=$(curl -6 -s --max-time 5 ifconfig.me 2>/dev/null || curl -6 -s --max-time 5 icanhazip.com 2>/dev/null || true)
        dns_ip4=$(dig +short A "$name" @1.1.1.1 2>/dev/null | grep -E '^[0-9.]+$' | head -1 || true)
        dns_ip6=$(dig +short AAAA "$name" @1.1.1.1 2>/dev/null | grep -E '^[0-9a-fA-F:]+$' | head -1 || true)
        if { [ -n "$server_ip4" ] && [ "$server_ip4" = "$dns_ip4" ]; } \
           || { [ -n "$server_ip6" ] && [ "$server_ip6" = "$dns_ip6" ]; } \
           || [ -n "${JOINERY_REACH_BASE_URL:-}" ]; then
            REACH_STATE="direct"
            print_info "${name} reaches this box directly."
        else
            REACH_STATE="edge"
            print_info "${name} reaches this box through an edge (resolves to ${dns_ip4:-${dns_ip6:-?}})."
        fi
        return 0
    fi

    REACH_STATE="none"
    case "$effective" in
        https://*)
            # The http hop answered and sent us on to https, and that hop did
            # not deliver. Two different things look alike from here and the
            # edge's status tells them apart.
            if [ "$code" = "526" ]; then
                print_warning "${name} reaches an edge, but the edge is on Full (Strict) and refuses the placeholder certificate this box presents (HTTP 526)."
                print_warning "  Set the edge to Full until the first certificate lands; then Full (Strict) works."
                return 2
            fi
            if [ -z "$code" ] || [ "$code" = "000" ] || [ "${code:0:1}" = "5" ]; then
                if certificate_files_here "$name"; then
                    print_warning "${name} reaches an edge, but the edge's https hop reached no site here (HTTP ${code:-none}), though this box has a certificate for it: the edge sends ${name} to another server, or Apache here is not answering on 443."
                else
                    print_warning "${name} reaches an edge, but this box did not complete a TLS handshake (HTTP ${code:-none}): it has no certificate for ${name}, not even its placeholder."
                fi
                return 3
            fi ;;
    esac
    print_info "${name} does not reach this box (HTTP ${code:-none})."
    return 1
}

# Provision an origin LE cert. The rule is "the name reaches this box", which
# is what HTTP-01 actually requires:
#
#   1. name_reaches_here -> certbot certonly --apache (HTTP-01), for the apex
#      and, when www.<domain> resolves and reaches here too, for www. Direct or
#      through an edge makes no difference: the challenge only has to arrive.
#   2. Otherwise, or when HTTP-01 fails -> DNS-01 via the auto-detected
#      provider plugin, if credentials are present at /etc/letsencrypt/<provider>.ini.
#
# If neither path issues a cert, the function exits silently. The :443 host
# answers with the placeholder certificate, the :80 redirect (guarded on the
# Let's Encrypt lineage) stays off so the site serves HTTP, and the retry timer
# armed by the install asks again every five minutes at no cost until the name
# reaches here. Re-run
# `sysadmin_tools/setup_ssl.sh <domain>` by hand whenever you want it.
# A lineage handed over with a copy from the site's old Docker host comes
# without its ACME account: that account is the host's, shared by every site
# there, and never leaves it (site_certificate_stage.sh). The certificate is
# valid as it is and keeps serving; it is adopted under this machine's own
# account, registered here when there is none, so its renewals run here as any
# lineage's do. A lineage issued over DNS-01 whose credentials did not travel
# renews over HTTP-01 instead. A lineage whose account is here is left alone.
adopt_carried_lineage() {
    local domain="$1"
    local le="${CARRIED_LE_DIR:-/etc/letsencrypt}"
    local conf="${le}/renewal/${domain}.conf" acct server dir id auth cred
    [ -f "$conf" ] || return 0
    acct="$(sed -n 's/^[[:space:]]*account[[:space:]]*=[[:space:]]*\([^[:space:]]*\).*/\1/p' "$conf" | head -1)"
    server="$(sed -n 's/^[[:space:]]*server[[:space:]]*=[[:space:]]*\([^[:space:]]*\).*/\1/p' "$conf" | head -1)"
    [ -n "$server" ] || server="https://acme-v02.api.letsencrypt.org/directory"
    dir="${le}/accounts/${server#https://}"
    if [ -n "$acct" ] && [ -d "${dir}/${acct}" ]; then
        return 0
    fi
    if ! ls -d "${dir}"/*/ >/dev/null 2>&1; then
        certbot register --non-interactive --agree-tos --register-unsafely-without-email --server "$server" >/dev/null 2>&1 || true
    fi
    id="$(ls -1 "$dir" 2>/dev/null | head -1)"
    if [ -z "$id" ]; then
        print_warning "${domain}'s certificate came without an ACME account, and none could be registered here; it serves until it expires unless issued again."
        return 0
    fi
    if grep -qE '^[[:space:]]*account[[:space:]]*=' "$conf"; then
        sed -i -E "s|^[[:space:]]*account[[:space:]]*=.*|account = ${id}|" "$conf"
    else
        sed -i -E "s|^\[renewalparams\][[:space:]]*$|[renewalparams]\naccount = ${id}|" "$conf"
    fi
    auth="$(sed -n 's/^[[:space:]]*authenticator[[:space:]]*=[[:space:]]*\([^[:space:]]*\).*/\1/p' "$conf" | head -1)"
    if [[ "$auth" == dns-* ]]; then
        cred="$(sed -n "s/^[[:space:]]*${auth//-/_}_credentials[[:space:]]*=[[:space:]]*\\([^[:space:]]*\\).*/\\1/p" "$conf" | head -1)"
        if [ -z "$cred" ] || [ ! -r "$cred" ]; then
            sed -i -E "/^[[:space:]]*${auth//-/_}_/d; s|^[[:space:]]*authenticator[[:space:]]*=.*|authenticator = apache|" "$conf"
        fi
    fi
    print_info "${domain}'s certificate came from its old host; it renews here under this machine's own ACME account."
}

# certbot ends 0 both when it issued a certificate and when it found the
# lineage valid and not yet due ("no action taken": a certificate a copy
# carried in, or a run again on a box that has one). The line printed says
# which happened; SslProvisionOutcome and the agent's install_report read it.
# $1 = certbot's output, $2 = the names, $3 = the challenge that renews it.
report_certbot_success() {
    if grep -q 'no action taken' "$1"; then
        print_success "Kept the LE certificate for $2: valid here and not yet due for renewal ($3)"
    else
        print_success "Issued LE certificate for $2 ($3)"
    fi
}

provision_origin_cert() {
    local domain="$1"
    # A certificate a copy carried over renews under this machine's account.
    adopt_carried_lineage "$domain"
    # The placeholder an edge's https hop needs before any challenge arrives.
    ensure_placeholder_cert "$domain"

    # Ensure certbot is available (HTTP-01 path needs it; DNS-01 plugins extend it).
    if ! command -v certbot &> /dev/null; then
        print_info "Installing certbot..."
        apt-get install -y -qq certbot python3-certbot-apache
    fi

    # Step 1: the name reaches this box -> HTTP-01. Every probe ends in
    # `|| true` because setup_ssl.sh sources this under `set -euo pipefail`.
    local reach=0
    name_reaches_here "$domain" || reach=$?
    if [ "$reach" -eq 0 ]; then
        local -a certnames=("$domain")
        # www is covered by the same lineage whenever it resolves and reaches
        # here: every zone's www is proxied to the origin, and an edge in
        # Full (Strict) rejects a www the certificate does not name. A www that
        # resolves to somebody else is not ours to issue for.
        local www_ip
        www_ip="$(name_resolves "www.${domain}")"
        if [ -n "$www_ip" ]; then
            if name_reaches_here "www.${domain}"; then
                certnames+=("www.${domain}")
            else
                print_info "www.${domain} resolves (${www_ip}) but does not reach this box; issuing for ${domain} only."
            fi
        else
            print_info "www.${domain} does not resolve; issuing for ${domain} only."
        fi
        local -a names=()
        local n
        for n in "${certnames[@]}"; do names+=(-d "$n"); done
        print_step "${domain} reaches this box (${REACH_STATE:-?}) — using LE HTTP-01 challenge for ${certnames[*]}"
        # --apache answers the challenge through the running vhost; certonly
        # keeps it from also editing that vhost, which the renderer owns
        # (render_vhost.sh refuses to re-render a file it did not write). The
        # certificate lands at the standard path the template's <IfFile> :443
        # block already reads, so all a renewal has to do is reload Apache: the
        # deploy hook is recorded in the lineage's renewal conf as renew_hook.
        # --expand lets an existing apex-only lineage take on www.
        local cb_log; cb_log="$(mktemp)"
        if certbot certonly --apache "${names[@]}" --non-interactive --agree-tos --expand \
                --key-type ecdsa --register-unsafely-without-email --deploy-hook 'systemctl reload apache2' >"$cb_log" 2>&1; then
            cat "$cb_log"
            report_certbot_success "$cb_log" "${certnames[*]}" "HTTP-01"
            rm -f "$cb_log"
            systemctl reload apache2 2>/dev/null || true
            return 0
        fi
        cat "$cb_log"; rm -f "$cb_log"
        print_warning "HTTP-01 failed; trying DNS-01"
    fi

    # Step 2: DNS-01 via detected provider.
    local provider
    provider=$(detect_dns_provider "$domain")
    if [ -n "$provider" ]; then
        local plugin="certbot-dns-${provider}"
        local cred="/etc/letsencrypt/${provider}.ini"
        if [ -r "$cred" ]; then
            # Status rather than `dpkg -s`, which exits 0 for a package apt
            # removed without purging and would skip a reinstall it needs.
            if ! grep -q '^install ok installed$' < <(dpkg-query -W -f='${Status}' "python3-${plugin}" 2>/dev/null) \
               && ! pip3 show "$plugin" >/dev/null 2>&1; then
                print_info "Installing ${plugin}..."
                apt-get install -y -qq "python3-${plugin}" 2>/dev/null \
                    || pip3 install --quiet "$plugin" 2>/dev/null \
                    || print_warning "Could not auto-install ${plugin}; skipping DNS-01"
            fi
            print_step "Domain ${domain} resolves to ${provider}; using DNS-01"
            local dns_log; dns_log="$(mktemp)"
            if certbot certonly --non-interactive --agree-tos --register-unsafely-without-email \
                    --key-type ecdsa "--dns-${provider}" "--dns-${provider}-credentials" "$cred" \
                    --deploy-hook 'systemctl reload apache2' \
                    -d "$domain" >"$dns_log" 2>&1; then
                cat "$dns_log"
                report_certbot_success "$dns_log" "${domain}" "DNS-01 via ${provider}"
                rm -f "$dns_log"
                systemctl reload apache2 2>/dev/null || true
                return 0
            fi
            cat "$dns_log"; rm -f "$dns_log"
            print_warning "DNS-01 via ${provider} failed"
        else
            print_info "No origin cert issued for ${domain}."
            if [ "$reach" -eq 2 ]; then
                print_info "  Set the edge to Full (not Full (Strict)) until the first certificate lands; the retry timer issues it on its own once ${domain} reaches here."
            elif [ "$reach" -eq 3 ]; then
                print_info "  The edge's https hop reached no site here (above); the retry timer issues once ${domain} reaches here."
            elif [ "$reach" -eq 0 ]; then
                print_info "  ${domain} reaches this box but HTTP-01 did not validate (above); the retry timer asks again, or drop credentials at ${cred} and re-run sysadmin_tools/setup_ssl.sh ${domain} for DNS-01."
            else
                print_info "  The retry timer issues it on its own once ${domain} reaches this box; or drop credentials at ${cred} and re-run sysadmin_tools/setup_ssl.sh ${domain} for DNS-01."
            fi
        fi
    elif [ "$reach" -eq 0 ]; then
        print_info "No origin cert issued for ${domain} (HTTP-01 did not validate, and no DNS-01 provider was detected)."
    else
        print_info "No origin cert issued for ${domain} (the name does not reach this box and no DNS-01 provider was detected)."
    fi
    return 0
}

# Set up Docker-container reverse-proxy vhost with SSL.
# Single code path regardless of front-end posture (CF / direct / other):
# write the universal proxy vhost (80 + 443, guard, fixed cert path),
# provision_origin_cert puts whatever cert it can at that path, reload Apache.
setup_ssl_docker_proxy() {
    local sitename="$1"
    local domain="$2"
    local port="$3"
    local cert="${4:-}"

    print_step "Setting up reverse proxy for $domain..."

    # Ensure Apache + required modules are installed/enabled.
    if ! command -v apache2 &> /dev/null; then
        print_info "Installing Apache..."
        apt_update -qq
        apt-get install -y -qq apache2
    fi
    a2enmod proxy proxy_http ssl headers rewrite > /dev/null 2>&1 || true

    # Write the vhost in proxy mode (file: ${sitename}.conf).
    write_universal_vhost "$sitename" "$domain" "proxy" "$port"

    # Apache needs to be running with the vhost loaded before provision_origin_cert
    # attempts the HTTP-01 challenge. Reload now; the HTTPS half of the vhost will
    # fail to load (no cert yet) — that's fine, we'll reload again after the cert.
    apache2ctl configtest > /dev/null 2>&1 || true
    systemctl reload apache2 2>/dev/null || true

    # Provision the cert — never fails the install; issues nothing if neither
    # HTTP-01 nor DNS-01 is available, leaving the site on HTTP. A dormant copy
    # asks for none (nocert): the placeholder answers until its switch.
    [ "$cert" = "nocert" ] || provision_origin_cert "$domain"

    if apache2ctl configtest > /dev/null 2>&1; then
        systemctl reload apache2 || true
        print_success "Reverse proxy + SSL configured for $domain"
    else
        print_warning "apache2ctl configtest failed — review the vhost manually"
    fi
}

#==============================================================================
# PORT MANAGEMENT FUNCTIONS (from docker_install_master.sh)
#==============================================================================

# Check if a port is in use (by system or Docker)
is_port_in_use() {
    local port=$1

    # Check system ports using ss (preferred) or netstat
    if command -v ss &> /dev/null; then
        if grep -q ":${port} " < <(ss -tuln); then
            return 0
        fi
    elif command -v netstat &> /dev/null; then
        if grep -q ":${port} " < <(netstat -tuln); then
            return 0
        fi
    fi

    # Check Docker container port mappings
    if command -v "$(site_engine_bin)" &> /dev/null && site_engine info &> /dev/null 2>&1; then
        if grep -q ":${port}->" < <(site_engine ps --format '{{.Ports}}' 2>/dev/null); then
            return 0
        fi
    fi

    return 1
}

# Find next available port starting from given port
find_available_port() {
    local start_port=$1
    local port=$start_port
    local max_port=$((start_port + 100))

    while [ $port -lt $max_port ]; do
        if ! is_port_in_use $port && ! is_port_in_use $((port + 1000)); then
            echo $port
            return 0
        fi
        port=$((port + 1))
    done

    echo ""
    return 1
}

# List existing Joinery Docker containers with their ports
list_docker_containers() {
    echo ""
    echo -e "${BLUE}Docker Containers:${NC}"
    echo "───────────────────────────────────────────────────────────────"
    printf "%-20s %-15s %-12s %s\n" "SITE NAME" "WEB PORT" "DB PORT" "STATUS"
    echo "───────────────────────────────────────────────────────────────"

    local found=0
    while IFS= read -r line; do
        if [ -n "$line" ]; then
            local name=$(echo "$line" | awk '{print $1}')
            local ports=$(echo "$line" | awk '{print $2}')
            local status=$(echo "$line" | awk '{$1=$2=""; print $0}' | xargs)

            # Extract web port (format: 127.0.0.1:8080->80/tcp, or 0.0.0.0:8080->80/tcp)
            local web_port=$(echo "$ports" | grep -oP '(?:\d{1,3}\.){3}\d{1,3}:\K[0-9]+(?=->80/)' | head -1)
            local db_port=$(echo "$ports" | grep -oP '(?:\d{1,3}\.){3}\d{1,3}:\K[0-9]+(?=->5432/)' | head -1)

            if [ -n "$web_port" ]; then
                printf "%-20s %-15s %-12s %s\n" "$name" "$web_port" "${db_port:-N/A}" "$status"
                found=1
            fi
        fi
    done < <(site_engine ps -a --filter "ancestor=joinery-*" --format "{{.Names}} {{.Ports}} {{.Status}}" 2>/dev/null)

    # Also check by naming convention if ancestor filter didn't work
    if [ $found -eq 0 ]; then
        while IFS= read -r line; do
            if [ -n "$line" ]; then
                local name=$(echo "$line" | awk '{print $1}')
                local image=$(echo "$line" | awk '{print $2}')
                local ports=$(echo "$line" | awk '{print $3}')
                local status=$(echo "$line" | awk '{$1=$2=$3=""; print $0}' | xargs)

                # Check if image starts with joinery- (as install.sh named it:
                # Podman reads it back as localhost/joinery-...)
                if [[ "$(site_engine_image "$image")" == joinery-* ]]; then
                    local web_port=$(echo "$ports" | grep -oP '(?:\d{1,3}\.){3}\d{1,3}:\K[0-9]+(?=->80/)' | head -1)
                    local db_port=$(echo "$ports" | grep -oP '(?:\d{1,3}\.){3}\d{1,3}:\K[0-9]+(?=->5432/)' | head -1)

                    printf "%-20s %-15s %-12s %s\n" "$name" "${web_port:-N/A}" "${db_port:-N/A}" "$status"
                    found=1
                fi
            fi
        done < <(site_engine ps -a --format "{{.Names}} {{.Image}} {{.Ports}} {{.Status}}" 2>/dev/null)
    fi

    if [ $found -eq 0 ]; then
        echo "  (no existing Joinery containers found)"
    fi
    echo "───────────────────────────────────────────────────────────────"
    echo ""
}

# The name of a Joinery site already directly on this machine other than
# SITENAME and its test site, or nothing. A site is a directory under
# /var/www/html with public_html and its config file; NAME_test beside NAME is
# NAME's test site, not a site of its own.
other_baremetal_site() {
    local want="$1" dir name
    for dir in "${BAREMETAL_SITES_ROOT:-/var/www/html}"/*/; do
        [ -d "${dir}public_html" ] && [ -f "${dir}config/Globalvars_site.php" ] || continue
        name="$(basename "$dir")"
        [ "$name" = "$want" ] || [ "$name" = "${want}_test" ] && continue
        [[ "$name" == *_test ]] && [ -d "${BAREMETAL_SITES_ROOT:-/var/www/html}/${name%_test}" ] && continue
        [[ "$want" == *_test ]] && [ "$name" = "${want%_test}" ] && continue
        echo "$name"
        return 0
    done
}

# List existing Joinery bare-metal sites
list_baremetal_sites() {
    echo ""
    echo -e "${BLUE}Bare-Metal Sites:${NC}"
    echo "───────────────────────────────────────────────────────────────"
    printf "%-30s %-20s %s\n" "SITE NAME" "DOMAIN" "STATUS"
    echo "───────────────────────────────────────────────────────────────"

    local found=0
    for site_dir in /var/www/html/*/; do
        # Skip if no directories found
        [ -d "$site_dir" ] || continue

        local site_name=$(basename "$site_dir")

        # Skip test sites and common non-site directories
        [[ "$site_name" == *_test ]] && continue
        [[ "$site_name" == "html" ]] && continue

        # Check if it looks like a Joinery site (has public_html and config)
        if [ -d "${site_dir}public_html" ] && [ -d "${site_dir}config" ]; then
            # Try to extract domain from config
            local domain="N/A"
            local config_file="${site_dir}config/Globalvars_site.php"
            if [ -f "$config_file" ]; then
                # The config names the domain as webDir; a site created without
                # one carries its IP address there.
                domain=$(grep -oP "\['webDir'\]\s*=\s*'\K[^']+" "$config_file" 2>/dev/null | head -1)
                [ -n "$domain" ] || domain="N/A"
            fi

            # Check if Apache virtualhost is enabled
            local status="configured"
            if [ -f "/etc/apache2/sites-enabled/${site_name}.conf" ]; then
                status="active"
            elif [ -f "/etc/apache2/sites-available/${site_name}.conf" ]; then
                status="disabled"
            fi

            printf "%-30s %-20s %s\n" "$site_name" "$domain" "$status"
            found=1
        fi
    done

    if [ $found -eq 0 ]; then
        echo "  (no existing Joinery sites found)"
    fi
    echo "───────────────────────────────────────────────────────────────"
    echo ""
}

#==============================================================================
# CODE DEPLOYMENT (for bare-metal installs)
#==============================================================================

# Deploy application code from archive to site directory
deploy_application_code() {
    local site_name="$1"
    local archive_root="$2"
    local site_root="/var/www/html/$site_name"

    print_step "Deploying application code..."

    # Create site directory
    mkdir -p "$site_root"

    # Copy public_html (excluding runtime directories)
    if [ -d "$archive_root/public_html" ]; then
        print_info "Copying public_html..."
        rsync -av --exclude='.git' \
                  --exclude='uploads' \
                  --exclude='cache' \
                  --exclude='logs' \
                  --exclude='.playwright-mcp' \
                  "$archive_root/public_html/" \
                  "$site_root/public_html/" > /dev/null
    else
        print_error "public_html directory not found in archive"
        return 1
    fi

    # Copy maintenance_scripts
    if [ -d "$archive_root/maintenance_scripts" ]; then
        print_info "Copying maintenance_scripts..."
        rsync -av "$archive_root/maintenance_scripts/" \
                  "$site_root/maintenance_scripts/" > /dev/null
    fi

    deploy_release_manifest "$archive_root" "$site_root"

    # Copy config templates if they exist
    if [ -d "$archive_root/config" ]; then
        print_info "Copying config templates..."
        mkdir -p "$site_root/config"
    fi

    print_success "Application code deployed to $site_root"
}

# Install every PHP extension the deployed source declares. The work lives in
# _install_declared_dependencies.sh so the container CMD can run the same code
# at every start — in Docker these are apt packages in the writable layer, which
# a rebuild destroys.
# Usage: install_declared_dependencies /var/www/html/SITENAME/public_html
install_declared_dependencies() {
    local public_html="$1"

    print_step "Installing declared PHP extensions..."
    bash "$SCRIPT_DIR/_install_declared_dependencies.sh" "$public_html" || true
}

#==============================================================================
# THEME/PLUGIN DOWNLOAD FUNCTIONS
#==============================================================================

# Where this install fetches its code from, and — because _site_init.sh seeds
# upgrade_source from it — where the finished site will fetch every upgrade
# after. getjoinery.com serves stable releases; it is running the code it
# serves, because a release reaches it by being published there.
#
# Override with --upgrade-server to install from somewhere else, which is what
# we do internally to install from dev. The override is the only distinction
# between our sites and a stranger's, and it is enough: whatever an install
# came from is what it upgrades from.
UPGRADE_SERVER="${UPGRADE_SERVER:-https://getjoinery.com}"

# Download themes and plugins from distribution server
# Usage: download_themes_and_plugins TARGET_DIR [THEMES_LIST]
#   If THEMES_LIST is empty, downloads all system themes/plugins
download_themes_and_plugins() {
    local target_dir="$1"
    local themes_list="$2"

    print_step "Downloading themes and plugins from $UPGRADE_SERVER..."

    # Ensure target directories exist
    mkdir -p "$target_dir/theme"
    mkdir -p "$target_dir/plugins"

    if [[ -n "$themes_list" ]]; then
        # Download specific themes (comma-separated)
        IFS=',' read -ra THEME_ARRAY <<< "$themes_list"
        for theme in "${THEME_ARRAY[@]}"; do
            theme=$(echo "$theme" | xargs)  # Trim whitespace
            need_package "$theme" "$target_dir"
        done
    else
        # No themes specified - download all system themes and plugins
        print_info "No --themes specified, downloading system themes and plugins..."

        # Get system themes from server
        local themes_json=$(curl -sf "${UPGRADE_SERVER}/utils/publish_theme?list=themes" 2>/dev/null)
        if [[ -n "$themes_json" ]]; then
            # Parse JSON and download each system theme
            local system_themes=$(echo "$themes_json" | grep -oP '"name"\s*:\s*"\K[^"]+' | while read theme_name; do
                # Check if this theme is a system theme
                if grep -q '"is_system"\s*:\s*true' < <(grep -A5 "\"name\".*\"$theme_name\"" <<< "$themes_json"); then
                    echo "$theme_name"
                fi
            done)

            for theme in $system_themes; do
                need_package "$theme" "$target_dir" "theme"
            done
        else
            print_warning "Could not fetch theme list from server"
        fi

        # Get system plugins from server
        local plugins_json=$(curl -sf "${UPGRADE_SERVER}/utils/publish_theme?list=plugins" 2>/dev/null)
        if [[ -n "$plugins_json" ]]; then
            # Parse JSON and download each system plugin
            local system_plugins=$(echo "$plugins_json" | grep -oP '"name"\s*:\s*"\K[^"]+' | while read plugin_name; do
                # Check if this plugin is a system plugin
                if grep -q '"is_system"\s*:\s*true' < <(grep -A5 "\"name\".*\"$plugin_name\"" <<< "$plugins_json"); then
                    echo "$plugin_name"
                fi
            done)

            for plugin in $system_plugins; do
                need_package "$plugin" "$target_dir" "plugin"
            done
        else
            print_warning "Could not fetch plugin list from server"
        fi
    fi

    print_success "Theme and plugin download complete"
}

# Download fresh core application files from distribution server and overlay
# them onto TARGET_DIR (the public_html directory in the build context).
# Theme/ and plugins/ subdirectories are excluded so freshly-downloaded
# themes and plugins are never overwritten by the empty stubs in the core archive.
# Gracefully warns and continues if the server is unreachable or download fails.
# Usage: download_core_archive TARGET_DIR
# Carry a release's signed tree manifest (RELEASE_MANIFEST + RELEASE_MANIFEST.sig,
# at the archive's top level) to a site root. The node's agent verifies every
# script it runs as root against this file; a tree without it refuses all
# script primitives, apply_update among them. upgrade.php does the same copy
# on every upgrade — this is the install-time half. A release that ships no
# manifest is left alone, silently: the agent reports that state itself.
# The key root verifies every package against (specs/package_signing.md WP1).
# The host converger writes it from the agent bundle in the tree on every
# tick; a tree that ships no bundle takes it from the upgrade server once,
# here, over TLS - the same trust this install just placed in the code it
# downloaded from there. Never over plain http, and never replacing a file
# that is already there.
write_release_verify_key() {
    local site_root="$1"
    local keys_file="${site_root}/config/release_verify_keys"
    local manifest="${site_root}/public_html/agent_dist/manifest.json"
    [ -f "$keys_file" ] && return 0
    if [ -f "$manifest" ] && grep -q '"signing_public_key"' "$manifest" 2>/dev/null; then
        return 0    # the converger writes it from the bundle
    fi
    case "$UPGRADE_SERVER" in
        https://*) ;;
        *)
            print_warning "Upgrade server $UPGRADE_SERVER is not https; the release verification key is not fetched over plain http. Installs and upgrades are refused until config/release_verify_keys exists."
            return 0
            ;;
    esac
    local keys
    keys="$(curl -sf --max-time 20 "${UPGRADE_SERVER}/utils/upgrade?serve-verify-key=1" 2>/dev/null \
        | grep -E '^[A-Za-z0-9+/]{43}=$' || true)"
    if [ -z "$keys" ]; then
        print_warning "Could not fetch the release verification key from $UPGRADE_SERVER; installs and upgrades are refused until config/release_verify_keys exists"
        return 0
    fi
    [ -d "${site_root}/config" ] || return 0
    printf '%s\n' "$keys" > "$keys_file" || return 0
    chown root:root "$keys_file" 2>/dev/null || true
    chmod 644 "$keys_file"
    print_success "Release verification key written from $UPGRADE_SERVER"
}

deploy_release_manifest() {
    local src_root="$1" dest_root="$2" mf
    for mf in RELEASE_MANIFEST RELEASE_MANIFEST.sig; do
        if [ -f "$src_root/$mf" ]; then
            cp "$src_root/$mf" "$dest_root/$mf"
        fi
    done
}

# Unpack a downloaded archive into DIR, a new folder of this run's own. What
# comes out is this account's, and nobody else can write it, whatever owners
# and modes the archive names. DIR keeps the mode it was made with.
unpack_download() {  # ARCHIVE DIR
    tar -xzf "$1" -C "$2" --no-same-owner --no-same-permissions --no-overwrite-dir 2>/dev/null
}

download_core_archive() {
    local target_dir="$1"

    print_step "Downloading fresh core archive from $UPGRADE_SERVER..."

    # Fetch upgrade metadata. `|| upgrade_info=""`: a plain assignment takes
    # curl's exit status, and under set -e an unreachable server ended the
    # whole install here with no message instead of falling back below.
    local upgrade_info
    upgrade_info=$(curl -sf --max-time 30 "${UPGRADE_SERVER}/utils/upgrade?serve-upgrade=1" 2>/dev/null) || upgrade_info=""
    if [[ -z "$upgrade_info" ]]; then
        print_warning "Could not reach $UPGRADE_SERVER — building with archive copy as-is"
        return 0
    fi

    # Extract core_location from JSON response and unescape \/ -> /
    local core_location
    core_location=$(echo "$upgrade_info" | grep -oP '"core_location"\s*:\s*"\K[^"]+' | sed 's/\\\//\//g')
    if [[ -z "$core_location" ]]; then
        print_warning "Upgrade server response missing core_location — building with archive copy as-is"
        return 0
    fi

    print_info "Core archive: $(basename "$core_location")"

    local tmp_archive tmp_extract
    tmp_archive=$(mktemp /tmp/joinery-core-XXXXXX.tar.gz)
    tmp_extract=$(mktemp -d /tmp/joinery-core-extract-XXXXXX)

    # Download
    if ! curl -sf --max-time 300 -o "$tmp_archive" "$core_location"; then
        print_warning "Failed to download core archive — building with archive copy as-is"
        rm -f "$tmp_archive"; rm -rf "${tmp_extract:?}"
        return 0
    fi

    # Extract
    if ! unpack_download "$tmp_archive" "$tmp_extract"; then
        print_warning "Failed to extract core archive — building with archive copy as-is"
        rm -f "$tmp_archive"; rm -rf "${tmp_extract:?}"
        return 0
    fi

    # Only public_html and the manifest are taken from it. config/ holds a copy
    # of a template no manifest lists.
    rm -rf "${tmp_extract:?}/config"
    if ! package_verified "$tmp_extract"; then
        print_warning "$(basename "$core_location") is not used: building with archive copy as-is"
        rm -f "$tmp_archive"; rm -rf "${tmp_extract:?}"
        return 0
    fi

    # Signed is not newest: an older release carries our signature too, with
    # the holes fixed since. The tree this install runs from is the floor.
    local have got
    have="$(head -1 "$target_dir/VERSION" 2>/dev/null | tr -d '[:space:]')"
    got="$(head -1 "$tmp_extract/public_html/VERSION" 2>/dev/null | tr -d '[:space:]')"
    if [ -n "$have" ] && { [ -z "$got" ] || [ "$(printf '%s\n%s\n' "$have" "$got" | sort -V | head -1)" != "$have" ]; }; then
        print_warning "$(basename "$core_location") holds core ${got:-of no version}, older than the ${have} this install runs from: building with archive copy as-is"
        rm -f "$tmp_archive"; rm -rf "${tmp_extract:?}"
        return 0
    fi

    # Overlay core files, skipping theme/ and plugins/ (already downloaded fresh)
    # .claude is a development artifact (Claude Code config) that must never ship to containers.
    if [[ -d "$tmp_extract/public_html" ]]; then
        rsync -a --exclude='theme/' --exclude='plugins/' --exclude='.claude' "$tmp_extract/public_html/" "$target_dir/"
        local rsync_rc=$?
        if [ "$rsync_rc" -eq 0 ]; then
            # The manifest must describe the tree that was just laid down, so
            # it comes from THIS archive, not the one the install started from.
            deploy_release_manifest "$tmp_extract" "$(dirname "$target_dir")"
            print_success "Core archive applied: $(basename "$core_location")"
        else
            print_warning "Core archive rsync failed (exit ${rsync_rc}) — container may be missing fresh core files"
        fi
    else
        print_warning "Core archive has unexpected structure — building with archive copy as-is"
    fi

    rm -f "$tmp_archive"; rm -rf "${tmp_extract:?}"
}

# The release's own agent binary, unpacked into DIR and checked against its
# manifest, which records the unpacked binary's sha256 as the agent's own
# update checks it.
unpack_release_agent() {  # DIR
    local dist_dir="$SCRIPT_DIR/../../public_html/agent_dist" arch gz want got
    case "$(uname -m)" in
        x86_64) arch="linux-amd64" ;;
        aarch64) arch="linux-arm64" ;;
        *) echo "no agent build for $(uname -m)"; return 1 ;;
    esac
    gz="$dist_dir/joinery-agent-${arch}.gz"
    if ! gunzip -c "$gz" > "$1/joinery-agent" 2>/dev/null; then
        echo "could not unpack the release's agent ($gz)"
        return 1
    fi
    want="$(tr -d '\n ' < "$dist_dir/manifest.json" 2>/dev/null | grep -o "\"${arch}\":{[^}]*}" | grep -o '"sha256":"[0-9a-f]*"' | cut -d'"' -f4)"
    got="$(sha256sum "$1/joinery-agent" | awk '{ print $1 }')"
    if [ -z "$want" ] || [ "$want" != "$got" ]; then
        echo "the release's agent ($gz) does not match its manifest"
        return 1
    fi
    chmod 755 "$1/joinery-agent"
}

# Is the package just unpacked at DIR one a release key signed, whole and with
# nothing added? A download runs as root on this machine, and TLS says only
# which server sent it. The keys are the ones this installer carries; PHP reads
# the signature where this machine has it, else the release's own agent does (a
# container host has no PHP), which also trusts what a later release told it.
# Said aloud when it is not: the caller decides whether it can go on without.
package_verified() {  # DIR
    local said="" rc=1 work
    work="$(mktemp -d /var/tmp/joinery-verify-XXXXXX)" || return 1
    if command -v php > /dev/null 2>&1 && php -r 'exit(function_exists("sodium_crypto_sign_verify_detached") ? 0 : 1);' 2>/dev/null; then
        cat "$SCRIPT_DIR"/release_keys/release/*.pub > "$work/keys" 2>/dev/null || true
        said="$(php "$SCRIPT_DIR/../../public_html/utils/verify_package.php" "$1" --fresh --keys="$work/keys" 2>&1)" && rc=0
    elif said="$(unpack_release_agent "$work")"; then
        said="$("$work/joinery-agent" verify-package "$1" 2>&1)" && rc=0
    else
        said="nothing on this machine can check it: ${said}"
    fi
    rm -rf "${work:?}"
    [ "$rc" -eq 0 ] || print_warning "Refused a download from $UPGRADE_SERVER: ${said}"
    return "$rc"
}

# Fetch one theme or plugin into the tree. Unpacked beside it, at the place its
# manifest names, and copied in only once its signature holds.
fetch_package() {  # NAME TARGET_DIR theme|plugin
    local name="$1" target_dir="$2" folder=theme query="" work rc=1
    [[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]*$ ]] || return 1
    if [ "$3" = plugin ]; then folder=plugins; query="&type=plugin"; fi
    work="$(mktemp -d /var/tmp/joinery-package-XXXXXX)" || return 1
    mkdir -p "$work/public_html/$folder"
    if curl -sfL --max-time 300 -o "$work/package.tar.gz" "${UPGRADE_SERVER}/utils/publish_theme?download=${name}${query}" \
            && unpack_download "$work/package.tar.gz" "$work/public_html/$folder" \
            && [ "$(ls -A "$work/public_html/$folder")" = "$name" ] \
            && [ -d "$work/public_html/$folder/$name" ] && [ ! -L "$work/public_html/$folder/$name" ] \
            && package_verified "$work/public_html/$folder/$name" \
            && cp -a "$work/public_html/$folder/$name" "$target_dir/$folder/"; then
        rc=0
    fi
    rm -rf "${work:?}"
    return "$rc"
}

# Download a single theme or plugin
# Usage: download_single_item NAME TARGET_DIR [TYPE]
#   TYPE is "theme" or "plugin" (defaults to trying both)
download_single_item() {
    local item_name="$1"
    local target_dir="$2"
    local item_type="${3:-auto}"
    local kind

    print_info "Downloading: $item_name"
    for kind in theme plugin; do
        if [[ "$item_type" == auto || "$item_type" == "$kind" ]] && fetch_package "$item_name" "$target_dir" "$kind"; then
            print_success "Downloaded ${kind}: $item_name"
            return 0
        fi
    done

    if [[ "$item_type" == auto ]]; then
        print_error "Failed to download: $item_name (not found as theme or plugin)"
    else
        print_error "Failed to download ${item_type}: $item_name"
    fi
    return 1
}

# A theme or plugin the site is built with: the system's own (the admin pages'
# theme is one) or one that was asked for. Without it no site is built.
need_package() {  # NAME TARGET_DIR [TYPE]
    download_single_item "$@" && return 0
    print_error "The site is not built: $1 could not be taken from $UPGRADE_SERVER (the reason is above)."
    print_error "Nothing was changed. Run the same command again to try again."
    exit 1
}

# Create a test site (copy from main site)
create_test_site() {
    local main_site="$1"
    local domain="$2"

    local test_site="${main_site}_test"
    local test_domain="test.${domain}"

    print_step "Creating test site: $test_site"

    # Deploy code (copy from main site to save time)
    local site_root="/var/www/html/$test_site"
    mkdir -p "$site_root"

    rsync -av --exclude='uploads/*' \
              --exclude='storage/*' \
              --exclude='cache/*' \
              --exclude='logs/*' \
              "/var/www/html/$main_site/public_html/" \
              "$site_root/public_html/" > /dev/null

    if [ -d "/var/www/html/$main_site/maintenance_scripts" ]; then
        rsync -av "/var/www/html/$main_site/maintenance_scripts/" \
                  "$site_root/maintenance_scripts/" > /dev/null
    fi

    # Run initialization (creates separate database)
    "$SCRIPT_DIR/_site_init.sh" "$test_site" "" "$test_domain"

    print_success "Test site created: $test_site"
}

#==============================================================================
# ENVIRONMENT DETECTION (from server_setup.sh)
#==============================================================================

# Detect if running in Docker (including during docker build)
is_docker() {
    # Check for running container
    [ -f /.dockerenv ] && return 0
    [ -f /run/.containerenv ] && return 0

    # Check cgroup for running container
    grep -q docker /proc/1/cgroup 2>/dev/null && return 0

    # Check for Docker build environment (no systemd running)
    [ ! -d /run/systemd/system ] && return 0

    return 1
}

# Check if Docker is installed and running
is_docker_available() {
    command -v "$(site_engine_bin)" &> /dev/null && site_engine info &> /dev/null 2>&1
}

# Check if bare-metal prerequisites are met
check_bare_metal_ready() {
    local missing=()

    command -v apache2 &> /dev/null || missing+=("Apache")
    command -v psql &> /dev/null || missing+=("PostgreSQL")
    command -v php &> /dev/null || missing+=("PHP")

    if [ ${#missing[@]} -gt 0 ]; then
        print_error "Missing prerequisites: ${missing[*]}"
        print_info "Run './install.sh server' first to set up the base server"
        return 1
    fi
    return 0
}

#==============================================================================
# SERVICE MANAGEMENT (from server_setup.sh)
#==============================================================================

# Prevent services from auto-starting during package installation (Docker)
prevent_service_start() {
    printf '#!/bin/sh\nexit 101' > /usr/sbin/policy-rc.d
    chmod +x /usr/sbin/policy-rc.d
}

# Allow services to auto-start again
allow_service_start() {
    rm -f /usr/sbin/policy-rc.d
}

# Service management that works in both Docker and traditional environments
service_start() {
    local service_name="$1"
    if is_docker; then
        service "$service_name" start || true
    else
        systemctl start "$service_name"
        systemctl enable "$service_name"
    fi
}

service_stop() {
    local service_name="$1"
    if is_docker; then
        service "$service_name" stop || true
    else
        systemctl stop "$service_name"
    fi
}

service_restart() {
    local service_name="$1"
    if is_docker; then
        service "$service_name" restart || true
    else
        systemctl restart "$service_name"
    fi
}

service_reload() {
    local service_name="$1"
    if is_docker; then
        service "$service_name" reload || true
    else
        systemctl reload "$service_name"
    fi
}

#==============================================================================
# SUBCOMMAND: docker - Install Docker on the server
#==============================================================================

# Install the siteless host agent on a Docker host and, if a management node
# URL is given, request to join it. Every fresh machine that runs our Docker
# gets the host agent as part of the install itself: a Docker host without an
# agent identity has no path for certificate renewal or site removal once SSH
# is gone (specs/docker_host_agent.md, specs/keyless_provisioning.md WP4). The
# binary ships in the release's agent_dist; nothing is downloaded. Never fails
# the Docker install — a host that is up but not yet enrolled is recoverable.
install_docker_host_agent() {
    local mgmt_url="$1"
    local node_name="$2"
    local dist_dir="$SCRIPT_DIR/../../public_html/agent_dist"

    print_step "Installing the Joinery host agent (siteless)..."
    if [ ! -f "$dist_dir/manifest.json" ]; then
        print_warning "No agent artifact at $dist_dir — skipping host agent install."
        print_warning "Re-run install.sh docker from a current release tree to place it; nothing else installs a host agent."
        return 0
    fi

    if ! "$SCRIPT_DIR/install_agent.sh" --siteless --dist-dir="$dist_dir"; then
        print_warning "Host agent install did not complete; the Docker host is up. Re-run install_agent.sh to retry."
        return 0
    fi
    print_success "Host agent installed and running"

    # The release's own support bundle, and with it the host converger: the
    # converge a bundle's arrival runs installs the converger's timer, which
    # runs the data root's tick. A host that never joins a management node
    # has no other way to get one; a host that joins gets newer bundles from
    # its management node. The agent holds these bytes to the checks a bundle
    # from a management node meets (signature, every file, the public log).
    if [ -f "$dist_dir/support_bundle.tar.gz" ]; then
        print_step "Installing the release's support bundle and the host converger..."
        local -a bundle_args=("$dist_dir/support_bundle.tar.gz")
        [ -f "$dist_dir/RELEASE_STATEMENT" ] && bundle_args+=(--statement="$dist_dir/RELEASE_STATEMENT")
        if joinery-agent bundle install "${bundle_args[@]}" \
            && systemctl is-active --quiet joinery-host-converger.timer; then
            print_success "Support bundle installed; the host converger runs every minute"
        else
            print_warning "This host has no running host converger: the support bundle or the converge that installs the converger did not complete (above)."
            print_warning "Retry with: joinery-agent bundle install ${bundle_args[*]}"
        fi
    else
        print_warning "No support bundle at $dist_dir: this host has no host converger until a management node sends one."
    fi

    if [ -n "$mgmt_url" ]; then
        print_step "Requesting to join $mgmt_url ..."
        # --no-wait: lodge the ask and move on. An approval may be hours away
        # and nobody is at this terminal; the running agent finishes the join
        # itself once it is approved. --name: what the plane's operator sees
        # in the pending list (the hostname here is usually "localhost").
        local -a join_args=(--management-node="$mgmt_url" --no-wait)
        [ -n "$node_name" ] && join_args+=(--name="$node_name")
        if joinery-agent join "${join_args[@]}"; then
            print_success "Join requested — approve it on the management node; the agent finishes the join itself (the host link is set automatically on approval)"
        else
            print_warning "Join request failed; run: joinery-agent join --management-node=$mgmt_url${node_name:+ --name=$node_name}"
        fi
    else
        print_info "Host agent installed but not joined (no --management-node given)."
        print_info "Enroll later with: joinery-agent join --management-node=URL"
    fi
}

# --- Docker daemon settings, and multi-tenant hosts --------------------------
# daemon.json is merged as JSON, one top-level key at a time, by
# _docker_daemon_json.sh (shared with docker_disk_pool.sh). Loaded on first
# use, which replaces this definition with the helper's: only a host with
# Docker on it edits daemon.json, so the base image build (install.sh server)
# never loads it and does not carry it.
docker_daemon_json_set() {  # KEY JSON_VALUE
    # Without the helper this stub is still the definition, and calling it
    # again would recurse until bash's stack gives out.
    . "$SCRIPT_DIR/_docker_daemon_json.sh" || { print_error "_docker_daemon_json.sh is missing beside install.sh ($SCRIPT_DIR)"; return 1; }
    docker_daemon_json_set "$@"
}

# Docker's user-namespace remapping (userns-remap) runs every container's ids
# as a range of unprivileged host ids (100000 and up), so root in a site
# container owns nothing on the host (specs/multi_tenant_docker_hosts.md WP5
# item 3). It is daemon-wide, and turning it on moves Docker's data under
# <data-root>/<uid>.<gid>, out of sight of every existing container, volume
# and image; so it is set only before Docker's first start or on a Docker host
# that has none of them yet.

docker_daemon_json_set_userns_remap() {
    if ! docker_daemon_json_set userns-remap '"default"'; then
        print_error "Could not set userns-remap in /etc/docker/daemon.json (is it valid JSON?)"
        return 1
    fi
    print_success "daemon.json: userns-remap on (root in a container is not root on this host)"
}

# The running daemon remaps ids, or this says so and fails.
docker_assert_remaps_ids() {
    . "$SCRIPT_DIR/_site_run_spec.sh"
    local remaps=0
    run_spec_docker_remaps_ids || remaps=$?
    case "$remaps" in
        0) print_success "Docker remaps user ids: container root is $(sed -n 's/^dockremap:\([0-9]*\):.*/uid \1/p' /etc/subuid | head -1) on this host"; return 0 ;;
        1) print_error "Docker is running without user-namespace remapping, which --multi-tenant needs" ;;
        *) print_error "Docker did not say whether it remaps user ids" ;;
    esac
    return 1
}

# --multi-tenant on a host that already has Docker: nothing to do if it
# remaps; turned on if Docker holds no container, volume or image; refused
# otherwise, since remapping would leave them under the old root for good.
docker_multi_tenant_existing() {
    . "$SCRIPT_DIR/_site_run_spec.sh"
    local remaps=0
    run_spec_docker_remaps_ids || remaps=$?
    case "$remaps" in
        0) print_success "Docker already remaps user ids"; return 0 ;;
        2) print_error "Docker did not say whether it remaps user ids; nothing was changed"; return 1 ;;
    esac
    local containers volumes images
    containers="$(docker ps -aq | wc -l)"
    volumes="$(docker volume ls -q | wc -l)"
    images="$(docker images -aq | wc -l)"
    if [ "$containers" -ne 0 ] || [ "$volumes" -ne 0 ]; then
        print_error "--multi-tenant needs a Docker host with no sites yet: this one has ${containers} container(s) and ${volumes} volume(s), which remapping would leave behind. Nothing was changed. Build a new host with install.sh docker --multi-tenant and move the sites onto it."
        return 1
    fi
    if [ "$images" -ne 0 ]; then
        print_error "--multi-tenant would strand this host's ${images} image(s) under Docker's old root, where nothing removes them. Nothing was changed. Remove them first (docker system prune -a), then run this again; joinery-base is rebuilt on the first site."
        return 1
    fi
    # The folders the restart makes under remapping are born with the project
    # Docker numbers its layer caps above (docker_disk_pool.sh, TWO
    # NUMBERINGS); create gives Docker's data-root that project.
    if bash "$SCRIPT_DIR/docker_disk_pool.sh" check; then
        bash "$SCRIPT_DIR/docker_disk_pool.sh" create >/dev/null || return 1
    fi
    docker_daemon_json_set_userns_remap || return 1
    systemctl restart docker || { print_error "Docker did not restart with userns-remap"; return 1; }
    docker_assert_remaps_ids
}

# The walls between each site and the host, between sites, and to port 25 and
# the cloud's metadata address; a reboot after a kernel update
# (multi_tenant_host.sh; specs/multi_tenant_docker_hosts.md WP5); and the
# proxy's default site for a name no site claims (proxy_default_site.sh, WP8);
# and what its sites may install (host_restrictions.sh, spec host_restrictions).
# Run on every --multi-tenant install, so a host set up before either existed
# gains it; a host without them is refused before its agent joins.
multi_tenant_host_install() {
    print_step "Walling sites off from the host and from each other..."
    if ! bash "$SCRIPT_DIR/multi_tenant_host.sh" install; then
        print_error "The site walls could not be installed; this host must not take sites until they are. Run this again once the error above is fixed."
        return 1
    fi
    print_success "Site walls loaded, and kept at every boot; kernel updates reboot the host"
    # A name no site here claims would otherwise reach whichever site Apache
    # loads first, with that site's certificate (proxy_default_site.sh, WP8).
    print_step "Answering names no site here serves with a plain page..."
    if ! bash "$SCRIPT_DIR/proxy_default_site.sh" install; then
        print_error "The proxy's default site could not be installed; this host must not take sites until it is, or an unknown name shows another site. Run this again once the error above is fixed."
        return 1
    fi
    print_success "Unknown names get a plain page, never another site"
    # What the sites here may not do: each is a customer's, and its
    # superadmin is not ours to trust with code we did not build
    # (host_restrictions.sh; specs/host_restrictions.md). Every site
    # container mounts the file read-only; a site is refused without it.
    print_step "Restricting what the sites here may install..."
    if ! bash "$SCRIPT_DIR/host_restrictions.sh" multi-tenant; then
        print_error "The host's restrictions could not be written; this host must not take sites until they are. Run this again once the error above is fixed."
        return 1
    fi
    print_success "Sites here install only signed plugins and themes"
}

# A new host whose sites run on the site container engine, our own build of
# Podman (specs/site_container_engine.md WP2), in Docker's place: install.sh
# docker --site-engine. Opt-in until the admin scripts and the agent speak to it
# (WP3, WP4); then it is how every new host is made. The data root holds the
# engine's storage, as it holds Docker's; each site gets its own block of ids
# where Docker would remap them all to one, so the host's restrictions are
# written as on a remapping Docker host.
do_site_engine_host() {  # MGMT_NODE_URL NODE_NAME MULTI_TENANT DATA_ROOT NO_OUTBOUND_LIMITS
    local mgmt="$1" node="$2" multi="$3" data_root="$4" no_outbound="$5" rc=0
    print_header "Site Container Engine Host"
    if [ "$EUID" -ne 0 ]; then
        print_error "This command must be run as root (use sudo)"
        exit 1
    fi
    if command -v dockerd > /dev/null 2>&1 || command -v docker > /dev/null 2>&1; then
        print_error "Docker is installed on this host. The site container engine is for a new host: build one with install.sh docker --site-engine and move the sites onto it."
        exit 1
    fi
    # Before anything is made: the engine runs only on the release it is built on (B30).
    bash "$SCRIPT_DIR/install_site_engine.sh" preflight || exit 1

    early_memory
    slim_os

    print_step "Making the data root (/srv/joinery) for the engine's storage..."
    # A multi-tenant host's data is its sites, and each site's disk allowance is
    # promised out of the data root's size now: it takes the whole disk up front
    # rather than a modest first size grown as it fills (hosting_launch B4).
    if [ "$multi" -eq 1 ] && [ -z "$data_root" ]; then
        data_root="all"
    fi
    bash "$SCRIPT_DIR/joinery_data_root.sh" check > /dev/null 2>&1 || rc=$?
    case "$rc" in
        0) data_root_is_as_asked || exit 1
           print_success "The data root is mounted" ;;
        2) if [ "$ENCRYPTED_DATA_ROOT" -eq 1 ]; then
               encrypted_data_root_prepare || exit 1
               bash "$SCRIPT_DIR/joinery_data_root.sh" create --encrypted $(no_tpm2_flag) ${data_root:+"$data_root"} || exit 1
           else
               bash "$SCRIPT_DIR/joinery_data_root.sh" create ${data_root:+"$data_root"} || exit 1
           fi
           print_success "The data root is made: XFS with project quotas, grown as it fills" ;;
        *) print_error "This host has a data root that is not mounted: $(bash "$SCRIPT_DIR/joinery_data_root.sh" check 2>&1 || true). Nothing was changed."
           exit 1 ;;
    esac

    print_step "Installing the site container engine..."
    bash "$SCRIPT_DIR/install_site_engine.sh" converge "$UPGRADE_SERVER" || exit 1
    if ! site_engine_is_podman; then
        print_error "No site container engine was installed: this release tree names none (site_engine/ENGINE). Use a release that ships one."
        exit 1
    fi
    if ! site_engine info > /dev/null 2>&1; then
        print_error "The site container engine is installed but does not answer: $(site_engine info 2>&1 | tail -n 1)"
        exit 1
    fi
    print_success "Site container engine: $(bash "$SCRIPT_DIR/install_site_engine.sh" status | sed -n 's/^engine=//p')"
    # The disk pool, before the first layer: the engine's layer folder carries
    # the project its layer caps are numbered above (docker_disk_pool.sh).
    bash "$SCRIPT_DIR/docker_disk_pool.sh" create || exit 1

    # Every site's ids are its own here, so a site runs only where the host's
    # restrictions are (run_spec_restrictions_present), as on a remapping Docker host.
    bash "$SCRIPT_DIR/host_restrictions.sh" init || exit 1
    if [ "$multi" -eq 1 ]; then
        multi_tenant_host_install || exit 1
    fi
    configure_ssh_access
    outbound_limits_install 0 "$no_outbound"
    host_housekeeping
    install_docker_host_agent "$mgmt" "$node"
    print_success "Site container engine host ready"
}

do_docker_install() {
    local MGMT_NODE_URL=""
    local NODE_NAME=""
    local MULTI_TENANT=0
    local DATA_ROOT=""
    local arg
    local NO_OUTBOUND_LIMITS=0 ALLOW_OLD_KERNEL=0
    for arg in "$@"; do
        case "$arg" in
            --allow-old-kernel) ALLOW_OLD_KERNEL=1 ;;
            --management-node=*) MGMT_NODE_URL="${arg#--management-node=}" ;;
            --node-name=*) NODE_NAME="${arg#--node-name=}" ;;
            --multi-tenant) MULTI_TENANT=1 ;;
            --data-root=*) DATA_ROOT="${arg#--data-root=}" ;;
            --encrypted-data-root) ENCRYPTED_DATA_ROOT=1 ;;
            --recovery-public-key=*) RECOVERY_PUBLIC_KEY="${arg#--recovery-public-key=}" ;;
            --no-tpm2) NO_TPM2=1 ;;
            --no-outbound-limits) NO_OUTBOUND_LIMITS=1 ;;
            --site-engine) SITE_ENGINE_HOST=1 ;;
            --keep-root-login) KEEP_ROOT_LOGIN=1 ;;
            --no-slim) SLIM=no ;;
            --slim) SLIM=yes ;;
            --outbound-*) consume_outbound_flag "$arg" || { print_error "Unknown option for docker: $arg"; exit 1; } ;;
            *) consume_global_flag "$arg" || { print_error "Unknown option for docker: $arg"; exit 1; } ;;
        esac
    done
    confirm_sealed_install
    no_tpm2_needs_encryption
    kernel_floor_check "$ALLOW_OLD_KERNEL" || exit 1

    if [ "${SITE_ENGINE_HOST:-0}" -eq 1 ]; then
        do_site_engine_host "$MGMT_NODE_URL" "$NODE_NAME" "$MULTI_TENANT" "$DATA_ROOT" "$NO_OUTBOUND_LIMITS"
        return
    fi

    print_header "Docker Installation"

    # Check if running as root
    if [ "$EUID" -ne 0 ]; then
        print_error "This command must be run as root (use sudo)"
        exit 1
    fi
    # One engine per host: Docker beside the site container engine would be
    # what every engine-less fallback reaches instead of a refusal.
    if site_engine_is_podman; then
        print_error "This host's sites run on the site container engine; Docker is not installed beside it. Nothing was changed. Run install.sh docker --site-engine to converge it."
        exit 1
    fi

    early_memory
    slim_os

    print_step "Checking Docker installation..."

    if command -v docker &> /dev/null; then
        DOCKER_VERSION=$(docker --version)
        print_success "Docker is already installed: $DOCKER_VERSION"

        # Verify Docker is running
        if ! docker info &> /dev/null; then
            print_warning "Docker daemon is not running. Starting Docker..."
            systemctl start docker
            sleep 2
            if ! docker info &> /dev/null; then
                print_error "Failed to start Docker daemon"
                exit 1
            fi
            print_success "Docker daemon started"
        else
            print_success "Docker daemon is running"
        fi
        # The data root goes under Docker before its first start. A host
        # Docker is already on keeps its data where it is (moving it is
        # joinery_data_root.sh migrate's); asked for one, it says so.
        if bash "$SCRIPT_DIR/docker_disk_pool.sh" check; then
            data_root_is_as_asked || exit 1
            print_success "Docker keeps its data on the data root (/srv/joinery/docker)"
        elif [ -n "$DATA_ROOT" ]; then
            print_error "--data-root must be made before Docker is installed, and Docker is already on this host. Build a new host with install.sh docker --data-root=${DATA_ROOT} and move the sites onto it."
            exit 1
        elif [ "$ENCRYPTED_DATA_ROOT" -eq 1 ]; then
            print_error "--encrypted-data-root is for a new host, and Docker is already on this one. Build a new host with install.sh docker --encrypted-data-root and move the sites onto it."
            exit 1
        else
            print_info "Docker keeps its data where it is: it was installed before this host had a data root"
        fi
        if [ "$MULTI_TENANT" -eq 1 ]; then
            docker_multi_tenant_existing || exit 1
            multi_tenant_host_install || exit 1
        fi
        # Do NOT exit here: an existing Docker host still needs its
        # housekeeping and its host agent installed and (if a URL was given)
        # joined — the whole point on a keyless machine.
        configure_ssh_access
        outbound_limits_install 0 "$NO_OUTBOUND_LIMITS"
        host_housekeeping
        install_docker_host_agent "$MGMT_NODE_URL" "$NODE_NAME"
        if [ "$QUIET_MODE" -eq 1 ]; then
            echo -e "${GREEN}Docker installation complete!${NC}"
        else
            print_success "Docker installation complete!"
        fi
        return 0
    fi

    print_info "Docker is not installed"

    # A prompt that cannot be answered is a decision, not an error. With no
    # terminal on stdin (CI, cloud-init, piped ssh) the prompt's default
    # applies; a bare read here would return 1 at EOF and end the script
    # under set -e with no message at all.
    if [ "$ASSUME_YES" -eq 1 ]; then
        print_info "Auto-accepting Docker installation (-y flag)"
    elif [ ! -t 0 ]; then
        print_info "Proceeding with Docker installation (no terminal to prompt on)"
    else
        echo ""
        read -p "Would you like to install Docker now? [Y/n] " -n 1 -r || true
        echo ""

        if [[ $REPLY =~ ^[Nn]$ ]]; then
            print_info "Docker installation cancelled"
            exit 0
        fi
    fi

    # Every new Docker host remaps user ids, whatever it serves: root in a
    # container is then an unprivileged host uid, so a breakout from a
    # single-site host lands without root too (multi_tenant_host_hardening D11).
    # Set before the package installs: it starts the daemon, and remapping
    # must be on from that first start.
    docker_daemon_json_set_userns_remap || exit 1

    # The data root too (specs/one_data_root.md D4), on every new Docker host:
    # the package starts the daemon, which would make its data on the root
    # disk, with no disk limits.
    print_step "Making the data root (/srv/joinery) for Docker's data..."
    # A multi-tenant host takes the whole disk up front: its sites' allowances
    # are promised out of the data root's size now (hosting_launch B4).
    if [ "$MULTI_TENANT" -eq 1 ] && [ -z "$DATA_ROOT" ]; then
        DATA_ROOT="all"
    fi
    if [ "$ENCRYPTED_DATA_ROOT" -eq 1 ]; then
        encrypted_data_root_prepare || exit 1
        bash "$SCRIPT_DIR/docker_disk_pool.sh" create --encrypted $(no_tpm2_flag) ${DATA_ROOT:+"$DATA_ROOT"} || exit 1
    fi
    bash "$SCRIPT_DIR/docker_disk_pool.sh" create ${DATA_ROOT:+"$DATA_ROOT"} || exit 1
    print_success "Docker keeps its data at /srv/joinery/docker: XFS with project quotas, grown as it fills (docker_disk_pool.sh)"

    print_step "Installing Docker..."

    # Update packages
    apt_update

    # Install prerequisites
    apt-get install -y ca-certificates curl gnupg lsb-release

    # Add Docker's GPG key. --batch --yes: a key left by an earlier Docker
    # install is replaced, where gpg would otherwise ask on a terminal there is
    # none of and stop the install.
    mkdir -m 0755 -p /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg | gpg --batch --yes --dearmor -o /etc/apt/keyrings/docker.gpg

    # Add Docker repository
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu $(lsb_release -cs) stable" | tee /etc/apt/sources.list.d/docker.list > /dev/null

    # Install Docker
    apt_update
    apt-get install -y docker-ce docker-ce-cli containerd.io

    # Verify installation
    if command -v docker &> /dev/null; then
        print_success "Docker installed successfully"
        DOCKER_VERSION=$(docker --version)
        print_info "$DOCKER_VERSION"

        # Start Docker
        systemctl start docker
        systemctl enable docker

        if docker info &> /dev/null; then
            print_success "Docker daemon is running"
        else
            print_warning "Docker installed but daemon is not running"
        fi
        docker_assert_remaps_ids || exit 1
        # A site on a remapping host runs only where the host's restrictions
        # directory is (run_spec_restrictions_present); a single-site host's
        # says nothing is refused, and --multi-tenant adds its set.
        bash "$SCRIPT_DIR/host_restrictions.sh" init || exit 1
        if [ "$MULTI_TENANT" -eq 1 ]; then
            multi_tenant_host_install || exit 1
        fi
    else
        print_error "Docker installation failed"
        print_info "/etc/docker/daemon.json keeps userns-remap, so a later Docker install on this host comes up remapped"
        exit 1
    fi

    # Block external access to Docker-exposed Postgres ports (9080-9099).
    # Our convention publishes container Postgres on host ports 908X (5432 in-container).
    # UFW can't do this — Docker's DNAT rewrites the dst port before the filter INPUT
    # chain runs, so ufw deny on 9080-9099 is silently ignored. DOCKER-USER is Docker's
    # official admin-rules hook (runs in FORWARD). --ctorigdstport matches the original
    # pre-NAT port recorded in conntrack. Loopback traffic bypasses eth0 and this rule,
    # so `ssh -L 908X:localhost:908X` tunnels still work.
    # Toggle off: iptables -D DOCKER-USER -i <iface> -p tcp -m conntrack --ctorigdstport 9080:9099 -j DROP && netfilter-persistent save
    print_step "Blocking external access to Docker Postgres ports 9080-9099..."
    apt-get install -y iptables-persistent
    PUBLIC_IFACE=$(ip route | awk '/^default/ {print $5; exit}')
    if [ -z "$PUBLIC_IFACE" ]; then
        print_warning "Could not detect public interface — skipping DOCKER-USER rule"
    elif iptables -C DOCKER-USER -i "$PUBLIC_IFACE" -p tcp -m conntrack --ctorigdstport 9080:9099 -j DROP 2>/dev/null; then
        print_success "Postgres ports 9080-9099 already blocked on $PUBLIC_IFACE"
    else
        iptables -I DOCKER-USER -i "$PUBLIC_IFACE" -p tcp -m conntrack --ctorigdstport 9080:9099 -j DROP
        netfilter-persistent save
        print_success "Postgres ports 9080-9099 blocked on $PUBLIC_IFACE (tunnels still work)"
    fi
    # The same over IPv6, where a site's network carries it (Docker keeps a
    # DOCKER-USER chain in ip6tables too). The interface carrying the IPv6
    # default route can differ from the IPv4 one.
    PUBLIC_IFACE6=$(ip -6 route | awk '/^default/ {print $5; exit}')
    if [ -z "$PUBLIC_IFACE6" ]; then
        print_info "No IPv6 route out - no IPv6 DOCKER-USER rule needed"
    elif ! ip6tables -L DOCKER-USER -n > /dev/null 2>&1; then
        print_warning "Docker keeps no IPv6 DOCKER-USER chain here - Postgres ports 9080-9099 are not blocked over IPv6"
    elif ip6tables -C DOCKER-USER -i "$PUBLIC_IFACE6" -p tcp -m conntrack --ctorigdstport 9080:9099 -j DROP 2>/dev/null; then
        print_success "Postgres ports 9080-9099 already blocked over IPv6 on $PUBLIC_IFACE6"
    else
        ip6tables -I DOCKER-USER -i "$PUBLIC_IFACE6" -p tcp -m conntrack --ctorigdstport 9080:9099 -j DROP
        netfilter-persistent save
        print_success "Postgres ports 9080-9099 blocked over IPv6 on $PUBLIC_IFACE6"
    fi

    configure_ssh_access
    outbound_limits_install 0 "$NO_OUTBOUND_LIMITS"
    host_housekeeping
    install_docker_host_agent "$MGMT_NODE_URL" "$NODE_NAME"

    if [ "$QUIET_MODE" -eq 1 ]; then
        echo -e "${GREEN}Docker installation complete!${NC}"
    else
        print_success "Docker installation complete!"
    fi
}

#==============================================================================
# SITE LIMITS - a site's memory, CPU ceiling and disk allowance changed without a
# rebuild (sysadmin_tools/site_limits.sh, the site_limits agent word;
# specs/multi_tenant_docker_hosts.md WP6). A flag left out keeps that limit.
#==============================================================================

do_site_limits() {
    local site="" memory=keep cpus=keep disk=keep arg
    for arg in "$@"; do
        case "$arg" in
            --memory=*) memory="${arg#--memory=}" ;;
            --cpus=*)   cpus="${arg#--cpus=}" ;;
            --disk=*)   disk="${arg#--disk=}" ;;
            -*) consume_global_flag "$arg" || { print_error "Unknown option for site-limits: $arg"; exit 1; } ;;
            *) [ -z "$site" ] && site="$arg" || { print_error "site-limits takes one site name"; exit 1; } ;;
        esac
    done
    if [ -z "$site" ] || [ "$memory$cpus$disk" = "keepkeepkeep" ]; then
        print_error "usage: install.sh site-limits SITENAME [--memory=SIZE] [--cpus=N] [--disk=SIZE]"
        exit 1
    fi
    [ "$EUID" -eq 0 ] || { print_error "This command must be run as root (use sudo)"; exit 1; }
    local out rc=0
    out="$(bash "$SCRIPT_DIR/../sysadmin_tools/site_limits.sh" "$site" "$memory" "$cpus" "$disk")" || rc=$?
    [ "$rc" -eq 0 ] || exit "$rc"
    printf '%s\n' "$out"
    [[ "$out" == *'"done":true'* ]] || { print_error "${site}'s limits were not all changed; the object above says why"; exit 1; }
    print_success "${site}'s limits are changed and recorded in its run spec"
}

#==============================================================================
# OUTBOUND LIMITS - every docker and server install (outbound_limits.sh)
#==============================================================================

# What each site may open toward the outside: a rate on new connections, a cap
# on those open at once, and no UDP (specs/node_outbound_and_transfer.md WP3),
# and how fast it may send (WP4), at the figures OUTBOUND_FIGURE_ARGS gives
# (WP5). A machine nobody configured carries them; --no-outbound-limits turns
# them off. A machine where they cannot be put in force still installs: the
# unit says why in the host report, and its timer tries again.
outbound_limits_install() {  # WEB_USER(0|1) OFF(0|1)
    local args=()
    [ "$1" -eq 1 ] && args+=(--web-user)
    [ "$2" -eq 1 ] && args+=(--off)
    args+=("${OUTBOUND_FIGURE_ARGS[@]+"${OUTBOUND_FIGURE_ARGS[@]}"}")
    print_step "Setting outbound connection limits..."
    if bash "$SCRIPT_DIR/outbound_limits.sh" install "${args[@]}"; then
        # What the unit did, not what was asked: an owner's earlier off stands.
        if grep -qx 'state=off' /run/joinery/outbound_limits.status 2>/dev/null; then
            print_success "Outbound limits: off on this machine (sudo joinery-limits on turns them on)"
        else
            print_success "Outbound limits: in force, and kept at every boot (sudo joinery-limits status)"
        fi
    else
        print_warning "The outbound limits are not in force - see the lines above (sudo joinery-limits status)"
    fi
}

# The kernel floor: Linux 6.12, the first whose Landlock (ABI 6) scopes signals
# and abstract Unix sockets, which the parser jail's fence needs
# (joinery_jail/landlock.go, minLandlockABI). Below it the launcher refuses
# every run, so a site installs and answers while no upload is processed: no
# image sizes, no file-type check, no document text, no PDF. Ubuntu 26.04
# ships a newer kernel, so the release check passes this for a machine that
# boots its own; it does not for Ubuntu 26.04 running as a container on an
# older host (an LXC guest, a Docker host on 24.04), where the kernel is the
# host's. Checked by `server`, by `docker`, whose site containers run on this
# machine's kernel, and by `site`. The base image build runs `server` inside a
# build, on the host's kernel, after the host command has decided: its
# Dockerfile passes --allow-old-kernel. A floor, not a proof: a newer kernel
# with Landlock switched off passes here and is caught by the launcher's own
# proof run (the site's admin notice and health check).
# $1 is 1 to warn and go on: --allow-old-kernel was given, or `site` is making
# again a site that is already here.
KERNEL_FLOOR_MAJOR=6
KERNEL_FLOOR_MINOR=12
kernel_floor_check() {  # ALLOW
    local release major minor
    release="${INSTALL_KERNEL_RELEASE:-$(uname -r)}"   # the variable is for tests only
    if [[ "$release" =~ ^([0-9]+)\.([0-9]+) ]]; then
        major=$((10#${BASH_REMATCH[1]})); minor=$((10#${BASH_REMATCH[2]}))
        if [ "$major" -gt "$KERNEL_FLOOR_MAJOR" ] \
            || { [ "$major" -eq "$KERNEL_FLOOR_MAJOR" ] && [ "$minor" -ge "$KERNEL_FLOOR_MINOR" ]; }; then
            return 0
        fi
    fi
    if [ "${1:-0}" -eq 1 ]; then
        print_warning "Kernel ${release:-unknown} is older than Linux ${KERNEL_FLOOR_MAJOR}.${KERNEL_FLOOR_MINOR}. Proceeding: --allow-old-kernel was given, or this site is already here."
        print_warning "Uploaded files may not be processed on this kernel (no image sizes, no file-type check, no document text, no PDF); the site's admin pages say so when they are not."
        return 0
    fi
    print_error "Unsupported kernel: ${release:-unknown}"
    echo ""
    echo "Joinery requires Linux ${KERNEL_FLOOR_MAJOR}.${KERNEL_FLOOR_MINOR} or later. Every uploaded file is read inside a"
    echo "sandbox that this kernel cannot make, so on it uploads are saved and never"
    echo "processed: a new picture does not show and a document's text is not read."
    echo ""
    echo "Ubuntu 26.04 ships a new enough kernel. If this machine is Ubuntu 26.04 and"
    echo "still shows an older one, it is a container running on another machine's"
    echo "kernel: upgrade that host, or install on a virtual machine instead."
    echo ""
    echo "To proceed anyway, with uploads unprocessed:"
    echo -e "  ${BLUE}add --allow-old-kernel${NC}"
    echo ""
    return 1
}

# Whether a site of this name is already on this machine: a container host
# keeps its run spec, a bare-metal server its folder. Empty name: no.
site_is_here() {  # SITENAME
    [ -n "${1:-}" ] || return 1
    # Loaded here: nothing before this point in `site` has. A container host
    # always has the helper beside install.sh (do_site_docker loads it without
    # asking); a bare-metal run from a lone install.sh has no run specs.
    if [ -f "$SCRIPT_DIR/_site_run_spec.sh" ]; then
        . "$SCRIPT_DIR/_site_run_spec.sh"
        run_spec_exists "$1" && return 0
    fi
    [ -d "${SITE_IS_HERE_WEB_ROOT:-/var/www/html}/$1/public_html" ]   # the variable is for tests only
}

# install.sh server: the bare-metal setup, then the limits on the web server's
# user and sshd's hardening. Kept out of do_server_setup, which the joinery-base image build runs
# and hashes; an image has no host of its own to limit.
do_server() {
    local NO_OUTBOUND_LIMITS=0 ALLOW_OLD_KERNEL=0 arg
    local rest=()
    for arg in "$@"; do
        case "$arg" in
            --allow-old-kernel) ALLOW_OLD_KERNEL=1 ;;
            --no-outbound-limits) NO_OUTBOUND_LIMITS=1 ;;
            --outbound-ceiling=*|--outbound-conn-rate=*|--outbound-conn-burst=*|--outbound-open-conns=*|--outbound-set-by=plane) consume_outbound_flag "$arg" ;;
            --keep-root-login) KEEP_ROOT_LOGIN=1 ;;
            --no-slim) SLIM=no ;;
            --slim) SLIM=yes ;;
            # Read here as well as in do_server_setup, which is handed them:
            # the note below must know whether to ask.
            -y|--yes|-q|--quiet) consume_global_flag "$arg"; rest+=("$arg") ;;
            *) rest+=("$arg") ;;
        esac
    done
    confirm_sealed_install
    kernel_floor_check "$ALLOW_OLD_KERNEL" || exit 1
    do_server_setup "${rest[@]+"${rest[@]}"}"
    is_docker || outbound_limits_install 1 "$NO_OUTBOUND_LIMITS"
    is_docker || configure_ssh_access
}

#==============================================================================
# HOST HOUSEKEEPING - runs on every docker and server install, never prompts
#==============================================================================

# Everything here is idempotent and locks nobody out, so it needs no gate and
# no confirmation. SSH login is NOT here: configure_ssh_access turns it off
# at install; the timer never touches it.
host_housekeeping() {
    print_header "Host Housekeeping"

    # --- fail2ban and Apache client logging: host_housekeeping.sh ---
    # The one implementation, shared with the host timer (CORE_INSTALLERS in
    # _plugin_installers_start.sh) and the agent's fail2ban recipe. It writes
    # the jails as drop-ins under jail.d, removes the jail.local an older
    # install left (a copy of jail.conf plus a second [sshd], which fail2ban
    # 1.0.2 refuses to start on), and PROVES the service is active.
    print_step "Configuring fail2ban and Apache client logging..."
    if bash "$SCRIPT_DIR/host_housekeeping.sh"; then
        print_success "fail2ban: active (SSH: ban for 1h after 3 failures in 10m; Apache jails behind mod_remoteip)"
    else
        print_warning "fail2ban is not running - see the lines above; the host timer retries on every converge"
    fi

    # --- journald size limit ---
    print_step "Capping systemd journal size..."
    # One definition, shared with host_housekeeping.sh (_host_files.sh).
    . "$SCRIPT_DIR/_host_files.sh"
    host_files_write_journald_limit /etc/systemd/journald.conf.d/size-limit.conf
    systemctl restart systemd-journald
    print_success "journald: capped at 100M"

    # --- Docker BuildKit GC policy ---
    if command -v docker &> /dev/null; then
        print_step "Configuring Docker BuildKit GC policy..."
        local DAEMON_JSON="/etc/docker/daemon.json"
        if [ -f "$DAEMON_JSON" ] && grep -q '"builder"' "$DAEMON_JSON"; then
            print_info "daemon.json already has builder config — skipping"
        elif docker_daemon_json_set builder '{"gc":{"enabled":true,"defaultKeepStorage":"2GB"}}'; then
            systemctl reload docker 2>/dev/null || true
            print_success "Docker BuildKit GC: auto-prune to 2GB"
        else
            print_warning "Could not add the BuildKit GC policy to ${DAEMON_JSON} (is it valid JSON?)"
        fi

        # --- Orphaned build dir scan ---
        print_step "Removing orphaned build directories..."
        local ORPHANS
        ORPHANS=$(find ~ -maxdepth 1 -type d -name 'joinery-docker-build-*' 2>/dev/null)
        if [ -n "$ORPHANS" ]; then
            echo "$ORPHANS" | xargs rm -rf
            print_success "Orphaned build directories removed"
        else
            print_success "No orphaned build directories found"
        fi
    fi

    # --- Swap: compressed memory ---
    # host_swap.sh, the installer the host converger runs too: swap is zram,
    # compressed memory that never reaches a disk, so an idle worker's pages
    # (an open vault window's key among them) are never written anywhere. A
    # swap file through dm-crypt over a loop device locked a 1 GB machine up
    # under memory pressure; an encrypted one an older install made is retired.
    print_step "Configuring swap..."
    if bash "$SCRIPT_DIR/host_swap.sh"; then
        print_success "Swap: compressed memory (zram)"
    else
        print_warning "Swap: host_swap.sh did not finish; the host converger tries again"
    fi

    # --- apport: off ---
    # kernel.core_pattern pipes cores to apport on Ubuntu, and the kernel
    # ignores the core rlimit for a pipe: apport reads the whole core (an open
    # vault window's key included) into /var/crash whatever rlimit_core says.
    print_step "Disabling apport..."
    if [ -f /etc/default/apport ]; then
        sed -i 's/^enabled=1/enabled=0/' /etc/default/apport
    fi
    systemctl disable --now apport > /dev/null 2>&1 || true
    print_success "apport disabled"

    # --- Truncate btmp ---
    print_step "Truncating failed-login logs..."
    truncate -s 0 /var/log/btmp 2>/dev/null || true
    truncate -s 0 /var/log/btmp.1 2>/dev/null || true
    print_success "btmp logs cleared"
}

#==============================================================================
# SUBCOMMAND: build-base - Build the shared joinery-base image
#==============================================================================

# Hash the do_server_setup function body so we can label the base image and
# detect drift later. Whole-file hash produces too many false positives when
# unrelated functions change. The range end is `^}$` (bare closing brace on
# its own line), not `^}`, because do_server_setup contains heredocs with
# `};` lines that would otherwise truncate the range.
compute_install_sh_hash() {
    awk '/^do_server_setup\(\) \{/,/^\}$/' "$SCRIPT_DIR/install.sh" \
        | sha256sum | cut -c1-16
}

# The package fixes ahead of Ubuntu (specs/package_fixes_ahead_of_ubuntu.md
# WP4) a base built now takes: the sources the base installs that this host
# pins now, one "<source> <version>" a line. A source handed back still has
# its directory here while the release names it, but no pin, so it is not
# taken again.
package_fixes_for_base() {
    local ipf="$SCRIPT_DIR/install_package_fixes.sh"
    [ -f "$ipf" ] || return 0
    bash "$ipf" pinned --base 2>/dev/null || true
}
# A package fix pinned (install_package_fixes.sh, or copied into a site
# containers' base) whose binary this system already has at a newer Ubuntu
# version: at priority 1001 apt would have to downgrade it, and apt upgrade -y
# refuses a downgrade, so every base build would fail. The pin is dropped, and
# the newer build stays (reviewer2 G6). On a machine the converge already
# leaves such a pin out; this is for the image, whose Ubuntu base is pulled
# fresh and may carry a build newer than the host's.
package_fix_pins_hold_no_downgrade() {
    local pref pin_v pkg inst
    for pref in /etc/apt/preferences.d/joinery-fix-*.pref; do
        [ -f "$pref" ] || continue
        pin_v="$(sed -n 's/^Pin: version //p' "$pref")"
        [ -n "$pin_v" ] || continue
        for pkg in $(sed -n 's/^Package: //p' "$pref"); do
            inst="$(dpkg-query -W -f '${db:Status-Abbrev} ${Version}' "$pkg" 2>/dev/null | awk '$1 ~ /^.i/ {print $2}')"
            if [ -n "$inst" ] && dpkg --compare-versions "$inst" gt "$pin_v"; then
                print_info "package fix pin $(basename "$pref") dropped: ${pkg} ${inst} is installed, newer than ${pin_v}"
                rm -f "$pref"
                break
            fi
        done
    done
}

# What the base's joinery.package_fixes label says for those: the sorted
# "<source>=<version>" list, comma-joined, or "none".
package_fixes_label() {
    local l
    l="$(package_fixes_for_base | awk 'NF == 2 {print $1 "=" $2}' | sort | paste -sd ',')"
    printf '%s\n' "${l:-none}"
}

do_build_base() {
    local arg FRESH=0 MEM_FLAGS=()
    for arg in "$@"; do
        if [ "$arg" = "--fresh" ]; then FRESH=1; continue; fi
        if [[ "$arg" == --memory=* ]]; then
            [[ "${arg#--memory=}" =~ ^[1-9][0-9]{0,5}[kmg]$ ]] || { print_error "${arg} is not a memory size (1536m, 2g)"; exit 1; }
            MEM_FLAGS=(--memory "${arg#--memory=}"); continue
        fi
        consume_global_flag "$arg" || { print_error "Unknown option for build-base: $arg"; exit 1; }
    done
    # --fresh: Ubuntu's image pulled again and no layer taken from the cache.
    # Without both, an unchanged install.sh gets back the cached layer whose
    # apt upgrade ran when it was first built, as stale as before (B7).
    # (The site container engine never uses the cache: site_engine_build_flags.)
    local FRESH_FLAGS=()
    if [ "$FRESH" -eq 1 ]; then
        if site_engine_is_podman; then
            FRESH_FLAGS=(--pull=always)
        else
            FRESH_FLAGS=(--pull --no-cache)
        fi
    fi
    local BUILD_FLAGS=()
    mapfile -t BUILD_FLAGS < <(site_engine_build_flags)

    print_header "Building Joinery Base Image"

    if ! command -v "$(site_engine_bin)" >/dev/null 2>&1; then
        print_error "No container engine is installed ($(site_engine_kind)). Run './install.sh docker' first."
        exit 1
    fi

    if [ ! -f "$SCRIPT_DIR/Dockerfile.base" ]; then
        print_error "Dockerfile.base not found in $SCRIPT_DIR"
        exit 1
    fi

    # Build context: install.sh and the helper install.sh server loads, at the
    # context root (matches Dockerfile.base's COPY).
    BUILD_DIR=$(mktemp -d)
    mkdir -p "$BUILD_DIR/install_tools"
    cp "$SCRIPT_DIR/install.sh" "$BUILD_DIR/install_tools/install.sh"
    cp "$SCRIPT_DIR/_host_files.sh" "$BUILD_DIR/install_tools/_host_files.sh"
    cp "$SCRIPT_DIR/_site_engine.sh" "$BUILD_DIR/install_tools/_site_engine.sh"
    cp "$SCRIPT_DIR/Dockerfile.base" "$BUILD_DIR/install_tools/Dockerfile.base"
    # The package fixes the base takes, laid out at their final paths: the
    # fix's directory, its list and its pin. They stay in the image: without
    # the directory its list breaks every apt run in it, and without the list
    # and pin the base check would count Ubuntu's next build, which may lack
    # our fix, as a fix waiting, and replace the sites every hour.
    # (A test, never root, keeps them under PACKAGE_FIXES_ROOT, as install_package_fixes.sh does.)
    local PF="$BUILD_DIR/install_tools/package_fixes" pf_src pf_ver pf_slug PACKAGE_FIXES PFR="" PFA
    [ "$(id -u)" -ne 0 ] && PFR="${PACKAGE_FIXES_ROOT:-}"
    # Where the lists, pins and origin are: this machine's own apt, or, on a
    # container host on another Ubuntu than the fixes', base-apt/, which only
    # the base reads (install_package_fixes.sh 1.6).
    PFA="${PFR}"
    [ -d "${PFR}/var/lib/joinery/package-fixes/base-apt/etc/apt" ] && PFA="${PFR}/var/lib/joinery/package-fixes/base-apt"
    mkdir -p "$PF/var/lib/joinery/package-fixes" "$PF/etc/apt/sources.list.d" "$PF/etc/apt/preferences.d"
    while read -r pf_src pf_ver; do
        [ -n "${pf_src:-}" ] || continue
        pf_slug="$(printf '%s' "$pf_ver" | sed 's/^[0-9]*://; s/[^A-Za-z0-9._-]/-/g')"
        mkdir -p "$PF/var/lib/joinery/package-fixes/${pf_src}"
        cp -a "${PFR}/var/lib/joinery/package-fixes/${pf_src}/${pf_slug}" "$PF/var/lib/joinery/package-fixes/${pf_src}/" \
            && cp "${PFA}/etc/apt/sources.list.d/joinery-fix-${pf_src}-${pf_slug}.list" "$PF/etc/apt/sources.list.d/" \
            && cp "${PFA}/etc/apt/preferences.d/joinery-fix-${pf_src}.pref" "$PF/etc/apt/preferences.d/" \
            || { print_error "the package fix for ${pf_src} ${pf_ver} could not be copied into the base"; rm -rf "${BUILD_DIR:?}"; exit 1; }
    done < <(package_fixes_for_base)
    # Automatic updates inside a container (install_security_updates) take our
    # origin only where it is allowed; without it they set the pin aside and
    # install Ubuntu's newer build, one lacking our fix included.
    if [ -n "$(find "$PF/etc/apt/preferences.d" -name 'joinery-fix-*.pref' 2>/dev/null)" ]; then
        mkdir -p "$PF/etc/apt/apt.conf.d"
        cp "${PFA}/etc/apt/apt.conf.d/52joinery-package-fixes" "$PF/etc/apt/apt.conf.d/" \
            || { print_error "the package fixes' automatic-update origin could not be copied into the base"; rm -rf "${BUILD_DIR:?}"; exit 1; }
    fi
    PACKAGE_FIXES="$(package_fixes_label)"

    INSTALL_SH_HASH=$(compute_install_sh_hash)

    print_step "Building joinery-base:${BASE_IMAGE_VERSION} (takes 5-10 minutes)..."
    print_info "install.sh hash: ${INSTALL_SH_HASH}"
    print_info "package fixes: ${PACKAGE_FIXES}"

    local BUILD_STATUS=0
    if [ "$QUIET_MODE" -eq 1 ]; then
        site_engine build -q "${BUILD_FLAGS[@]}" "${FRESH_FLAGS[@]}" "${MEM_FLAGS[@]}" \
            -f "$BUILD_DIR/install_tools/Dockerfile.base" \
            --build-arg "INSTALL_SH_HASH=${INSTALL_SH_HASH}" \
            --build-arg "PACKAGE_FIXES=${PACKAGE_FIXES}" \
            -t "joinery-base:${BASE_IMAGE_VERSION}" \
            -t "joinery-base:latest" \
            "$BUILD_DIR/install_tools" > /dev/null || BUILD_STATUS=$?
    else
        site_engine build "${BUILD_FLAGS[@]}" "${FRESH_FLAGS[@]}" "${MEM_FLAGS[@]}" \
            -f "$BUILD_DIR/install_tools/Dockerfile.base" \
            --build-arg "INSTALL_SH_HASH=${INSTALL_SH_HASH}" \
            --build-arg "PACKAGE_FIXES=${PACKAGE_FIXES}" \
            -t "joinery-base:${BASE_IMAGE_VERSION}" \
            -t "joinery-base:latest" \
            "$BUILD_DIR/install_tools" || BUILD_STATUS=$?
    fi

    rm -rf "${BUILD_DIR:?}"

    if [ "$BUILD_STATUS" -eq 0 ]; then
        print_success "joinery-base:${BASE_IMAGE_VERSION} built successfully"
        print_info "install.sh hash: ${INSTALL_SH_HASH}"
        print_info "Run './install.sh site SITENAME ...' to create a site using this base"
    else
        print_error "Base image build failed"
        exit 1
    fi
}

# The id of this host's joinery-base:${BASE_IMAGE_VERSION}, without Docker's
# sha256: prefix (Podman's ids have none). Empty, and 1, when there is none.
base_image_id() {
    local id
    id="$(site_engine image inspect -f '{{.Id}}' "joinery-base:${BASE_IMAGE_VERSION}" 2>/dev/null)" || return 1
    id="${id#sha256:}"
    [[ "$id" =~ ^[0-9a-f]{64}$ ]] || return 1
    printf '%s\n' "$id"
}

# site_start_hash FOLDER: the hash of the start command and the health check in
# it (_site_start.sh, _site_supervisor.sh), which a site image carries as
# joinery.start. Prints nothing when either is not there.
site_start_hash() {
    local h
    [ -s "$1/_site_start.sh" ] && [ -s "$1/_site_supervisor.sh" ] || return 1
    h="$(cat "$1/_site_start.sh" "$1/_site_supervisor.sh" 2>/dev/null | sha256sum | cut -d' ' -f1)"
    [[ "$h" =~ ^[0-9a-f]{64}$ ]] || return 1
    printf '%s\n' "$h"
}

# build_site_image SITENAME DOMAIN_NAME CONTEXT TAG [BUILD_OPTION...]: a site's
# image from CONTEXT (its Dockerfile at the root), FROM this host's
# joinery-base:${BASE_IMAGE_VERSION}, labelled with that base's id
# (joinery.base_id): site_refresh.sh replaces a site whose image does not carry
# the current base's. It carries as well the hash of the start command and the
# health check the build copies in (joinery.start, site_start_hash): the image
# runs its copies, so a site keeps the ones it was built with, and
# site_refresh.sh replaces one whose label is not this tree's. Quiet mode keeps
# the build's own output back. The install's build and recreate_site.sh's are
# this one call.
build_site_image() {
    local site="$1" domain="$2" context="$3" tag="$4" base_id start_id
    shift 4
    base_id="$(base_image_id)" || { print_error "There is no joinery-base:${BASE_IMAGE_VERSION} on this host to build ${site}'s image from"; return 1; }
    start_id="$(site_start_hash "${context}/maintenance_scripts/install_tools")" \
        || { print_error "${site}'s build context carries no start command or no supervisor (maintenance_scripts/install_tools/_site_start.sh, _site_supervisor.sh)"; return 1; }
    local args=()
    mapfile -t args < <(site_engine_build_flags)
    args+=(--build-arg "BASE_IMAGE_VERSION=${BASE_IMAGE_VERSION}"
        --build-arg "SITENAME=${site}"
        --build-arg "DOMAIN_NAME=${domain}"
        --label "joinery.base_id=${base_id}"
        --label "joinery.start=${start_id}"
        "$@" -t "$tag" "$context")
    if [ "$QUIET_MODE" -eq 1 ]; then
        site_engine build -q "${args[@]}" > /dev/null
    else
        site_engine build "${args[@]}"
    fi
}

# The PHP version this box runs, as MAJOR.MINOR. Every package name, service
# name, Apache conf name and ini path in the server setup is built from it, so
# it has to be decided once, before any of them are used.
#
# Resolution order is deliberate. A box that already has PHP keeps that version:
# configuring a different one installs a second PHP alongside the first, and the
# two halves of the setup then disagree - Apache proxying to one fpm socket
# while the ini tuning lands on the other. Only a box with no PHP asks apt, and
# it asks the question apt itself would answer for `apt install php-cli`, so the
# version installed and the version configured cannot diverge.
#
# Prints nothing when it cannot tell. Callers must treat that as a stop: every
# path built from an empty version silently becomes /etc/php//fpm/php.ini.
detect_php_version() {
    local ver=""

    if command -v php > /dev/null 2>&1; then
        ver=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null)
    fi

    if [ -z "$ver" ]; then
        ver=$(apt-cache depends php-cli 2>/dev/null \
              | grep -oE 'php[0-9]+\.[0-9]+-cli' \
              | head -1 \
              | grep -oE '[0-9]+\.[0-9]+')
    fi

    echo "$ver"
}

#==============================================================================
# SUBCOMMAND: server - Set up bare-metal server (integrated from server_setup.sh)
#==============================================================================

# The data root on a bare-metal server (specs/one_data_root.md D1, D4): made
# when the host has none, then Postgres, the Postfix queue and rspamd bound
# onto it at the paths their packages use. A host that already keeps data in
# one of those places (server run again on an existing box) gets no new data
# root, and a place that holds data stays where it is: moving data is
# joinery_data_root.sh migrate's, never a side effect of an install.
SERVER_DATA_BINDS=("postgresql /var/lib/postgresql" "mail/postfix /var/spool/postfix" "mail/rspamd /var/lib/rspamd")

# An encrypted data root (specs/hosted_data_promise_disk_encryption.md WP3):
# --encrypted-data-root, with --recovery-public-key=KEY, the recovery key's
# public half its break-glass copy is sealed to (a hosted machine's is its
# management node's own; a self-hosted owner's is the one they already hold).
# The agent seals the copy and opens the volume at every boot
# (joinery-data-unlock.service runs /usr/local/bin/joinery-agent), so where
# none is installed yet the release's own binary (agent_dist, checked against
# its manifest) is placed there first: the binary only, with no unit, no
# identity and no join. A reboot before the site install then still opens the
# volume. The agent's service comes where it always does, with the site
# install or at the end of install.sh docker, which keeps a binary of the
# version it ships.
# --no-tpm2: on a machine with a TPM2 chip, the chip never opens the data root
# (its slot opens the volume for whoever boots the machine as it is), so every
# boot asks for the key (B43).
ENCRYPTED_DATA_ROOT=0
RECOVERY_PUBLIC_KEY=""
NO_TPM2=0
no_tpm2_flag() { [ "$NO_TPM2" -eq 1 ] && echo "--no-tpm2"; return 0; }
# --no-tpm2 means something only for an encrypted data root.
no_tpm2_needs_encryption() {
    if [ "$NO_TPM2" -eq 1 ] && [ "$ENCRYPTED_DATA_ROOT" -ne 1 ]; then
        print_error "--no-tpm2 goes with --encrypted-data-root: only an encrypted data root has a TPM2 slot"
        exit 1
    fi
}
# A data root is encrypted with the install or never, so a host that has one
# already and was asked for an encrypted one is either that, or the install
# stops here: going on would leave a server its owner believes is encrypted.
# Called only once joinery_data_root.sh check has passed: on a data root that
# stands, create --encrypted changes nothing and answers the question.
data_root_is_as_asked() {
    [ "$ENCRYPTED_DATA_ROOT" -eq 1 ] || return 0
    bash "$SCRIPT_DIR/joinery_data_root.sh" create --encrypted > /dev/null && return 0
    print_error "--encrypted-data-root was asked for, and this host's data root is not that (above). Nothing that keeps data was installed."
    return 1
}
encrypted_data_root_prepare() {
    local tool="$SCRIPT_DIR/joinery_data_root.sh"
    if [ -z "$RECOVERY_PUBLIC_KEY" ]; then
        print_error "--encrypted-data-root needs --recovery-public-key=KEY: the public half of the recovery key its break-glass copy is sealed to"
        return 1
    fi
    if [ ! -x /usr/local/bin/joinery-agent ]; then
        local stage said
        # Unpacked on the root disk: /run is mounted noexec.
        stage="$(mktemp -d /var/tmp/joinery-agent.XXXXXX)" || { print_error "Could not make a folder to unpack the agent in"; return 1; }
        if ! said="$(unpack_release_agent "$stage")"; then
            rm -rf "$stage"
            print_error "An encrypted data root needs the agent: ${said}"
            return 1
        fi
        install -m 755 "$stage/joinery-agent" /usr/local/bin/joinery-agent
        rm -rf "$stage"
        print_info "Placed the release's agent binary (switched off): it opens the data root at boot"
    fi
    bash "$tool" recipient "$RECOVERY_PUBLIC_KEY" || { print_error "That recovery public key was refused (above)"; return 1; }
}
server_data_root() {  # [SIZE|DEVICE]
    local want="${1:-}" tool="$SCRIPT_DIR/joinery_data_root.sh" rc=0 pair rel target held=""
    bash "$tool" check >/dev/null 2>&1 || rc=$?
    case "$rc" in
        0) data_root_is_as_asked || return 1
           print_info "The data root is mounted at /srv/joinery"
           [ -z "$want" ] || print_info "--data-root=${want} was not used: the data root exists and grows by itself" ;;
        1) print_error "This host has a data root that is not mounted: $(bash "$tool" check 2>&1 | sed 's/^joinery_data_root: //')"
           print_error "Nothing that keeps data is installed until it is: see joinery_data_root.sh status"
           return 1 ;;
        *) for pair in "${SERVER_DATA_BINDS[@]}"; do
               target="${pair#* }"
               if [ -d "$target" ] && [ -n "$(ls -A "$target" 2>/dev/null)" ]; then held="${held} ${target}"; fi
           done
           if [ -n "$held" ] && [ "$ENCRYPTED_DATA_ROOT" -eq 1 ]; then
               print_error "--encrypted-data-root is for a new server, and this one already keeps data at${held}. Build a new server with it and move the sites onto that."
               return 1
           fi
           if [ -n "$held" ]; then
               print_warning "No data root made: this host already keeps data at${held}, which stays where it is (joinery_data_root.sh migrate moves it)"
               return 0
           fi
           print_step "Making the data root (/srv/joinery)..."
           if [ "$ENCRYPTED_DATA_ROOT" -eq 1 ]; then
               encrypted_data_root_prepare || return 1
               bash "$tool" create --encrypted $(no_tpm2_flag) --server ${want:+"$want"} || { print_error "The encrypted data root could not be made (above). Nothing that keeps data was installed."; return 1; }
           else
               bash "$tool" create --server ${want:+"$want"} || { print_error "The data root could not be made (above). Nothing that keeps data was installed."; return 1; }
           fi ;;
    esac
    for pair in "${SERVER_DATA_BINDS[@]}"; do
        rel="${pair%% *}"; target="${pair#* }"
        # No mail server on this machine: nothing keeps a mail queue or rspamd's data.
        if [ "$NO_MAIL_SERVER" -eq 1 ] && [[ "$rel" == mail/* ]]; then continue; fi
        rc=0; bash "$tool" bind "$rel" "$target" >/dev/null || rc=$?
        case "$rc" in
            0) ;;
            3) print_warning "${target} stays where it is: it holds data (joinery_data_root.sh migrate moves it)" ;;
            *) print_error "${target} could not be put on the data root (above)"; return 1 ;;
        esac
    done
    if [ "$NO_MAIL_SERVER" -eq 1 ]; then
        print_success "Postgres keeps its data on the data root (/srv/joinery)"
    else
        print_success "Postgres, the mail queue and rspamd keep their data on the data root (/srv/joinery)"
    fi
}

do_server_setup() {
    print_header "Bare-Metal Server Setup"

    # Parse do_server_setup-specific flags.
    # --skip-postgres-password is used when building the shared joinery-base
    # image: the base image must not bake any postgres credential (real or
    # placeholder). Per-site postgres passwords are set by _site_init.sh at
    # first container run.
    local SKIP_POSTGRES_PASSWORD=0
    local ALLOW_UNSUPPORTED_OS=0
    local PASSWORD_FILE=""
    local DATA_ROOT=""
    for arg in "$@"; do
        case "$arg" in
            --skip-postgres-password) SKIP_POSTGRES_PASSWORD=1 ;;
            --allow-unsupported-os) ALLOW_UNSUPPORTED_OS=1 ;;
            --data-root=*) DATA_ROOT="${arg#--data-root=}" ;;
            --encrypted-data-root) ENCRYPTED_DATA_ROOT=1 ;;
            --recovery-public-key=*) RECOVERY_PUBLIC_KEY="${arg#--recovery-public-key=}" ;;
            --no-tpm2) NO_TPM2=1 ;;
            --password-file=*) PASSWORD_FILE="${arg#*=}" ;;
            --no-mail-server) NO_MAIL_SERVER=1 ;;
            *) consume_global_flag "$arg" || { print_error "Unknown option for server: $arg"; exit 1; } ;;
        esac
    done
    no_tpm2_needs_encryption

    # Check if running as root
    if [ "$EUID" -ne 0 ]; then
        print_error "This command must be run as root (use sudo)"
        exit 1
    fi

    # The floor is Ubuntu 26.04, compared as a version so every later release
    # passes. Post-quantum key sealing (X-Wing) needs ML-KEM, which PHP reaches
    # only through OpenSSL 3.5, and 26.04 is the first LTS to ship it
    # (specs/post_quantum_sealing.md R8). Nothing below hardcodes a PHP
    # version - it is detected and every path derives from it. On another
    # distribution the likely failure is a package or service name arranged
    # differently, which leaves a half-configured server that looks installed
    # and fails much later and much less clearly.
    #
    # `site` deliberately does not repeat this check. It presupposes `server`
    # ran, so this is the one place it can fire on a real path, and nothing
    # persists the override for a second command to find.
    local os_id os_version_id
    os_id=$(. /etc/os-release 2>/dev/null; echo "${ID:-}")
    os_version_id=$(. /etc/os-release 2>/dev/null; echo "${VERSION_ID:-}")
    if [ "$os_id" != "ubuntu" ] || [ -z "$os_version_id" ] \
        || ! dpkg --compare-versions "$os_version_id" ge 26.04 2>/dev/null; then
        local detected
        detected=$(grep '^PRETTY_NAME=' /etc/os-release 2>/dev/null | cut -d'"' -f2)
        if [ "$ALLOW_UNSUPPORTED_OS" -eq 1 ]; then
            print_warning "Unsupported OS: ${detected:-unknown}. Proceeding because --allow-unsupported-os was given."
            print_warning "Joinery requires Ubuntu 26.04 or later. Sealing needs OpenSSL 3.5; expect to finish the setup by hand."
        else
            print_error "Unsupported OS: ${detected:-unknown}"
            echo ""
            echo "Joinery requires Ubuntu 26.04 LTS or later. The sealed vault and encrypted"
            echo "backups need OpenSSL 3.5, which earlier releases do not ship."
            echo ""
            echo "To proceed anyway and finish the setup by hand:"
            echo -e "  ${BLUE}sudo ./install.sh server --allow-unsupported-os${NC}"
            echo ""
            exit 1
        fi
    fi

    # The postgres role has no password: root signs in over the local socket by
    # who it is (peer, through the joinery_admin map below). A password handed in
    # the way older callers did is not needed and is not used.
    if [ -n "$PASSWORD_FILE" ] || [ -n "${POSTGRES_PASSWORD:-}" ]; then
        print_info "No postgres password is needed (root signs in by peer); the one given is not used."
    fi
    unset POSTGRES_PASSWORD

    early_memory
    slim_os

    # Update system packages
    print_step "Updating system packages..."
    # apt retries a fetch that fails (a resolver or mirror blip), with its own
    # backoff; one failed download otherwise ends the whole install or build.
    printf 'Acquire::Retries "5";\n' > /etc/apt/apt.conf.d/80joinery-retries

    # A maintainer script that needs an answer nobody gave will fail the whole
    # upgrade, and with it the whole install. DEBIAN_FRONTEND=noninteractive
    # stops the prompt; it does not supply the answer.
    #
    # grub-pc is the one that bites here. Linode's disks carry no partition
    # table -- /dev/sda *is* the filesystem -- so there is no boot sector to
    # write and grub-pc/install_devices was never answered at image build time.
    # On upgrade its postinst reads the unanswered question, gets the template
    # type back instead of a value, and tries to install the bootloader to a
    # device literally named /multiselect:
    #
    #   grub-pc: Running grub-install ...
    #   /multiselect does not exist, so cannot grub-install to it!
    #
    # Setting install_devices_empty alone does NOT fix it -- verified on a
    # failed box. The postinst consults that flag only when the device list is
    # empty, and here the list is not empty: it holds the bogus string. The
    # value has to be cleared first, and then the flag says "nowhere, and that
    # is deliberate" -- which is the truth, because the host boots this guest.
    #
    # Only the exact literal is treated as corrupt. A real answer is a device
    # path, or several separated by commas, and none of those can equal the
    # word "multiselect" -- so a box that was partitioned and answered properly
    # keeps its own setting instead of being told to stop installing its
    # bootloader.
    if command -v debconf-communicate > /dev/null 2>&1; then
        grub_devices=$(echo 'get grub-pc/install_devices' | debconf-communicate 2>/dev/null | cut -d' ' -f2-)
        grub_devices=$(echo "$grub_devices" | tr -d '[:space:]')

        if [ "$grub_devices" = "multiselect" ]; then
            echo 'set grub-pc/install_devices ' | debconf-communicate > /dev/null 2>&1 || true
            grub_devices=''
            print_info "Cleared a corrupt grub-pc install device ('multiselect') baked into the image."
        fi

        if [ -z "$grub_devices" ]; then
            echo 'grub-pc grub-pc/install_devices_empty boolean true' | debconf-set-selections 2>/dev/null || true
        fi
    fi

    package_fix_pins_hold_no_downgrade
    apt_update && apt upgrade -y

    # The data root, before the packages that keep data on it make anything
    # (specs/one_data_root.md D4), and before any of Joinery's packages: a
    # root disk too small for it is refused here, with nothing installed yet.
    # Not in a container image: a site container's data is its volumes.
    if ! is_docker; then
        server_data_root "$DATA_ROOT" || exit 1
    elif [ "$ENCRYPTED_DATA_ROOT" -eq 1 ]; then
        print_error "--encrypted-data-root is for a host; a container's data is its volumes, encrypted when its host's data root is. Nothing was installed."
        exit 1
    elif [ -n "$DATA_ROOT" ]; then
        print_warning "--data-root is for a host; a container's data is its volumes. Not used."
    fi

    # Install essential packages
    print_step "Installing essential packages..."
    apt install -y curl wget git unzip rsync software-properties-common apt-transport-https ca-certificates gnupg lsb-release build-essential fail2ban cron


    # Prevent service auto-start during package installation (Docker safety)
    if is_docker; then
        print_info "Docker detected - preventing service auto-start during package installation..."
        prevent_service_start
    fi

    # Decided once, here, and used for every package, service, conf and ini path
    # from this point down. Must come after `apt update` above, because with no
    # PHP installed the answer comes out of the package lists that call refreshes.
    local PHP_VERSION
    PHP_VERSION="$(detect_php_version)"
    if [ -z "$PHP_VERSION" ]; then
        print_error "Could not determine which PHP version to install"
        echo ""
        echo "No php binary is present and apt offers no php-cli package, so there is"
        echo "no version to build package and path names from. Configuring anything"
        echo "further would write to /etc/php//fpm/ and appear to succeed."
        echo ""
        echo "Check that the distribution's PHP repository is enabled, then re-run."
        exit 1
    fi

    # Install PHP and extensions
    print_step "Installing PHP ${PHP_VERSION}..."
    #
    # Suffixes, not package names, because apt takes the whole list as one
    # transaction: a name that does not resolve on this release fails the batch
    # and takes every other extension down with it. Suffixes alone are not
    # enough, though — an extension can stop being packaged separately at all.
    # PHP 8.5 compiles OPcache into the interpreter, so Ubuntu 26.04 ships no
    # php8.5-opcache, and asking for it is how a release bump produces a box
    # with no pgsql, no mbstring and no gd either.
    #
    # So ask this release for what it actually packages, then prove the modules
    # are loaded. The module check is the guarantee; the package list is only
    # how the modules usually arrive.
    local PHP_EXTENSIONS=(fpm cli common pgsql xml curl gd dev mbstring opcache
                          zip bcmath intl readline sqlite3)
    local PHP_PACKAGES=()
    local PHP_UNPACKAGED=()
    local ext pkg
    for ext in "${PHP_EXTENSIONS[@]}"; do
        pkg="php${PHP_VERSION}-${ext}"
        if apt-cache show "$pkg" >/dev/null 2>&1; then
            PHP_PACKAGES+=("$pkg")
        else
            PHP_UNPACKAGED+=("$ext")
        fi
    done

    if [ ${#PHP_UNPACKAGED[@]} -gt 0 ]; then
        print_info "Not packaged separately on PHP ${PHP_VERSION}: ${PHP_UNPACKAGED[*]} — expected built in, verified below"
    fi

    if ! apt install -y "${PHP_PACKAGES[@]}"; then
        print_error "Failed to install PHP ${PHP_VERSION} packages"
        echo ""
        echo "Requested: ${PHP_PACKAGES[*]}"
        echo "Nothing further is configured, because a partial extension set"
        echo "fails later and much less clearly than this does."
        exit 1
    fi

    # The modules the platform actually needs at runtime, named as `php -m`
    # reports them. fpm/cli/common/dev/readline carry no runtime module of their
    # own and are covered by the install succeeding.
    local REQUIRED_MODULES=(pgsql pdo_pgsql xml curl gd mbstring zip bcmath intl sqlite3 "Zend OPcache")
    local LOADED_MODULES MISSING_MODULES=()
    LOADED_MODULES="$(php -m 2>/dev/null)"
    local mod
    for mod in "${REQUIRED_MODULES[@]}"; do
        if ! grep -qix -- "$mod" <<< "$LOADED_MODULES"; then
            MISSING_MODULES+=("$mod")
        fi
    done
    if [ ${#MISSING_MODULES[@]} -gt 0 ]; then
        print_error "PHP ${PHP_VERSION} is missing required modules: ${MISSING_MODULES[*]}"
        echo ""
        echo "These are installed but not loaded, or this release packages them"
        echo "under names this script does not know. The site would install and"
        echo "then fail at the first database call, upload or archive."
        exit 1
    fi
    print_success "PHP modules verified: ${REQUIRED_MODULES[*]}"

    # djpeg (libjpeg-turbo's decoder as a program) lets ImageDecoder unpack a
    # large JPEG already shrunk to the sizes the site needs: a 24-megapixel
    # photo costs about 15 MB that way instead of 92 MB decoded in full, which
    # matters inside a 256 MB site container. Same library php-gd links; the
    # decoder falls back to a full decode without it, so a failure here warns.
    if ! apt install -y libjpeg-turbo-progs; then
        print_warning "libjpeg-turbo-progs did not install; large JPEGs will be decoded in full (more memory per photo)"
    fi

    print_success "PHP installation completed. Version: $(php -v | head -n1)"

    # The data root was made before PHP-FPM existed: its unit gets the drop-in
    # that starts it after the data root now.
    if ! is_docker && [ -f /etc/joinery/data_root ]; then
        bash "$SCRIPT_DIR/joinery_data_root.sh" units || { print_error "PHP-FPM could not be set to wait for the data root (above)"; exit 1; }
    fi

    # Install Composer
    print_step "Installing Composer..."
    cd /tmp
    export COMPOSER_ALLOW_SUPERUSER=1
    local composer_phar
    composer_phar="$(mktemp /tmp/joinery-composer-XXXXXX)"
    if ! curl -sfL --retry 3 --max-time 300 -o "$composer_phar" "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar" \
            || ! echo "${COMPOSER_SHA256}  ${composer_phar}" | sha256sum -c --quiet - ; then
        rm -f "$composer_phar"
        print_error "Composer ${COMPOSER_VERSION} could not be downloaded, or is not the file this installer knows"
        exit 1
    fi
    install -m 755 "$composer_phar" /usr/local/bin/composer
    rm -f "$composer_phar"

    print_success "Composer installed. Version: $(COMPOSER_ALLOW_SUPERUSER=1 composer --version)"

    # Install Apache
    print_step "Installing Apache web server..."
    apt install -y apache2

    # Enable Apache modules
    print_step "Enabling Apache modules..."
    a2enmod rewrite
    a2enmod ssl
    a2enmod headers
    # PHP runs under php-fpm (event MPM + proxy_fcgi), never mod_php: the AI
    # chat async path needs fastcgi_finish_request(), which only fpm provides.
    # The a2dismod covers re-runs on a box that previously used mod_php.
    a2dismod "php${PHP_VERSION}" mpm_prefork > /dev/null 2>&1 || true
    a2enmod mpm_event proxy_fcgi setenvif
    a2enconf "php${PHP_VERSION}-fpm"

    # Configure Apache settings
    print_step "Configuring Apache..."
    cp /etc/apache2/apache2.conf /etc/apache2/apache2.conf.backup

    # Update Apache configuration for /var/www/ directory
    sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ {
        s/Options Indexes FollowSymLinks/Options -Indexes +FollowSymLinks/
    }' /etc/apache2/apache2.conf

    # Set global ServerName to suppress warning messages
    echo "ServerName localhost" >> /etc/apache2/apache2.conf

    # Ensure proper configuration for rewrite rules
    cat >> /etc/apache2/apache2.conf << 'EOF'

# Global settings for membership applications
<Directory /var/www/html>
    Options -Indexes +FollowSymLinks
    AllowOverride None
    Require all granted
</Directory>
EOF

    # A request that matches no vhost is served by the main server, and Apache's
    # built-in DocumentRoot is /var/www/html -- the directory that *contains*
    # every site, including each one's logs, config and maintenance scripts.
    # That is not hypothetical: mod_ssl is enabled unconditionally, so the box
    # listens on 443 from the start, while the site's :443 vhost only exists
    # once a certificate does. Between install and the first certificate,
    # nothing claims 443 and every request on it falls through to the main
    # server. Point it somewhere with nothing in it and keep it unreadable, so
    # a fall-through -- from this cause or any later one, on any port -- reaches
    # an empty room instead of the fleet's private files.
    #
    # The main server is consulted only for a port that no vhost claims at all:
    # where vhosts exist, the first one is that port's default and catches
    # everything unmatched. So this reaches exactly the broken case and nothing
    # that works today. Not solved instead by deferring a2enmod ssl -- a
    # certificate arriving while the module is off stops Apache from starting.
    #
    # Ubuntu's 000-default has to go with it. That one IS a vhost, rooted at
    # /var/www/html, so while it is enabled it answers unmatched requests before
    # the main server is reached and hands out the same tree. _site_init.sh
    # disables it when a site is created; doing it here too covers the gap on a
    # box that has had server setup run and holds no site yet.
    a2dissite 000-default.conf > /dev/null 2>&1 || true

    mkdir -p /var/www/unmatched
    chmod 755 /var/www/unmatched

    # One definition, shared with host_housekeeping.sh (_host_files.sh).
    . "$SCRIPT_DIR/_host_files.sh"
    if ! grep -q 'BEGIN joinery unmatched-request root' /etc/apache2/apache2.conf; then
        host_files_unmatched_root >> /etc/apache2/apache2.conf
    fi

    # Right-size the event MPM for low-traffic sites. PHP work happens in the
    # fpm pool, so Apache threads only shuttle requests and static files.
    host_files_write_mpm_event /etc/apache2/mods-available/mpm_event.conf

    # The Server header names Apache and nothing more (no version, no OS).
    host_files_write_apache_banner /etc/apache2/conf-available/zz-joinery-banner.conf
    a2enconf -q zz-joinery-banner

    print_success "Apache configured"

    # Install PostgreSQL Database
    print_step "Installing PostgreSQL server..."
    apt install -y postgresql postgresql-contrib

    # Install the inbound mail stack (Postfix) on a bare-metal server. The
    # Mailbox plugin's install_email.sh configures it and adds rspamd, the mail
    # checker. The global DEBIAN_FRONTEND export keeps postfix's debconf prompt
    # from blocking the run.
    #
    # The base image has none: a site container's mail arrives through a relay,
    # which checks it, and every sending provider is an API or an outside server
    # (specs/multi_tenant_docker_hosts.md WP9).
    if is_docker; then
        print_info "Container image: no mail stack (a container site receives mail through a relay)"
    elif [ "$NO_MAIL_SERVER" -eq 1 ]; then
        print_info "No mail stack (--no-mail-server): this machine's site receives mail through a relay"
    else
        print_step "Installing mail stack (Postfix)..."
        apt install -y \
            postfix \
            postfix-pgsql
    fi

    # Start and enable PostgreSQL
    service_start postgresql

    # Configure PostgreSQL
    print_step "Configuring PostgreSQL..."

    # Get PostgreSQL version for config paths
    PG_VERSION=$(psql --version | grep -oP '\d+\.\d+' | head -1 | cut -d. -f1)
    PG_CONFIG_DIR="/etc/postgresql/${PG_VERSION}/main"

    print_info "PostgreSQL version detected: ${PG_VERSION}"

    # The settings folder is the database user's. Every file in it is read
    # and written as that user (host_files_owner_read / host_files_owner_write,
    # _host_files.sh, loaded above), never by root: on a machine that already
    # runs a database, that user can put a link where root is about to write
    # or chown.
    # One sed over one settings file, the same way.
    pg_settings_sed() {  # FILE MODE SED-ARGS...
        local file="$1" mode="$2" tmp rc=0; shift 2
        tmp="$(mktemp)"
        { host_files_owner_read "$file" | sed "$@" > "$tmp" && [ -s "$tmp" ] && host_files_owner_write "$file" "$mode" < "$tmp"; } || rc=1
        rm -f "$tmp"
        return "$rc"
    }

    # Backup original configuration files
    pg_settings_fail() { print_error "PostgreSQL's settings: $1 could not be $2 as the database user (a link in its place, or in a folder above it?)"; exit 1; }
    pg_settings_backup() {  # FILE MODE
        local tmp; tmp="$(mktemp)"
        host_files_owner_read "$1" > "$tmp" || { rm -f "$tmp"; pg_settings_fail "$1" read; }
        host_files_owner_write "$1.backup" "$2" < "$tmp" || { rm -f "$tmp"; pg_settings_fail "$1.backup" written; }
        rm -f "$tmp"
    }
    pg_settings_backup ${PG_CONFIG_DIR}/pg_hba.conf 640
    pg_settings_backup ${PG_CONFIG_DIR}/postgresql.conf 644

    # Configure authentication in pg_hba.conf.
    #
    # Postgres is LOCAL-ONLY by default: nothing legitimately connects to it
    # from off the box — the site is co-located, and every management DB job
    # arrives over SSH (bare metal) or docker exec (containers).
    #
    # The container image build (--skip-postgres-password) is the one shape
    # that listens beyond loopback: the docker published-port path delivers the
    # host's connections to the container's eth0, from the bridge gateway. Who
    # may log in is pg_hba's decision, not the -p binding's: loopback here, and
    # host_housekeeping.sh adds the gateway (the host) at container start.
    print_info "Configuring PostgreSQL authentication..."

    # One variable, used by the rules written below and by the restore after the
    # password is set, so the two cannot describe different methods.
    #
    # scram-sha-256 is what the roles on these boxes actually hold:
    # password_encryption has defaulted to it since PostgreSQL 14, and an md5
    # line accepts a SCRAM verifier, so md5 in this file was a word that had
    # stopped meaning anything. Naming the method the roles use costs nothing on
    # 16 and keeps working on 18, which deprecates md5 passwords.
    local PG_AUTH_METHOD="scram-sha-256"

    if [ "$SKIP_POSTGRES_PASSWORD" -eq 1 ]; then
        # Container image: loopback only, like bare metal. It listens on its
        # own interface because the Docker host reaches the site's database
        # through the loopback-published port, and host_housekeeping.sh admits
        # exactly that host (the container's gateway) at every start. Every
        # other container on the host, and every other machine, is refused.
        PG_HOST_RULES="host    all             all             127.0.0.1/32            ${PG_AUTH_METHOD}"
        PG_LISTEN="*"
    else
        # Bare metal: loopback only.
        PG_HOST_RULES="host    all             all             127.0.0.1/32            ${PG_AUTH_METHOD}"
        PG_LISTEN="localhost"
    fi

    host_files_owner_write ${PG_CONFIG_DIR}/pg_hba.conf 640 << EOF || pg_settings_fail ${PG_CONFIG_DIR}/pg_hba.conf written
# PostgreSQL Client Authentication Configuration File
# ===================================================

# TYPE  DATABASE        USER            ADDRESS                 METHOD

# "local" is for Unix domain socket connections only
local   all             postgres                                peer map=joinery_admin
local   all             all                                     ${PG_AUTH_METHOD}

# IPv4 connections:
${PG_HOST_RULES}

# IPv6 local connections:
host    all             all             ::1/128                 ${PG_AUTH_METHOD}

# Allow replication connections from localhost, by a user with the
# replication privilege.
local   replication     all                                     peer
host    replication     all             127.0.0.1/32            ${PG_AUTH_METHOD}
host    replication     all             ::1/128                 ${PG_AUTH_METHOD}
EOF

    # Owner and mode stated, not inherited. This survives a restrictive umask
    # today only because the package created the file first and `tee` keeps an
    # existing file's mode — on any layout where it does not exist, tee creates
    # it as root with the caller's umask, and a pg_hba.conf the postmaster cannot
    # read stops PostgreSQL starting exactly as the drop-in below did. 640
    # postgres:postgres is what the Debian and Ubuntu packages ship: readable by
    # the server, not by the rest of the box, since it is the authentication
    # policy.

    # Who may act as postgres over the socket: root, and the postgres Linux user
    # itself (su postgres -c psql). The marked lines are the ones
    # host_housekeeping.sh keeps (_pg_admin.sh); written inline here because the
    # base image build has install.sh alone.
    host_files_owner_write ${PG_CONFIG_DIR}/pg_ident.conf 640 << 'EOF' || pg_settings_fail ${PG_CONFIG_DIR}/pg_ident.conf written
# PostgreSQL User Name Maps
# MAPNAME       SYSTEM-USERNAME PG-USERNAME
joinery_admin   root            postgres   # joinery-admin-map
joinery_admin   postgres        postgres   # joinery-admin-map
EOF

    # Configure PostgreSQL listening
    print_info "Configuring PostgreSQL to listen on port 5432 (${PG_LISTEN})..."
    pg_settings_sed ${PG_CONFIG_DIR}/postgresql.conf 644 \
        -e "s/#listen_addresses = 'localhost'/listen_addresses = '${PG_LISTEN}'/" \
        -e "s/#port = 5432/port = 5432/" \
        -e "s/#max_wal_size = 1GB/max_wal_size = 64MB/" \
        -e "s/max_wal_size = 1GB/max_wal_size = 64MB/" \
        || pg_settings_fail ${PG_CONFIG_DIR}/postgresql.conf changed

    # Memory is sized from the RAM this machine owns: shared_buffers 20%,
    # effective_cache_size 50%, as the conf.d drop-in
    # sysadmin_tools/tune_postgres_memory.sh writes. --no-restart because
    # PostgreSQL is restarted just below.
    #
    # On bare metal this function IS the machine, so tuning here is right. In a
    # container it is not: this same function is what `docker build` runs to
    # bake the base image (Dockerfile.base: `install.sh server`), where the only
    # RAM figure available is the BUILD host's -- a number that would then be
    # frozen into the image and shipped to every container on every host, and
    # that every container on a shared host would read identically. The tuner
    # refuses that case itself rather than guessing (exit 3), so this call is
    # safe on both paths; the per-container sizing happens at container start,
    # where the cgroup limit is readable. See Dockerfile.template's CMD.
    print_info "Sizing PostgreSQL memory from this machine..."
    pg_tuner="${SCRIPT_DIR}/../sysadmin_tools/tune_postgres_memory.sh"
    if [ -f "$pg_tuner" ]; then
        # Exit 3 is "this is a container with no memory budget I can read" --
        # expected during an image build, and not a failure of the install.
        bash "$pg_tuner" --no-restart || [ "$?" -eq 3 ]
    else
        # Not an error on the container build path: Dockerfile.base copies only
        # install.sh into the build context, so sysadmin_tools is absent by
        # design and PostgreSQL keeps its packaged settings until first start.
        print_info "tune_postgres_memory.sh not in this context; PostgreSQL is sized at container start"
    fi
    # PHP's workers from the same plan (MemTotal less the host reserve, at most
    # 8 a CPU): the packaged pool allows 5 whatever the machine. --no-restart
    # because PHP-FPM is restarted at the end of this setup; the host converger
    # keeps both sized from then on (host_housekeeping.sh 4b).
    fpm_tuner="${SCRIPT_DIR}/../sysadmin_tools/tune_php_fpm.sh"
    if [ -f "$fpm_tuner" ]; then
        bash "$fpm_tuner" --no-restart || [ "$?" -eq 3 ]
    fi

    # Record who connects, and from where.
    #
    # Without this a break-in leaves no trace: PostgreSQL logs failed logins but
    # not successful ones, and the packaged log_line_prefix carries no client
    # address, so even the failures cannot be attributed. A box found under
    # attack can then be asked how many attempts happened, but not whether any
    # of them worked - which is the only question that matters.
    #
    # A drop-in rather than a sed on postgresql.conf: log_line_prefix ships
    # uncommented and already set, so a sed written against the commented form
    # matches nothing and reports success. conf.d is included at the end of
    # postgresql.conf, so these win, and re-running the installer rewrites one
    # small file instead of editing lines that may already have been edited.
    #
    # log_disconnections stays off deliberately - it doubles the line count for
    # a duration figure nothing here needs.
    print_info "Configuring PostgreSQL connection logging..."
    host_files_owner_write ${PG_CONFIG_DIR}/conf.d/10-joinery-logging.conf 644 << 'EOF' || pg_settings_fail ${PG_CONFIG_DIR}/conf.d/10-joinery-logging.conf written
# Managed by Joinery install.sh. Overwritten on reinstall.
# Attribution for connection attempts: %h is the client address.
log_connections = on
log_disconnections = off
log_line_prefix = '%m [%p] %q%u@%d %h '
EOF

    # The mode is stated, never inherited (host_files_owner_write: the file 644,
    # a conf.d it had to make 755, both the database user's). Under a
    # restrictive umask (0077, common on hardened images) a file left to the
    # umask lands 0600 root:root, PostgreSQL cannot read it and REFUSES TO
    # START, and the install then dies at the next psql with a socket error
    # naming nothing about permissions. Reproduced 2026-08-06.

    # conf.d is included by the packaged postgresql.conf on Debian and Ubuntu,
    # but a file that is never read is worse than no file - it looks configured.
    if ! grep -qE "^[[:space:]]*include_dir[[:space:]]*=[[:space:]]*'conf\.d'" ${PG_CONFIG_DIR}/postgresql.conf; then
        pg_settings_sed ${PG_CONFIG_DIR}/postgresql.conf 644 -e "\$a include_dir = 'conf.d'" \
            || pg_settings_fail ${PG_CONFIG_DIR}/postgresql.conf changed
        print_info "Added include_dir = 'conf.d' to postgresql.conf"
    fi

    # Restart PostgreSQL to apply configuration
    service_restart postgresql

    # The proof, root signing in by peer, then the role left with no password,
    # so nothing signs in as it over TCP and nothing has one to leak. Skipped
    # for the shared base image (--skip-postgres-password): its role was never
    # given a password, and each container proves peer when it starts. Any
    # /root/.joinery_postgres_password an older plane wrote stays: a plane that
    # retries a failed site step reads it, and housekeeping removes it once a
    # site exists.
    if [ "$SKIP_POSTGRES_PASSWORD" -eq 0 ]; then
        # The proof: root by peer alone, never a password or a ~/.pgpass.
        print_info "Checking that root signs in to PostgreSQL by peer..."
        if ! env -u PGPASSWORD PGPASSFILE=/nonexistent/pgpass psql -w -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres -c 'SELECT 1' >/dev/null; then
            print_error "root could not sign in to PostgreSQL as postgres by peer."
            echo "Check ${PG_CONFIG_DIR}/pg_hba.conf (the 'local all postgres' line names peer map=joinery_admin)"
            echo "and ${PG_CONFIG_DIR}/pg_ident.conf (joinery_admin root postgres)."
            exit 1
        fi
        # A server run again over a site still signing in as postgres: the peer
        # line written above would refuse that site's www-data backup, so the
        # site is given its own role first. The role keeps its password while
        # any site is left on it.
        local keep_password=0
        if [ -f "${SCRIPT_DIR}/_pg_admin.sh" ]; then
            # shellcheck source=_pg_admin.sh
            . "${SCRIPT_DIR}/_pg_admin.sh"
            if ! pg_peer_gate_holds "" >/dev/null; then
                pg_roles_for_held_sites "" || keep_password=1
            fi
        fi
        if [ "$keep_password" -eq 1 ]; then
            print_warning "A site here still signs in as postgres (above), so the postgres role keeps its password until site_db_role.sh succeeds for it."
        elif printf 'ALTER ROLE postgres PASSWORD NULL;\n' | env -u PGPASSWORD PGPASSFILE=/nonexistent/pgpass psql -w -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres; then
            print_success "root signs in to PostgreSQL as postgres by peer; the role has no password"
        else
            print_error "Could not clear the postgres role's password."
            exit 1
        fi
    fi

    # Start and enable services
    print_step "Starting services..."
    service_start apache2
    service_start postgresql
    service_start "php${PHP_VERSION}-fpm"

    # Install Certbot for SSL
    print_step "Installing Certbot for SSL certificates..."
    apt install -y certbot python3-certbot-apache
    # Renewal is a default the package happens to set, and a default nobody
    # asserted is one a change of install method silently loses. Say it.
    if command -v systemctl > /dev/null 2>&1 && systemctl list-unit-files certbot.timer > /dev/null 2>&1; then
        systemctl enable --now certbot.timer > /dev/null 2>&1 \
            && print_success "certbot.timer is enabled: certificates renew on their own" \
            || print_warning "certbot.timer could not be enabled; renewal will not run on its own"
    elif [ -f /etc/cron.d/certbot ]; then
        print_success "certbot renews from /etc/cron.d/certbot"
    else
        print_warning "Neither certbot.timer nor /etc/cron.d/certbot exists; certificates will not renew on their own"
    fi

    # Configure PHP for production (fpm SAPI serves all web requests)
    print_step "Configuring PHP settings..."
    local PHP_INI="/etc/php/${PHP_VERSION}/fpm/php.ini"
    if [ ! -f "$PHP_INI" ]; then
        print_error "Expected PHP configuration at ${PHP_INI}, which does not exist"
        echo ""
        echo "PHP ${PHP_VERSION} installed but did not lay its fpm ini down where this"
        echo "script expects. Every tuning below would silently write nothing."
        exit 1
    fi
    cp "$PHP_INI" "${PHP_INI}.backup"

    # Settings for a small VPS, UTC, and the PostgreSQL extensions: one
    # definition, shared with host_housekeeping.sh (_host_files.sh), which
    # rebuilds this file from php.ini-production when it is moved aside.
    . "$SCRIPT_DIR/_host_files.sh"
    host_files_tune_php_ini "$PHP_INI"

    print_success "PHP configured"

    # Skip the firewall and security hardening in Docker. SSH login is
    # configure_ssh_access's, which install.sh server and docker both run.
    if is_docker; then
        print_info "Docker detected - skipping firewall and security hardening"
    else
        # Configure UFW firewall
        print_step "Configuring firewall..."
        ufw --force reset
        ufw default deny incoming
        ufw default allow outgoing
        ufw allow ssh
        ufw allow http
        ufw allow https
        # Postgres stays firewalled: management jobs run psql/pg_dump ON the
        # node over SSH, so nothing connects to 5432 from outside the box.
        ufw --force enable

        # fail2ban is configured by host_housekeeping (host_housekeeping.sh):
        # one implementation, also run by the host timer on every converge.
        host_housekeeping

        # Install automatic security updates
        print_step "Configuring automatic security updates..."
        apt install -y unattended-upgrades apt-listchanges

        tee /etc/apt/apt.conf.d/20auto-upgrades > /dev/null << 'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::Download-Upgradeable-Packages "1";
APT::Periodic::AutocleanInterval "7";
EOF

        tee /etc/apt/apt.conf.d/50unattended-upgrades > /dev/null << 'EOF'
Unattended-Upgrade::Allowed-Origins {
    "${distro_id}:${distro_codename}-security";
    "${distro_id}ESMApps:${distro_codename}-apps-security";
    "${distro_id}ESM:${distro_codename}-infra-security";
};
Unattended-Upgrade::Package-Blacklist {
};
Unattended-Upgrade::DevRelease "false";
Unattended-Upgrade::Remove-Unused-Dependencies "true";
Unattended-Upgrade::Automatic-Reboot "false";
Unattended-Upgrade::Automatic-Reboot-Time "02:00";
EOF

        print_success "Automatic security updates configured"

        # The modules the kernel never loads, the kernel's own settings and the
        # network settings (99-security.conf) are host_housekeeping.sh's (above),
        # on every machine and every converge.
    fi

    # Set proper permissions for web directory.
    #
    # /var/www belongs to root and nothing under it is given to www-data here.
    # A site's own permissions are set by fix_permissions.sh, which _site_init.sh
    # runs at the end of every site install in the mode that install is in — and
    # that script is the one place that knows the two sets apart: the code the
    # PHP pool executes (root-owned, read-only to the pool) and the data it
    # writes (uploads, cache, logs, its own). A blanket chown here handed the
    # pool write access to every file it runs before either set existed
    # (specs/read_only_tree.md).
    print_step "Setting up web directory permissions..."
    chown root:root /var/www/
    chmod 755 /var/www/

    # Restart services
    print_step "Restarting services..."
    service_restart apache2
    service_restart "php${PHP_VERSION}-fpm"

    # Remove policy-rc.d if we created it (Docker cleanup)
    allow_service_start

    # Display completion message
    print_header "Server Setup Complete!"

    local OS_PRETTY
    OS_PRETTY=$(grep '^PRETTY_NAME=' /etc/os-release 2>/dev/null | cut -d'"' -f2)
    echo -e "${GREEN}✓${NC} ${OS_PRETTY:-System} updated"
    echo -e "${GREEN}✓${NC} PHP ${PHP_VERSION} with required extensions installed"
    echo -e "${GREEN}✓${NC} Composer installed globally"
    echo -e "${GREEN}✓${NC} Apache web server configured"
    echo -e "${GREEN}✓${NC} PostgreSQL database server configured"
    echo -e "${GREEN}✓${NC} Certbot for SSL certificates installed"
    if ! is_docker; then
        echo -e "${GREEN}✓${NC} UFW firewall configured"
        echo -e "${GREEN}✓${NC} fail2ban installed and configured"
        echo -e "${GREEN}✓${NC} Automatic security updates enabled"
        echo -e "${GREEN}✓${NC} System security hardening applied"
    fi
    echo ""
    print_warning "=== NEXT STEPS ==="
    print_info "1. Create sites using: ./install.sh site SITENAME DOMAIN"
    echo ""
    print_success "Server is ready for site deployment!"
}

#==============================================================================
# SUBCOMMAND: site - Create a new Joinery site
#==============================================================================

do_site_create() {
    local FORCE_MODE=""
    local ALLOW_OLD_KERNEL=0
    local SITENAME=""
    local POSTGRES_PASSWORD=""
    local PASSWORD_FILE=""
    local PASSWORD_FROM_ARGV=0
    local DOMAIN_NAME=""
    local PORT=""
    local ACTIVATE_THEME=""
    local WITH_TEST_SITE=false
    local MANAGEMENT_NODE_URL=""
    local NO_SSL=false
    local THEMES=""
    local ADMIN_EMAIL="" ADMIN_FIRST_NAME="" ADMIN_LAST_NAME="" ADMIN_TIMEZONE=""
    local DORMANT=false
    local RELEASE_TREE_ONLY=false
    local COPY_OF=""
    local COPY_OF_KEY=""
    local ADMIN_PASSWORD_STDIN=false
    local NEW_SITE_ONLY=false

    # Parse arguments
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --docker)
                FORCE_MODE="docker"
                shift
                ;;
            --bare-metal)
                FORCE_MODE="bare-metal"
                shift
                ;;
            -y|--yes)
                ASSUME_YES=1
                shift
                ;;
            -q|--quiet)
                QUIET_MODE=1
                shift
                ;;
            --wipe-data)
                WIPE_DATA=1
                shift
                ;;
            --memory=*)
                CONTAINER_MEMORY="${1#*=}"; CONTAINER_MEMORY_GIVEN=1
                shift
                ;;
            --memory)
                CONTAINER_MEMORY="$2"; CONTAINER_MEMORY_GIVEN=1
                shift 2
                ;;
            --cpus=*)
                CONTAINER_CPUS="${1#*=}"; CONTAINER_CPUS_GIVEN=1
                shift
                ;;
            --cpus)
                CONTAINER_CPUS="$2"; CONTAINER_CPUS_GIVEN=1
                shift 2
                ;;
            --pids-limit=*)
                CONTAINER_PIDS="${1#*=}"; CONTAINER_PIDS_GIVEN=1
                shift
                ;;
            --disk=*)
                CONTAINER_DISK="${1#*=}"; CONTAINER_DISK_GIVEN=1
                shift
                ;;
            --disk)
                CONTAINER_DISK="$2"; CONTAINER_DISK_GIVEN=1
                shift 2
                ;;
            --pids-limit)
                CONTAINER_PIDS="$2"; CONTAINER_PIDS_GIVEN=1
                shift 2
                ;;
            --allow-downgrade)
                ALLOW_DOWNGRADE=1
                shift
                ;;
            --allow-old-kernel)
                ALLOW_OLD_KERNEL=1
                shift
                ;;
            --activate)
                ACTIVATE_THEME="$2"
                shift 2
                ;;
            --with-test-site)
                WITH_TEST_SITE=true
                shift
                ;;
            --enable-agent)
                # Accepted and changes nothing: the agent runs on every site.
                # Management nodes pass it, since an older release's install.sh
                # they may be installing reads it.
                shift
                ;;
            --no-ssl)
                NO_SSL=true
                shift
                ;;
            --dormant)
                DORMANT=true
                shift
                ;;
            --admin-password-stdin)
                ADMIN_PASSWORD_STDIN=true
                shift
                ;;
            --new-site-only)
                NEW_SITE_ONLY=true
                shift
                ;;
            --release-tree-only)
                RELEASE_TREE_ONLY=true
                shift
                ;;
            --copy-of=*)
                COPY_OF="${1#*=}"
                shift
                ;;
            --copy-of)
                COPY_OF="$2"
                shift 2
                ;;
            --copy-of-key=*)
                COPY_OF_KEY="${1#*=}"
                shift
                ;;
            --copy-of-key)
                COPY_OF_KEY="$2"
                shift 2
                ;;
            --management-node=*)
                MANAGEMENT_NODE_URL="${1#*=}"
                shift
                ;;
            --management-node)
                MANAGEMENT_NODE_URL="$2"
                shift 2
                ;;
            --admin-email=*)
                ADMIN_EMAIL="${1#*=}"
                shift
                ;;
            --admin-first-name=*)
                ADMIN_FIRST_NAME="${1#*=}"
                shift
                ;;
            --admin-last-name=*)
                ADMIN_LAST_NAME="${1#*=}"
                shift
                ;;
            --admin-timezone=*)
                ADMIN_TIMEZONE="${1#*=}"
                shift
                ;;
            --outbound-ceiling=*|--outbound-conn-rate=*|--outbound-conn-burst=*|--outbound-open-conns=*|--outbound-set-by=plane)
                consume_outbound_flag "$1"
                shift
                ;;
            --outbound-notice-gb=*)
                OUTBOUND_NOTICE_GB="${1#*=}"
                [[ "$OUTBOUND_NOTICE_GB" =~ ^[0-9]{1,6}$ ]] \
                    || { print_error "--outbound-notice-gb=${OUTBOUND_NOTICE_GB} is not a number of GB (1000; 0 turns the notice off)"; exit 1; }
                shift
                ;;
            --beta-root-access)
                # Accepted and not used: a management node on an older release
                # passes it when it installs this archive.
                shift
                ;;
            --no-mail-server)
                NO_MAIL_SERVER=1
                shift
                ;;
            --no-manager-backups)
                NO_MANAGER_BACKUPS=1
                shift
                ;;
            --mail-hostname=*)
                MAIL_HOSTNAME="${1#*=}"
                [[ "$MAIL_HOSTNAME" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$ ]] \
                    || { print_error "--mail-hostname=${MAIL_HOSTNAME} is not a host name (mail.example.com)"; exit 1; }
                shift
                ;;
            --services-url=*)
                SERVICES_URL="${1#*=}"
                [[ "$SERVICES_URL" =~ ^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?$ ]] \
                    || { print_error "--services-url=${SERVICES_URL} is not an https address with no path (https://example.com)"; exit 1; }
                shift
                ;;
            --admin-email)
                ADMIN_EMAIL="$2"
                shift 2
                ;;
            --password-file=*)
                PASSWORD_FILE="${1#*=}"
                shift
                ;;
            --password-file)
                PASSWORD_FILE="$2"
                shift 2
                ;;
            --themes=*)
                THEMES="${1#*=}"
                shift
                ;;
            --themes)
                # --themes alone means "download all" (default), --themes VALUE means specific list
                if [[ -n "${2:-}" && ! "$2" =~ ^- ]]; then
                    THEMES="$2"
                    shift 2
                else
                    # No value provided - keep THEMES empty to trigger "download all" behavior
                    THEMES=""
                    shift
                fi
                ;;
            --upgrade-server=*)
                UPGRADE_SERVER="${1#*=}"
                shift
                ;;
            --upgrade-server)
                UPGRADE_SERVER="$2"
                shift 2
                ;;
            -h|--help)
                echo "Usage: $0 site [OPTIONS] SITENAME [DOMAIN] [PORT]"
                        echo ""
                echo "Mode Options:"
                echo "  --docker      Force Docker mode (requires Docker installed)"
                echo "  --bare-metal  Force bare-metal mode (requires Apache/PHP/PostgreSQL)"
                echo ""
                echo "Site Options:"
                echo "  --admin-email=EMAIL    Address for the admin account (default none: it signs in as admin)"
                echo "  --admin-first-name=NAME, --admin-last-name=NAME, --admin-timezone=ZONE"
                echo "                         The admin account's name and timezone (default Admin, UTC)."
                echo "  --admin-password-stdin The admin account's first password is one line on stdin, shown to"
                echo "                         its owner elsewhere: the site asks for a new one at first sign-in"
                echo "  --new-site-only        A new site and nothing else: a site of this name already here is"
                echo "                         refused, never rebuilt, and so is a port already in use or a domain"
                echo "                         another site here serves. A failed run removes what it made"
                echo "  Environment (optional, secrets never on argv):"
                echo "    JOINERY_ADMIN_PASSWORD   the admin password the owner chose (else generated)"
                echo "    JOINERY_ADMIN_PASSWORD_SHOWN=1  that password is shown to the owner elsewhere: ask for a new one at first sign-in"
                echo "    JOINERY_INSTALL_BUNDLE   plugin bundle, default personal; none skips it"
                echo "    JOINERY_MAIL_API_KEY     sending key: email is set up during the install"
                echo "    JOINERY_MAIL_PROVIDER    which provider the key is for (blank: detected from the key)"
                echo "    JOINERY_BACKUP_BUCKET    bucket that becomes the backup target, with"
                echo "    JOINERY_BACKUP_KEY_ID    JOINERY_BACKUP_KEY (and JOINERY_BACKUP_PROVIDER, any"
                echo "                             the Backups page offers, default b2, with"
                echo "                             JOINERY_BACKUP_REGION or _ENDPOINT where it asks)"
                echo "    JOINERY_DNS_CREDENTIAL   DNS credential kept for the mail records, as the"
                echo "                             JSON utils/install_dns_credential.php takes"
                echo "  --activate THEME       Set active theme after installation"
                echo "  --with-test-site       Create companion test site (bare-metal only)"
                echo "  --management-node=URL  Have the site's agent ask to join that management node"
                echo "  --no-ssl               Skip automatic SSL certificate setup"
                echo "  --dormant --copy-of=ID The target of a site copy: bare metal, alone on the"
                echo "                         machine, or with --docker and its port a container on"
                echo "                         the site container engine; no certificate attempt, and"
                echo "                         quiet (no visitors, nothing sent, no cron, no"
                echo "                         installers) until it takes over node ID's identity"
                echo "  --release-tree-only    Build the site from this release tree alone: no core archive"
                echo "                         over it, no theme, plugin or bundle fetched (the tree must"
                echo "                         carry its signed manifest; the host agent passes it)"
                echo "  --copy-of-key=BASE64   With --copy-of: the source's agent public key, the one"
                echo "                         key this copy takes the source's export from"
                echo "  --memory=SIZE          Memory budget for the container (512m, 2g)."
                echo "                         Unlimited by default. Set it on any host running"
                echo "                         more than one site: PostgreSQL sizes its memory"
                echo "                         from this, and skips sizing without it. A rebuild"
                echo "                         keeps the budget it had; --memory=none lifts it."
                echo "  --cpus=N               CPU ceiling for the container, in cores (1.0, 0.5)."
                echo "                         None by default. A rebuild keeps it; none lifts it."
                echo "  --pids-limit=N         Ceiling on the container's processes and threads."
                echo "                         512 for a new site, at least 128. A rebuild keeps"
                echo "                         it; none lifts it."
                echo "  --outbound-ceiling=MBIT|off  The container's own speed ceiling; and"
                echo "  --outbound-conn-rate=N, --outbound-conn-burst=N, --outbound-open-conns=N"
                echo "                         its own connection limits. Absent: the machine's"
                echo "                         (200 Mbit/s; 20 a second, bursts to 100; 256 open)."
                echo "                         A rebuild keeps them; default takes one back."
                echo "  --outbound-notice-gb=N Tell the admins past N GB sent in a month (1000;"
                echo "                         0 turns it off). A setting the site can change."
                echo "  --no-mail-server       Bare metal: no mail server on this machine. The site"
                echo "                         receives through a relay (local_mail_server = none)."
                echo "  --no-manager-backups   The management node keeps no backups for this site: the"
                echo "                         site offers its owner where to store them."
                echo "  --services-url=URL     Where the site buys email and backup storage (https://...)"
                echo "  --mail-hostname=NAME   The name the site's own mail server receives at"
                echo ""
                echo "Automation:"
                echo "  -y / --yes     Auto-accept: remove existing container, keep volumes"
                echo "  --wipe-data    Combined with -y: also delete data volumes (fresh install)"
                echo "                 DANGER: irreversible, destroys all site data"
                echo "  --allow-downgrade  Rebuild even though this archive's code is older than"
                echo "                 what the site is running. DANGER: replaces the running code"
                echo "                 with older code, against a database already migrated forward"
                echo ""
                echo "Parameters:"
                echo "  SITENAME      Site/database name (required)"
                echo "  PASSWORD      PostgreSQL password (required, use '-' to auto-generate)"
                echo "  DOMAIN        Domain name (optional, defaults to server IP)"
                echo "  PORT          Web port (Docker only, default: 8080)"
                echo ""
                echo "SSL:"
                echo "  SSL is automatically configured when a domain is provided."
                echo "  DNS must point to this server. Use --no-ssl to skip."
                echo ""
                echo "Auto-detection:"
                echo "  - With PORT specified: Docker mode"
                echo "  - Without PORT: Bare-metal mode"
                exit 0
                ;;
            *)
                # A flag this loop does not know is a stop, never a silent
                # discard — it would otherwise be consumed as a positional.
                # Bare "-" stays positional: it means auto-generate password.
                if [[ "$1" == -* && "$1" != "-" ]]; then
                    print_error "Unknown option for site: $1"
                    exit 1
                fi
                if [ -z "$SITENAME" ]; then
                    SITENAME="$1"
                elif [ -z "$POSTGRES_PASSWORD" ] && [ -z "$PASSWORD_FILE" ]; then
                    # Check if this looks like a domain or port (skip password)
                    # Domain: contains a dot (example.com, localhost.local)
                    # Port: all digits
                    if [[ "$1" =~ \. ]] || [[ "$1" =~ ^[0-9]+$ ]]; then
                        # Looks like domain or port - skip password slot
                        if [ -z "$DOMAIN_NAME" ]; then
                            DOMAIN_NAME="$1"
                        else
                            PORT="$1"
                        fi
                    else
                        POSTGRES_PASSWORD="$1"
                        # Everything in argv is readable by every user on the box
                        # via ps, for as long as the install runs. Recorded here
                        # so the warning below can name the safe alternatives.
                        # A bare '-' is the placeholder for "generate one", not
                        # a password, so it exposes nothing.
                        if [ "$1" != "-" ]; then
                            PASSWORD_FROM_ARGV=1
                        fi
                    fi
                elif [ -z "$DOMAIN_NAME" ]; then
                    DOMAIN_NAME="$1"
                elif [ -z "$PORT" ]; then
                    PORT="$1"
                fi
                shift
                ;;
        esac
    done

    # A machine prepared before server and docker asked, or a prepared
    # container moved to an older host: one more site whose uploads would not
    # be processed. Only a NEW site is refused. One that is already here (its
    # run spec, or its folder on bare metal) is being made again: a rebase has
    # by now removed its old container and database volume, and stopping
    # would leave it with neither. That site is warned, as an upgrade is.
    # It reads nothing and prints only when the kernel is below the floor.
    if site_is_here "$SITENAME"; then
        kernel_floor_check 1 || exit 1
    else
        kernel_floor_check "${ALLOW_OLD_KERNEL:-0}" || exit 1
    fi

    # The admin account's first password, from stdin: what the host agent
    # passes, since it hands a script no environment and argv is visible to
    # every process on the box. Read first, before anything prints or prompts.
    # A missing or empty line fails the install rather than falling back to a
    # password only the machine knows: the owner is shown this one.
    if [ "$ADMIN_PASSWORD_STDIN" = true ]; then
        if [ "$DORMANT" = true ]; then
            print_error "A dormant copy makes no admin account: no --admin-password-stdin"
            exit 1
        fi
        local stdin_password=""
        IFS= read -r stdin_password || true
        if [ -z "$stdin_password" ]; then
            print_error "--admin-password-stdin: no password on stdin"
            exit 1
        fi
        JOINERY_ADMIN_PASSWORD="$stdin_password"
        JOINERY_ADMIN_PASSWORD_SHOWN=1
        export JOINERY_ADMIN_PASSWORD JOINERY_ADMIN_PASSWORD_SHOWN
        unset stdin_password
    fi

    # At a keyboard, the admin account may also be given its owner's address:
    # sign-in then takes it or the username admin, and password reset has
    # somewhere to send once the site can mail. Same conditions as the
    # password question below; --admin-email or JOINERY_ADMIN_EMAIL answers it.
    if [ "$DORMANT" != true ] && [ -z "$ADMIN_EMAIL" ] && [ -z "${JOINERY_ADMIN_EMAIL:-}" ] \
        && [ "$ASSUME_YES" -eq 0 ] && [ -t 0 ] \
        && [ ! -f "/var/www/html/${SITENAME}/config/Globalvars_site.php" ]; then
        local admin_email_typed=""
        # Keys typed ahead are not answers to this. A yes/no question that
        # reads one key leaves the
        # Enter pressed after it waiting, and in 'install.sh server && install.sh
        # site' that Enter would answer here, skipping the address, or shift
        # every answer after it by one.
        while IFS= read -r -t 0.2 _; do :; done
        echo ""
        echo -n "Admin email address (you can sign in with it or with 'admin'; leave empty to skip): "
        IFS= read -r admin_email_typed || true
        admin_email_typed="$(printf '%s' "$admin_email_typed" | tr -d '[:space:]')"
        if [ -n "$admin_email_typed" ]; then
            if [[ ! "$admin_email_typed" =~ ^[^@]+@[^@]+\.[^@]+$ ]]; then
                print_error "'$admin_email_typed' is not an email address."
                exit 1
            fi
            ADMIN_EMAIL="$admin_email_typed"
        fi
    fi

    # At a keyboard, the owner chooses the admin password, and must: a password
    # only the machine knows has to be written to config/admin_credentials.txt
    # and replaced at first sign-in, and the person at the keyboard has to find
    # that file first. Unattended runs (-y, no terminal) keep generating one:
    # nobody is there to ask, and the script that ran it reads the file. A kept
    # site (its config is already here) is not asked, since _site_init.sh sets
    # the password only on a new database. A wrong answer is asked again.
    if [ "$DORMANT" != true ] && [ -z "${JOINERY_ADMIN_PASSWORD:-}" ] \
        && [ "$ASSUME_YES" -eq 0 ] && [ -t 0 ] \
        && [ ! -f "/var/www/html/${SITENAME}/config/Globalvars_site.php" ]; then
        local admin_pw="" admin_pw_confirm="" admin_pw_try=0
        while IFS= read -r -t 0.2 _; do :; done
        echo ""
        echo "Choose the password for this site's admin account (username: admin, at least 8 characters)."
        while [ -z "${JOINERY_ADMIN_PASSWORD:-}" ]; do
            admin_pw_try=$((admin_pw_try + 1))
            if [ "$admin_pw_try" -gt 3 ]; then
                print_error "No admin password was chosen. Please run the command again."
                exit 1
            fi
            echo -n "Admin password: "
            IFS= read -rs admin_pw || true
            echo ""
            if [ "${#admin_pw}" -lt 8 ]; then
                echo "  The password must be at least 8 characters."
                continue
            fi
            echo -n "Confirm admin password: "
            IFS= read -rs admin_pw_confirm || true
            echo ""
            if [ "$admin_pw" != "$admin_pw_confirm" ]; then
                echo "  The two passwords do not match."
                continue
            fi
            JOINERY_ADMIN_PASSWORD="$admin_pw"
            export JOINERY_ADMIN_PASSWORD
        done
        unset admin_pw admin_pw_confirm admin_pw_try
    fi

    # A dormant install is the target of a site copy (specs/site_copy.md): a
    # site that will be replaced whole by its source's backups, and must never
    # act before then. It says whose copy it is and makes no certificate
    # attempt: the source's certificate travels with the copy, or a copy from
    # backups gets its own at the switch. On bare metal it is alone on the
    # machine (the quiet state quiets the machine). In a container, --docker
    # with its port, on a host whose sites run on the site container engine,
    # its host keeps it quiet beside the others (specs/site_container_engine.md D9).
    local DORMANT_CONTAINER=false
    if [ "$DORMANT" = true ] || [ -n "$COPY_OF" ] || [ -n "$COPY_OF_KEY" ]; then
        if [ "$DORMANT" != true ] || ! [[ "$COPY_OF" =~ ^[1-9][0-9]{0,17}$ ]]; then
            print_error "--dormant and --copy-of=NODE_ID go together, and NODE_ID is the source's node number"
            exit 1
        fi
        # The source's agent public key: 32 bytes, base64. The copy trusts an
        # export signed by this key and no other (copy_import).
        if ! [[ "$COPY_OF_KEY" =~ ^[A-Za-z0-9+/]{43}=$ ]]; then
            print_error "--copy-of-key=BASE64 is the source's agent public key, as the management node prints it"
            exit 1
        fi
        if [ "$WITH_TEST_SITE" = true ]; then
            print_error "A dormant copy is one site: no --with-test-site"
            exit 1
        fi
        if [ "$FORCE_MODE" = "docker" ] || [ -n "$PORT" ]; then
            if [ "$FORCE_MODE" != "docker" ] || [ -z "$PORT" ]; then
                print_error "A dormant copy in a container names --docker and its port together"
                exit 1
            fi
            DORMANT_CONTAINER=true
        else
            NO_SSL=true
        fi
    fi

    # --release-tree-only: the site is this tree and nothing else. It is what a
    # host agent passes when it has verified the tree against its signed
    # manifest, so nothing the upgrade server serves unsigned becomes the
    # site's code (reviewer2 WP5 R1); a site from it has no theme or plugin
    # but what the tree carries, and installs no bundle.
    if [ "$RELEASE_TREE_ONLY" = true ]; then
        local tree_root
        tree_root="$(dirname "$(dirname "$SCRIPT_DIR")")"
        if [ ! -f "$tree_root/RELEASE_MANIFEST" ] || [ ! -f "$tree_root/RELEASE_MANIFEST.sig" ]; then
            print_error "--release-tree-only builds from a release tree that carries its signed manifest, and $tree_root has none"
            exit 1
        fi
        if [ -n "$ACTIVATE_THEME" ]; then
            print_error "--release-tree-only adds no theme, so there is none to --activate"
            exit 1
        fi
        export JOINERY_INSTALL_BUNDLE=none
    fi

    # Validate required parameters
    if [ -z "$SITENAME" ]; then
        print_error "SITENAME is required"
        echo "Usage: $0 site [--docker|--bare-metal] SITENAME [DOMAIN] [PORT]"
        exit 1
    fi
    # The name is the container's, the database's, the site directory's, the
    # outbound limits' counter's and, behind joinery_, the database account's.
    # Docker takes no one-letter container name; the account (site_db_role.sh)
    # takes no hyphen, no digit first and at most 41 characters.
    if ! [[ "$SITENAME" =~ ^[a-z][a-z0-9_]{1,40}$ ]]; then
        print_error "SITENAME '${SITENAME}' is not a site name: 2 to 41 of a-z, 0-9 and _, starting with a letter"
        exit 1
    fi
    # Its test site is <name>_test, which has a database account of its own.
    if [ "$WITH_TEST_SITE" = true ] && [ "${#SITENAME}" -gt 36 ]; then
        print_error "SITENAME '${SITENAME}' is too long for a site with a test site: at most 36 characters, since the test site's name adds _test. Nothing was changed."
        exit 1
    fi
    # <name>_test beside a site <name> is that site's test site (--with-test-site
    # makes it without coming here): a site made under the name would be read as
    # one, and given no test-site host of its own (_vhost_render.sh).
    if [[ "$SITENAME" == *_test && -f "/var/www/html/${SITENAME%_test}/config/Globalvars_site.php" ]]; then
        print_error "A site named ${SITENAME} beside the site ${SITENAME%_test} is that site's test site (install.sh site ${SITENAME%_test} --with-test-site makes it). Choose another name. Nothing was changed."
        exit 1
    fi

    # No database password exists to give: root signs in as postgres by peer and
    # each site gets its own role (site_db_role.sh). A password handed in the way
    # older callers did is accepted and not used.
    if [ -n "$PASSWORD_FILE" ] || { [ -n "$POSTGRES_PASSWORD" ] && [ "$POSTGRES_PASSWORD" != "-" ]; }; then
        print_info "No database password is needed (root signs in by peer); the one given is not used."
    fi
    if [ "$PASSWORD_FROM_ARGV" -eq 1 ]; then
        print_warning "A password was passed on the command line, where every user on this box can read it (ps); it is not used, and it is in your shell history."
    fi
    POSTGRES_PASSWORD=""

    # Check if running as root
    if [ "$EUID" -ne 0 ]; then
        print_error "This command must be run as root (use sudo)"
        exit 1
    fi

    # Determine mode
    local MODE=""

    if [ "$FORCE_MODE" = "docker" ]; then
        if ! is_docker_available; then
            print_error "Docker mode requested but Docker is not installed or running"
            print_info "Run './install.sh docker' first to install Docker"
            exit 1
        fi
        MODE="docker"
    elif [ "$FORCE_MODE" = "bare-metal" ]; then
        if ! check_bare_metal_ready; then
            exit 1
        fi
        MODE="bare-metal"
    elif [ -n "$PORT" ]; then
        # PORT specified implies Docker mode
        if ! is_docker_available; then
            print_error "PORT specified but Docker is not available"
            print_info "Either remove PORT parameter for bare-metal mode, or install Docker first"
            exit 1
        fi
        MODE="docker"
    elif is_docker_available; then
        # Docker is available, use it
        MODE="docker"
        PORT="${PORT:-8080}"
    else
        # Fall back to bare-metal
        if ! check_bare_metal_ready; then
            exit 1
        fi
        MODE="bare-metal"
    fi

    # A limit bounds a container. A bare-metal site has none to bound, and a
    # limit asked for and silently not applied is worse than being told.
    if [ "$MODE" = "bare-metal" ] && [ $((CONTAINER_MEMORY_GIVEN + CONTAINER_CPUS_GIVEN + CONTAINER_PIDS_GIVEN + CONTAINER_DISK_GIVEN)) -gt 0 ]; then
        print_error "--memory, --cpus, --pids-limit and --disk limit a site container; a bare-metal site has none. Leave them out, or install the site in Docker"
        exit 1
    fi
    # A bare-metal site sends as the web server's user, which every site on the
    # machine shares: its outbound figures are the machine's.
    if [ "$MODE" = "bare-metal" ] && [ "${#OUTBOUND_FIGURE_ARGS[@]}" -gt 0 ]; then
        print_error "--outbound-* figures on a site are a container site's own; a bare-metal site shares the machine's. Set those with install.sh server --outbound-..., or sudo joinery-limits ceiling MBIT. Nothing was changed"
        exit 1
    fi

    # --new-site-only: what a host agent passes for a new site (site_create).
    # -y would otherwise stop and rebuild a container of the same name over
    # its volumes: another customer's site, on a shared host. A site of that
    # name here, by its container, run spec or any of its volumes, is refused.
    if [ "$NEW_SITE_ONLY" = true ]; then
        if [ "$DORMANT" = true ] || [ "$MODE" != "docker" ]; then
            print_error "--new-site-only is a new site in a container: --docker, and never --dormant"
            exit 1
        fi
        # A name or a domain this host already has is refused; what an earlier
        # run of this same install left unfinished is cleared (its mark says so).
        new_site_begin "$SITENAME" "$DOMAIN_NAME"
        # From here everything named ${SITENAME} on this host is this run's own:
        # the name was just proved free. A run that fails from here removes it
        # whole, so a retry finds the name free again instead of refused for
        # ever. Never set before the check above: what a refused run finds of
        # that name is somebody else's. A run killed outright (the agent's
        # time limit) skips this and leaves its mark beside its remains, which
        # is how the next run knows to clear them.
        NEW_SITE_CLEANUP_NAME="$SITENAME"
        trap 'new_site_rc=$?; trap - EXIT; first_boot_stage_drop; new_site_rc="$(new_site_end "$NEW_SITE_CLEANUP_NAME" "$new_site_rc")"; exit "${new_site_rc:-1}"' EXIT
    else
        # Any other install of this name is a person's, and takes the site as
        # theirs: it is no longer the remains of an unfinished new-site install.
        rm -f "$(new_site_mark "$SITENAME")" 2>/dev/null || true
    fi

    if [ "$DORMANT" = true ] && [ "$DORMANT_CONTAINER" = true ]; then
        if [ "$MODE" != "docker" ] || [ "$(site_engine_kind 2>/dev/null)" != "podman" ]; then
            print_error "A dormant copy in a container goes on a host whose sites run on the site container engine, which keeps it quiet beside its other sites. This one's run on $(site_engine_kind 2>/dev/null || echo 'an engine that could not be named')."
            exit 1
        fi
        # The host's own copy, which its housekeeping installs and keeps
        # current from its support bundle, with the engine's hook: never this
        # release's, which may be older than the host's (reviewer2 WP5 R5).
        if [ ! -x /usr/local/sbin/joinery-site-quiet ] || [ ! -f /etc/containers/oci/hooks.d/joinery-site-quiet.json ]; then
            print_error "A dormant copy in a container is kept quiet by its host, and this host's housekeeping has not installed that yet (/usr/local/sbin/joinery-site-quiet and its hook). Run the host's converge, then try again."
            exit 1
        fi
        # A copy is a new site: a site of that name already here (its
        # container, its run spec or any of its volumes, by exact name) is
        # never rebuilt into one, which -y would otherwise do.
        local copy_clash=""
        copy_clash="$(site_name_remains "$SITENAME")" || {
            print_error "The container engine did not answer, so whether this host already has a site named ${SITENAME} cannot be told. Nothing was changed."
            exit 1
        }
        if [ -n "$copy_clash" ]; then
            print_error "This host already has a site named ${SITENAME} (${copy_clash}). A copy is a new site; nothing was changed."
            exit 1
        fi
        # Nor an address of one: the copy's proxy file would name it too, and
        # the web server serves whichever file loads first, so a copy could
        # answer for a site of this host that never moved.
        refuse_served_domain "$SITENAME" "$DOMAIN_NAME" "A copy is a new site"
        export JOINERY_DORMANT_COPY_OF="$COPY_OF"
        export JOINERY_DORMANT_COPY_OF_KEY="$COPY_OF_KEY"
    elif [ "$DORMANT" = true ]; then
        if [ "$MODE" != "bare-metal" ]; then
            print_error "A dormant copy is bare metal; this machine would install it in Docker. Use --bare-metal."
            exit 1
        fi
        local other_site
        for other_site in /var/www/html/*/config/Globalvars_site.php; do
            [ -f "$other_site" ] || continue
            other_site="$(basename "$(dirname "$(dirname "$other_site")")")"
            if [ "$other_site" != "$SITENAME" ]; then
                print_error "This machine already hosts the site $other_site. A dormant copy is quiet machine-wide, so it goes on a machine of its own."
                exit 1
            fi
        done
        if is_docker_available && [ -n "$(site_engine ps -aq 2>/dev/null)" ]; then
            print_error "This machine runs Docker containers. A dormant copy is quiet machine-wide, so it goes on a machine of its own."
            exit 1
        fi
        export JOINERY_DORMANT_COPY_OF="$COPY_OF"
        export JOINERY_DORMANT_COPY_OF_KEY="$COPY_OF_KEY"
    fi

    print_header "Creating Joinery Site: $SITENAME"
    print_info "Mode: $MODE"
    if [ "$DORMANT" = true ]; then
        print_info "Dormant: a copy of node $COPY_OF (no certificate attempt; quiet when installed)"
    fi
    if [ -n "$ACTIVATE_THEME" ]; then
        print_info "Theme: $ACTIVATE_THEME"
    fi
    if [ "$WITH_TEST_SITE" = true ]; then
        print_info "Test site: enabled"
    fi
    if [ "$NO_SSL" = true ]; then
        print_info "SSL: disabled"
    fi

    # Early DNS check. Informational only: "no cert yet" is handled gracefully all
    # the way down (provision_origin_cert tries HTTP-01, then DNS-01, then returns
    # without issuing; the :443 host answers with the placeholder and the :80
    # redirect waits for a real certificate, so the site serves HTTP).
    if should_setup_ssl "$DOMAIN_NAME" "$NO_SSL"; then
        print_step "Checking DNS configuration for SSL..."
        # Capture return code without set -e killing the script
        local dns_result=0
        check_dns_points_here "$DOMAIN_NAME" || dns_result=$?

        if [ $dns_result -eq 0 ]; then
            # Direct DNS match - proceed with Let's Encrypt
            print_success "DNS validated - $DOMAIN_NAME points to this server"
        elif [ $dns_result -eq 2 ]; then
            # Cloudflare proxy detected. The origin certificate is issued the
            # same way as a direct one: the HTTP-01 challenge arrives through
            # the edge. Cloudflare must be on Full, not Full (Strict), until it
            # has landed - Strict refuses to reach an origin with no certificate.
            print_success "Cloudflare proxy detected - the origin certificate is issued through the edge"
            echo ""
            print_info "Keep Cloudflare SSL/TLS on Full until the first certificate lands; then Full (Strict) works."
            echo ""
        else
            # DNS doesn't point here and it's not Cloudflare. The install goes
            # ahead on HTTP; the certificate is the only thing deferred. (If the
            # name reaches here through some other edge, provision_origin_cert
            # finds that out for itself when it runs.)
            echo ""
            print_warning "DNS for $DOMAIN_NAME does not point to this server yet"
            echo ""
            echo "Installation continues. Your site will be reachable over HTTP. A retry"
            echo "timer issues the certificate on its own once the name reaches this box;"
            echo "the command to issue one by hand is printed in the summary at the end."
            echo ""
        fi
    fi

    # _site_init.sh reads both of these from the environment, the same way it
    # already reads JOINERY_ADMIN_PASSWORD. UPGRADE_SERVER is exported because
    # the finished site records it as the place its upgrades come from.
    if [ -n "$ADMIN_EMAIL" ]; then
        export JOINERY_ADMIN_EMAIL="$ADMIN_EMAIL"
    fi
    # Who the admin account is, when whoever asked for the site already knows
    # (a buyer's name and timezone): the first sign-in is not greeted as "Admin".
    if [ -n "${ADMIN_FIRST_NAME:-}" ]; then export JOINERY_ADMIN_FIRST_NAME="$ADMIN_FIRST_NAME"; fi
    if [ -n "${ADMIN_LAST_NAME:-}" ]; then export JOINERY_ADMIN_LAST_NAME="$ADMIN_LAST_NAME"; fi
    if [ -n "${ADMIN_TIMEZONE:-}" ]; then export JOINERY_ADMIN_TIMEZONE="$ADMIN_TIMEZONE"; fi
    if [ -n "$OUTBOUND_NOTICE_GB" ]; then
        export JOINERY_OUTBOUND_NOTICE_GB="$OUTBOUND_NOTICE_GB"
    fi
    if [ "$NO_MAIL_SERVER" -eq 1 ]; then
        export JOINERY_NO_MAIL_SERVER=1
    fi
    if [ "$NO_MANAGER_BACKUPS" -eq 1 ]; then
        export JOINERY_NO_MANAGER_BACKUPS=1
    fi
    if [ -n "$SERVICES_URL" ]; then
        export JOINERY_SERVICES_URL="$SERVICES_URL"
    fi
    if [ -n "$MAIL_HOSTNAME" ] && [ "$NO_MAIL_SERVER" -ne 1 ]; then
        export JOINERY_MAIL_HOSTNAME="$MAIL_HOSTNAME"
    fi
    export UPGRADE_SERVER

    if [ "$MODE" = "docker" ]; then
        do_site_docker "$SITENAME" "$DOMAIN_NAME" "$PORT" "$ACTIVATE_THEME" "$NO_SSL"
    else
        do_site_baremetal "$SITENAME" "$DOMAIN_NAME" "$ACTIVATE_THEME" "$WITH_TEST_SITE" "$NO_SSL"
    fi
}

#------------------------------------------------------------------------------
# Rebuild guard: a rebuild must never move a site's code backward
#------------------------------------------------------------------------------

# The three volumes that hold a site's code, as `volume_suffix:container_path`.
# Everything an in-place upgrade writes is under one of them. They are siblings
# of the data volumes rather than one volume at the site root, so no volume is
# ever mounted inside another.
CODE_VOLUMES=(
    "code:public_html"
    "vendor:vendor"
    "scripts:maintenance_scripts"
)

# Every volume a site owns, code and data alike — the full set `--wipe-data`
# deletes. Held in one place because it was previously spelled out at each
# removal site, and a list that is written twice is a list that drifts: a volume
# added to one copy and not the other survives a wipe that promised to be total.
ALL_SITE_VOLUMES=(
    code vendor scripts
    postgres uploads storage config backups static
    logs cache sessions apache_logs pg_logs agent deploy state
)

# Delete every volume belonging to a site. Irreversible: this is the database,
# the uploads, the config that holds secret_box_key, and the backups. Only ever
# called behind --wipe-data.
remove_site_volumes() {
    local SITENAME="$1"
    local vol
    for vol in "${ALL_SITE_VOLUMES[@]}"; do
        site_engine volume rm "${SITENAME}_${vol}" 2>/dev/null || true
    done
}

# What this host already holds of a site named NAME, by exact name: its
# container, its run spec, any of its volumes. Prints them, or nothing when
# the name is free. Returns 1 when the engine did not answer: "no such site"
# is never read from silence, because the caller goes on to build over the
# name. NEW_SITE_ROOT is a gate's scratch root.
site_name_remains() {  # NAME
    local name="$1" names vol found=""
    names="$(site_engine ps -a --format '{{.Names}}' 2>/dev/null)" || return 1
    if grep -qx -- "$name" <<< "$names"; then
        found="its container"
    fi
    if [ -e "${NEW_SITE_ROOT:-}/etc/joinery/sites/${name}/run_spec" ]; then
        found="${found:+$found, }its run spec"
    fi
    for vol in "${ALL_SITE_VOLUMES[@]}"; do
        if site_engine volume inspect "${name}_${vol}" > /dev/null 2>&1; then
            found="${found:+$found, }its volumes"
            break
        fi
    done
    printf '%s' "$found"
}

# The other site on this host whose proxy file already answers for DOMAIN (a
# ServerName or ServerAlias), or nothing. Two files with one name and the web
# server serves whichever loads first.
site_domain_owner() {  # NAME DOMAIN
    local name="$1" domain="${2,,}" vhost
    [ -n "$domain" ] || return 0
    for vhost in "${NEW_SITE_ROOT:-}"/etc/apache2/sites-available/*.conf; do
        [ -f "$vhost" ] || continue
        if [ "$(basename "$vhost" .conf)" = "$name" ]; then
            continue
        fi
        if awk -v d="$domain" 'tolower($1) == "servername" || tolower($1) == "serveralias" {
                for (i = 2; i <= NF; i++) if (tolower($i) == d) { found = 1 } }
                END { exit found ? 0 : 1 }' "$vhost" 2>/dev/null; then
            basename "$vhost" .conf
            return 0
        fi
    done
    return 0
}

# Exits 1, saying WHAT, when another site on this host already serves DOMAIN or
# its www name, which the new site's own proxy file would name as well.
refuse_served_domain() {  # NAME DOMAIN WHAT
    local d owner
    [ -n "$2" ] || return 0
    for d in "$2" "www.$2"; do
        owner="$(site_domain_owner "$1" "$d")"
        if [ -n "$owner" ]; then
            print_error "Another site on this host (${owner}) already serves ${d}. $3; nothing was changed."
            exit 1
        fi
    done
}

# The mark of a new-site install that has not finished (--new-site-only): made
# once the name is proved free, gone when the install finishes or its failure
# has been cleaned up. A run killed outright (the host agent's time limit, a
# power loss) leaves it beside what it had made, and it is the one thing that
# tells the next run those remains are an install that never finished, never a
# site somebody uses.
new_site_mark() {  # NAME
    printf '%s' "${NEW_SITE_ROOT:-}/etc/joinery/new-site/$1"
}

# Remove a site whole, with the removal tool beside this tree. A gate under
# NEW_SITE_ROOT names a stand-in.
new_site_remove() {  # NAME
    local tool="$SCRIPT_DIR/../sysadmin_tools/remove_account.sh"
    if [ -n "${NEW_SITE_ROOT:-}" ] && [ -n "${NEW_SITE_REMOVE_TOOL:-}" ]; then
        tool="$NEW_SITE_REMOVE_TOOL"
    fi
    [ -f "$tool" ] || { echo "The removal tool ($tool) is not in this tree." >&2; return 1; }
    bash "$tool" "$1" -y >&2
}

# --new-site-only, before anything is made: refuse a name or a domain this
# host already has, clear what an earlier unfinished run of the same install
# left, and mark this one unfinished. Exits 1 on a refusal, nothing changed.
new_site_begin() {  # NAME DOMAIN
    local name="$1" domain="$2" mark clash
    mark="$(new_site_mark "$name")"
    clash="$(site_name_remains "$name")" || {
        print_error "The container engine did not answer, so whether this host already has a site named ${name} cannot be told. Nothing was changed."
        exit 1
    }
    if [ -n "$clash" ] && [ -f "$mark" ]; then
        print_info "An earlier install of ${name} never finished (${mark}); removing what it left (${clash})."
        new_site_remove "$name" || {
            print_error "What the unfinished install of ${name} left could not be removed. Nothing more was changed."
            exit 1
        }
        clash="$(site_name_remains "$name")" || {
            print_error "The container engine did not answer after the unfinished install of ${name} was removed. Nothing more was changed."
            exit 1
        }
    fi
    if [ -n "$clash" ]; then
        print_error "This host already has a site named ${name} (${clash}). This install makes a new site only; nothing was changed."
        exit 1
    fi
    refuse_served_domain "$name" "$domain" "This install makes a new site only"
    mkdir -p "$(dirname "$mark")"
    date -u '+%Y-%m-%dT%H:%M:%SZ' > "$mark"
}

# --new-site-only, as the script exits with RC: a finished install loses its
# mark; a failed one is removed whole, so a retry finds the name free, and
# keeps its mark only when that removal did not finish. Prints the exit code
# the script ends with.
new_site_end() {  # NAME RC
    local name="$1" rc="$2" mark
    mark="$(new_site_mark "$name")"
    if [ "$rc" -eq 0 ]; then
        rm -f "$mark" 2>/dev/null || true
        if [ -e "$mark" ]; then
            echo "The install of ${name} finished, but its unfinished mark (${mark}) could not be removed, and a site that keeps it would be taken for remains." >&2
            rc=1
        fi
    fi
    if [ "$rc" -ne 0 ]; then
        echo "The install of ${name} failed (exit ${rc}); removing what it made so it can be run again." >&2
        if new_site_remove "$name"; then
            rm -f "$mark" 2>/dev/null || true
        else
            echo "Removing the failed ${name} did not finish; the next install of it tries again." >&2
        fi
    fi
    printf '%s' "$rc"
}

# The PostgreSQL major a site's database volume holds, read straight off the
# host filesystem like the code check below: the version of each cluster under
# it (/var/lib/postgresql/<major>/main/PG_VERSION inside the container). Empty
# when there is no volume or no cluster in it — a fresh site.
site_database_majors() {
    local SITENAME="$1"
    local MOUNTPOINT f
    MOUNTPOINT=$(site_engine volume inspect -f '{{ .Mountpoint }}' "${SITENAME}_postgres" 2>/dev/null) || return 0
    [ -n "$MOUNTPOINT" ] || return 0
    for f in "${MOUNTPOINT}"/*/main/PG_VERSION; do
        [ -f "$f" ] && tr -cd '0-9' < "$f" && echo
    done | sort -n | tr '\n' ' ' | sed 's/ *$//'
}

# The PostgreSQL major an image carries: the one server installed in it.
image_postgres_major() {
    site_engine run --rm --entrypoint ls "$1" /usr/lib/postgresql 2>/dev/null | sort -n | tail -1
}

# Refuse a rebuild that would mount the site's database under a server that
# cannot open it. The volume keeps a cluster per major under
# /var/lib/postgresql/<major>/main; an image whose PostgreSQL is another major
# looks for its own directory, finds none, and the container never starts. The
# data is untouched either way — this says so while the old container still
# runs, instead of after it has been removed.
refuse_database_major_mismatch() {
    local SITENAME="$1" IMAGE="$2"
    local HAVE WANT
    HAVE="$(site_database_majors "$SITENAME")"
    [ -n "$HAVE" ] || return 0
    WANT="$(image_postgres_major "$IMAGE")"
    if [ -z "$WANT" ]; then
        print_warning "Could not read the PostgreSQL version inside ${IMAGE}; the database volume check is skipped."
        return 0
    fi
    case " $HAVE " in
        *" $WANT "*) return 0 ;;
    esac
    print_error "The database of '${SITENAME}' is PostgreSQL ${HAVE} and ${IMAGE} carries ${WANT}."
    print_error "A rebuild would leave the site unable to start. Nothing was changed."
    print_error "Move the database with maintenance_scripts/sysadmin_tools/rebase_site_container.sh."
    exit 1
}

# Carry the agent's identity from a container that predates the _agent volume.
# The credential it paired with lives in /etc/joinery-agent; in a container
# built before the volume existed that is the writable layer, which `docker rm`
# destroys. Copied into the volume while the old container still exists, the
# rebuilt one comes back paired. A site whose volume already exists carries it
# already; one whose container has no such directory has nothing to carry.
# The agent's identity, from the container into VOL (made, empty). On the site
# engine the archive carries the site's own host ids (its block), so it is
# unpacked on the host as it is: a container under the site's id map cannot set
# them (tar's chown of an id outside its map). On Docker the archive carries
# the container's ids, which a container of the site's image writes back.
carry_agent_identity() {  # SITENAME VOL IMAGE
    local mp
    if site_engine_is_podman; then
        mp="$(site_engine volume inspect -f '{{.Mountpoint}}' "$2" 2>/dev/null)"
        [ -n "$mp" ] && [ -d "$mp" ] || return 1
        # pipefail: a copy that dies part way is a failure, not a part carried.
        ( set -o pipefail; site_engine cp "${1}:/etc/joinery-agent" - | tar -x -p --numeric-owner -C "$mp" ) || return 1
        # The volume's root takes the folder's own owner and mode (the engine
        # leaves a volume it did not fill as host root's), and its contents.
        # A folder, never a link a tenant planted in its place (--reference follows one).
        [ -d "$mp/joinery-agent" ] && [ ! -L "$mp/joinery-agent" ] || return 1
        chown --reference="$mp/joinery-agent" "$mp" && chmod --reference="$mp/joinery-agent" "$mp" \
            && find "$mp/joinery-agent" -mindepth 1 -maxdepth 1 -exec mv -t "$mp" {} + && rmdir "$mp/joinery-agent"
    else
        ( set -o pipefail; site_engine cp "${1}:/etc/joinery-agent" - \
            | site_engine run --rm -i -v "${2}:/dst" --entrypoint tar "$3" -x -p -C /dst --strip-components=1 )
    fi
}

seed_agent_volume() {
    local SITENAME="$1"
    local VOL="${SITENAME}_agent" IMAGE
    site_engine volume inspect "$VOL" > /dev/null 2>&1 && return 0
    site_engine cp "${SITENAME}:/etc/joinery-agent" - > /dev/null 2>&1 || return 0
    IMAGE="$(site_engine inspect -f '{{.Config.Image}}' "$SITENAME" 2>/dev/null)"
    site_engine volume create "$VOL" > /dev/null
    if carry_agent_identity "$SITENAME" "$VOL" "$IMAGE"; then
        print_info "Carried the agent's identity into ${VOL}"
    else
        site_engine volume rm "$VOL" > /dev/null 2>&1 || true
        print_warning "Could not carry the agent's identity across; the rebuilt site's agent will ask to be paired again."
    fi
}

# True when the site's code volume already holds a release. Read straight off
# the host filesystem rather than through a throwaway container: this runs
# before the base image has been checked for, and a version file is not worth
# starting a container to read.
#
# Anything unexpected — no volume, no mountpoint, unreadable — answers "no", so
# an unclear result sends the caller to the version comparison rather than
# skipping it.
code_volume_is_populated() {
    local SITENAME="$1"
    local MOUNTPOINT
    MOUNTPOINT=$(site_engine volume inspect -f '{{ .Mountpoint }}' "${SITENAME}_code" 2>/dev/null) || return 1
    [ -n "$MOUNTPOINT" ] && [ -f "${MOUNTPOINT}/VERSION" ]
}

# A site's PHP code lives on its code volumes, which the image fills only when
# they are empty: in-place upgrades (utils/upgrade.php) write there, and a
# rebuild leaves them alone. A container whose code is not on a populated
# volume (a bare-metal site, or a container from before the code volumes) would
# have its running code replaced by whatever the archive root holds, which is
# destructive whenever that archive is older than the database that migrated
# forward alongside the running code.
#
# So a rebuild has to prove it moves the code forward, or refuse. This runs
# before anything stops or removes the container, so refusing costs the site
# nothing.
#
# $1 SITENAME  $2 archive root
assert_rebuild_moves_code_forward() {
    local SITENAME="$1"
    local ARCHIVE_ROOT="$2"
    local DEPLOY_MODE="${3:-docker}"
    local LIVE_VERSION_PATH="/var/www/html/${SITENAME}/public_html/VERSION"
    local ARCHIVE_VERSION_FILE="${ARCHIVE_ROOT}/public_html/VERSION"
    local RUNNING_VERSION=""
    local ACTION="rebuild"

    if [ "$DEPLOY_MODE" = "docker" ]; then
        # Nothing installed under this name yet — there is no code to move backward.
        if ! grep -q "^${SITENAME}$" < <(site_engine ps -a --format '{{.Names}}' 2>/dev/null); then
            return 0
        fi

        # --wipe-data asks for a fresh site outright: the database that makes the
        # running code load-bearing is being deleted in the same breath.
        if [ "$WIPE_DATA" -eq 1 ]; then
            print_info "Skipping the code-version check (--wipe-data: this is a fresh site)"
            return 0
        fi

        # A populated code volume puts the site's code out of a rebuild's reach:
        # Docker seeds a volume from the image only when the volume is empty, so
        # there is nothing here to move backward and no version worth comparing.
        if code_volume_is_populated "$SITENAME"; then
            print_success "${SITENAME}'s code is on a volume — a rebuild cannot replace it"
            return 0
        fi

        print_step "Checking that this rebuild moves ${SITENAME}'s code forward..."

        # docker cp reads a stopped container as well as a running one, which
        # docker exec cannot — and a previous failed run may have left it stopped.
        local TMP_VERSION
        TMP_VERSION=$(mktemp)
        if site_engine cp "${SITENAME}:${LIVE_VERSION_PATH}" "$TMP_VERSION" > /dev/null 2>&1; then
            RUNNING_VERSION=$(tr -d '[:space:]' < "$TMP_VERSION")
        fi
        rm -f "$TMP_VERSION"
    else
        ACTION="install"

        # Bare metal has no volume to put the code out of reach: an install over
        # an existing site rsyncs the archive straight onto the live tree. There
        # is no --delete, so an older archive does not replace that tree, it
        # merges into it — files present in both roll back, files only the newer
        # release shipped stay behind, and VERSION ends up naming the older one.
        # The result is a tree no release ever shipped, describing itself as a
        # version it is not.
        #
        # A site is "there" by the same test the overwrite prompt uses, so the
        # guard and the prompt never disagree about whether one exists.
        if [ ! -d "/var/www/html/${SITENAME}" ] || \
           [ ! -f "/var/www/html/${SITENAME}/config/Globalvars_site.php" ]; then
            return 0
        fi

        print_step "Checking that this install moves ${SITENAME}'s code forward..."

        if [ -r "$LIVE_VERSION_PATH" ]; then
            RUNNING_VERSION=$(tr -d '[:space:]' < "$LIVE_VERSION_PATH")
        fi
    fi

    local ARCHIVE_VERSION=""
    if [ -r "$ARCHIVE_VERSION_FILE" ]; then
        ARCHIVE_VERSION=$(tr -d '[:space:]' < "$ARCHIVE_VERSION_FILE")
    fi

    # sort -V, never string comparison: 0.8.24 against 0.8.221 is exactly the
    # pair string comparison gets backwards, and it is the pair in the field.
    local VERDICT="forward"
    if [ -z "$RUNNING_VERSION" ] || [ -z "$ARCHIVE_VERSION" ]; then
        VERDICT="unknown"
    elif [ "$RUNNING_VERSION" != "$ARCHIVE_VERSION" ] && \
         [ "$(printf '%s\n%s\n' "$ARCHIVE_VERSION" "$RUNNING_VERSION" | sort -V | head -n1)" = "$ARCHIVE_VERSION" ]; then
        VERDICT="backward"
    fi

    if [ "$VERDICT" = "forward" ]; then
        print_success "Archive ${ARCHIVE_VERSION} is not older than the running ${RUNNING_VERSION}"
        return 0
    fi

    # An archive that cannot say what it is, is the same signal as an older one
    # with less information — so unknown refuses too.
    if [ "$VERDICT" = "unknown" ]; then
        print_warning "Cannot tell whether this ${ACTION} moves ${SITENAME}'s code forward"
    else
        print_warning "This ${ACTION} would move ${SITENAME}'s code BACKWARD"
    fi
    if [ "$DEPLOY_MODE" = "docker" ]; then
        print_warning "  running in the container:  ${RUNNING_VERSION:-unreadable at $LIVE_VERSION_PATH}"
    else
        print_warning "  installed on this server:  ${RUNNING_VERSION:-unreadable at $LIVE_VERSION_PATH}"
    fi
    print_warning "  in this archive:           ${ARCHIVE_VERSION:-unreadable at $ARCHIVE_VERSION_FILE}"
    print_warning "  archive root:              ${ARCHIVE_ROOT}"

    if [ "$ALLOW_DOWNGRADE" -eq 1 ]; then
        print_warning "Proceeding anyway (--allow-downgrade)"
        print_warning "  ${SITENAME}'s code will be replaced with the archive copy named above."
        print_warning "  Its database is not rolled back and stays where it is."
        return 0
    fi

    print_error "Refusing to ${ACTION} ${SITENAME}."
    if [ "$DEPLOY_MODE" = "docker" ]; then
        print_error "The site's code lives in the container, so a rebuild replaces it with the"
        print_error "archive copy — against a database that has already migrated forward."
    else
        print_error "The archive is copied onto the live tree without deleting anything, so an"
        print_error "older one leaves a mix: shared files rolled back, newer-release files left"
        print_error "behind, VERSION naming the older release — against a database that has"
        print_error "already migrated forward. To move a bare-metal site forward in place, run"
        print_error "its own utils/upgrade.php instead of reinstalling over it."
    fi
    print_error "Publish a current release, extract it, and run that copy's install.sh."
    print_error "To ${ACTION} from this archive regardless: re-run with --allow-downgrade"
    exit 1
}

#------------------------------------------------------------------------------
# Site creation: Docker mode
#------------------------------------------------------------------------------

# Would a site of this name displace the proxy's default site? Apache loads
# sites-enabled in byte order, and the first site on a port answers every name
# no site claims, so a site named 0, 0-x or 000-a would become that site; one
# named 000-joinery-no-site would overwrite it (proxy_default_site.sh,
# specs/multi_tenant_docker_hosts.md WP8).
site_displaces_default_site() {
    [ "${1}.conf" = 000-joinery-no-site.conf ] \
        || [ "$(printf '%s\n' "${1}.conf" 000-joinery-no-site.conf | LC_ALL=C sort | head -1)" != 000-joinery-no-site.conf ]
}

do_site_docker() {
    local SITENAME="$1"
    local DOMAIN_NAME="${2:-localhost}"
    local PORT="${3:-8080}"
    local ACTIVATE_THEME="${4:-}"
    local NO_SSL="${5:-false}"
    local DB_PORT=$((PORT + 1000))

    if [ -f /etc/apache2/sites-available/000-joinery-no-site.conf ] && site_displaces_default_site "$SITENAME"; then
        print_error "A site named ${SITENAME} would take the place of this host's default site and answer every name no site here claims. Choose a name that sorts after 000-joinery-no-site: most do, but 0, 00-a and 000-a do not. Nothing was changed."
        exit 1
    fi

    # Auto-detect server IP if domain is localhost
    if [ "$DOMAIN_NAME" = "localhost" ]; then
        SERVER_IP=$(hostname -I | awk '{print $1}')
        if [ -n "$SERVER_IP" ]; then
            DOMAIN_NAME="$SERVER_IP"
            print_info "Auto-detected server IP: $DOMAIN_NAME"
        fi
    fi

    # Archive root: parent of maintenance_scripts, which is parent of install_tools.
    ARCHIVE_ROOT="$(dirname "$(dirname "$SCRIPT_DIR")")"

    # Before anything stops or removes the container, refuse a rebuild that
    # cannot prove it moves this site's code forward. A refusal here leaves the
    # site running exactly as it was.
    assert_rebuild_moves_code_forward "$SITENAME" "$ARCHIVE_ROOT" docker

    # How the container is run is recorded once, on this host, and every
    # rebuild reads it, so a rebuild keeps the site's limits. A container made
    # before the record existed has it read from Docker now, while it still
    # exists; nothing reads Docker's record of it again.
    . "$SCRIPT_DIR/_site_run_spec.sh"
    # A site its host holds quiet keeps its own state in its container, so it
    # is never rebuilt (specs/site_container_engine.md D9).
    if run_spec_quiet_refusal "$SITENAME"; then
        print_error "${SITENAME} is quiet on this host and is not rebuilt. Nothing was changed."
        exit 1
    fi
    if ! run_spec_exists "$SITENAME" && site_engine inspect "$SITENAME" > /dev/null 2>&1; then
        run_spec_adopt "$SITENAME" || { print_error "Could not record how ${SITENAME}'s container is run; nothing was changed"; exit 1; }
        print_info "Recorded ${SITENAME}'s run spec from its container: $(run_spec_path "$SITENAME")"
    fi
    # A limit given on the command line wins; one not given is the spec's, and
    # a new site (no spec) gets the default process ceiling.
    local SPEC_FOREIGN="" SPEC_OUTBOUND=""
    if run_spec_exists "$SITENAME"; then
        site_engine inspect "$SITENAME" > /dev/null 2>&1 \
            || print_info "${SITENAME} has a run spec but no container; its limits apply: $(run_spec_path "$SITENAME")"
        [ "$CONTAINER_MEMORY_GIVEN" -eq 1 ] || CONTAINER_MEMORY="$(run_spec_get "$SITENAME" memory)"
        [ "$CONTAINER_CPUS_GIVEN" -eq 1 ] || CONTAINER_CPUS="$(run_spec_get "$SITENAME" cpus)"
        [ "$CONTAINER_PIDS_GIVEN" -eq 1 ] || CONTAINER_PIDS="$(run_spec_get "$SITENAME" pids_limit)"
        [ "$CONTAINER_DISK_GIVEN" -eq 1 ] || CONTAINER_DISK="$(run_spec_get "$SITENAME" disk)"
        SPEC_FOREIGN="$(run_spec_foreign_lines "$SITENAME")"
        SPEC_OUTBOUND="$(run_spec_outbound_lines "$SITENAME")"
    elif [ "$CONTAINER_PIDS_GIVEN" -eq 0 ]; then
        CONTAINER_PIDS="$CONTAINER_PIDS_DEFAULT"
    fi
    # Every value is checked here, before anything is stopped: a limit Docker
    # would refuse later would leave the site removed and not rebuilt.
    local MEMORY_IN="$CONTAINER_MEMORY" CPUS_IN="$CONTAINER_CPUS" PIDS_IN="$CONTAINER_PIDS" EMPTY_FLAG=""
    [ "$CONTAINER_MEMORY_GIVEN" -eq 1 ] && [ -z "$MEMORY_IN" ] && EMPTY_FLAG="--memory"
    [ "$CONTAINER_CPUS_GIVEN" -eq 1 ] && [ -z "$CPUS_IN" ] && EMPTY_FLAG="--cpus"
    [ "$CONTAINER_PIDS_GIVEN" -eq 1 ] && [ -z "$PIDS_IN" ] && EMPTY_FLAG="--pids-limit"
    if [ -n "$EMPTY_FLAG" ]; then
        print_error "${EMPTY_FLAG} was given with no value. Give one, or none to lift the limit. Nothing was changed"
        exit 1
    fi
    # A bad value is named where it came from: the option, or the run spec when
    # no option was given.
    refuse_limit() {  # GIVEN OPTION KEY VALUE WHAT
        if [ "$1" -eq 1 ]; then
            print_error "--$2=$4 is $5. Nothing was changed"
        else
            print_error "${SITENAME}'s run spec has $3=$4, which is $5. Run again with --$2 set to one that is not, or --$2=none. Nothing was changed"
        fi
        exit 1
    }
    CONTAINER_MEMORY="$(run_spec_norm_memory "$MEMORY_IN")" \
        || refuse_limit "$CONTAINER_MEMORY_GIVEN" memory memory "$MEMORY_IN" "not a memory size Docker takes (512m, 1G, 1.5g; at least 6m; none for no limit)"
    CONTAINER_CPUS="$(run_spec_norm_cpus "$CPUS_IN")" \
        || refuse_limit "$CONTAINER_CPUS_GIVEN" cpus cpus "$CPUS_IN" "not a CPU ceiling Docker takes (1.0, 0.5; at least 0.01; none for no ceiling)"
    if ! run_spec_cpus_fit "$CONTAINER_CPUS"; then
        run_spec_host_cpus > /dev/null \
            || { print_error "Docker did not say how many CPUs this host has, so the CPU ceiling ${CONTAINER_CPUS} cannot be checked. Nothing was changed"; exit 1; }
        refuse_limit "$CONTAINER_CPUS_GIVEN" cpus cpus "$CONTAINER_CPUS" "more than this host has (CPUs: $(run_spec_host_cpus)), and Docker refuses that"
    fi
    CONTAINER_PIDS="$(run_spec_norm_pids "$PIDS_IN")" \
        || refuse_limit "$CONTAINER_PIDS_GIVEN" pids-limit pids_limit "$PIDS_IN" "not a number of processes (512; none for no ceiling)"
    if [ "$CONTAINER_PIDS_GIVEN" -eq 1 ] && [ -n "$CONTAINER_PIDS" ] && [ "$CONTAINER_PIDS" -lt "$CONTAINER_PIDS_FLOOR" ]; then
        refuse_limit 1 pids-limit pids_limit "$CONTAINER_PIDS" "below ${CONTAINER_PIDS_FLOOR}: an idle site already runs 54 to 75 processes and threads, so it would not start"
    fi
    [ "$CONTAINER_DISK_GIVEN" -eq 1 ] && [ -z "$CONTAINER_DISK" ] \
        && { print_error "--disk was given with no value. Give one, or none to lift the allowance. Nothing was changed"; exit 1; }
    local DISK_IN="$CONTAINER_DISK"
    CONTAINER_DISK="$(run_spec_norm_disk "$DISK_IN")" \
        || refuse_limit "$CONTAINER_DISK_GIVEN" disk disk "$DISK_IN" "not a disk size (4G, 500M; at least 100M; none for no allowance)"
    # A disk allowance is an XFS project on the data root, and holds only
    # where root in the container is not root on the host. Where it would not
    # hold, it is refused rather than ignored.
    if [ -n "$CONTAINER_DISK" ] && ! bash "$SCRIPT_DIR/docker_disk_pool.sh" can-cap >/dev/null 2>&1; then
        refuse_limit "$CONTAINER_DISK_GIVEN" disk disk "$CONTAINER_DISK" "an allowance this host cannot hold: $(bash "$SCRIPT_DIR/docker_disk_pool.sh" can-cap 2>&1 | sed 's/^docker_disk_pool: //') (install.sh docker --multi-tenant makes a host that can, on a new host)"
    fi
    # A site never runs unrestricted on a host that restricts its sites: on a
    # host whose Docker remaps user ids, the host's restrictions must be there
    # (specs/host_restrictions.md D7). Asked here, before an image, a network
    # or a run spec is made, so a refused site leaves nothing behind.
    run_spec_restrictions_present || { print_error "Nothing was changed."; exit 1; }
    # The site's own outbound figures (outbound_limits.sh, WP5): the spec's,
    # with each one given on the command line in its place; default removes it.
    # Figures given say who set them: outbound_set_by=plane with
    # --outbound-set-by=plane, none without; a rebuild giving none keeps it.
    local OB_FLAG OB_KEY OB_VAL
    if [ "${#OUTBOUND_FIGURE_ARGS[@]}" -gt 0 ]; then
        SPEC_OUTBOUND="$(grep -v '^outbound_set_by=' <<< "$SPEC_OUTBOUND" || true)"
    fi
    for OB_FLAG in "${OUTBOUND_FIGURE_ARGS[@]+"${OUTBOUND_FIGURE_ARGS[@]}"}"; do
        if [ "$OB_FLAG" = "--by=plane" ]; then OB_FLAG="--set-by=plane"; fi
        OB_KEY="${OB_FLAG%%=*}"; OB_KEY="outbound_${OB_KEY#--}"; OB_KEY="${OB_KEY//-/_}"; OB_VAL="${OB_FLAG#*=}"
        SPEC_OUTBOUND="$(grep -v "^${OB_KEY}=" <<< "$SPEC_OUTBOUND" || true)"
        if [ "$OB_VAL" != default ]; then
            if [ -n "$SPEC_OUTBOUND" ]; then SPEC_OUTBOUND="${SPEC_OUTBOUND}"$'\n'"${OB_KEY}=${OB_VAL}"; else SPEC_OUTBOUND="${OB_KEY}=${OB_VAL}"; fi
        fi
    done
    # (end of the limits check)

    # The site's own network (specs/node_outbound_and_transfer.md WP2): the
    # one its spec records, or a new one, created now, so a host that cannot
    # give one refuses here, with the site still running as it was.
    local NET_LINES
    NET_LINES="$(run_spec_network_lines "$SITENAME")" \
        || { print_error "Could not give ${SITENAME} a network of its own; nothing was changed"; exit 1; }
    # On the site engine, the site's own block of ids (specs/site_container_engine.md
    # D4): the one its spec records, or the lowest free one, claimed now.
    local IDBLOCK_LINE=""
    if site_engine_is_podman; then
        IDBLOCK_LINE="$(run_spec_idblock_line "$SITENAME")" \
            || { print_error "Could not give ${SITENAME} a block of ids of its own; nothing was changed"; exit 1; }
    fi

    # A site recreate_site.sh is replacing is its: the two would remove and run
    # each other's containers. Its lock is taken and held for this run
    # (descriptor 5, closed for every container started below: a container's
    # monitor would inherit it and hold it for good), and a mark under an
    # hour old refuses too.
    local RLOCK="/run/joinery/recreate.${SITENAME}.lock" RMARK="/etc/joinery/sites/${SITENAME}/replacing"
    mkdir -p /run/joinery && chmod 755 /run/joinery
    exec 5>>"$RLOCK" || { print_error "The lock ${RLOCK} could not be opened. Nothing was changed."; exit 1; }
    if ! flock -n 5; then
        print_error "${SITENAME}'s container is being replaced (recreate_site.sh holds ${RLOCK}). Nothing was changed."
        exit 1
    fi
    if [ -f "$RMARK" ] && [ -n "$(find "$RMARK" -mmin -60 2> /dev/null)" ]; then
        print_error "${SITENAME}'s container is being replaced (${RMARK}). Nothing was changed."
        exit 1
    fi

    # Preflight: if a container with this SITENAME is already running, stop it
    # BEFORE the port check. Otherwise is_port_in_use sees the target's own
    # docker-proxy listener and treats $PORT as "taken by something else,"
    # causing install.sh to auto-pick a stray alternate port (breaks the
    # domain→port mapping on rebuild). The container-exists block below still
    # runs and does the actual `docker rm` (and --wipe-data if requested).
    STOPPED_FOR_PORT_CHECK=""
    if grep -q "^${SITENAME}$" < <(site_engine ps --format '{{.Names}}' 2>/dev/null); then
        print_info "Existing container '${SITENAME}' is running — stopping it before port check"
        site_agent_hold_or_say "$SITENAME" 30
        site_engine stop "$SITENAME" > /dev/null 2>&1 || true
        # Until the container is removed below, any way out of this run (an
        # answered n, a refusal) starts it again: the site is left as found.
        STOPPED_FOR_PORT_CHECK="$SITENAME"
        trap restart_site_stopped_for_port_check EXIT
    fi

    # Port conflict detection
    print_step "Checking port availability..."

    PORT_CONFLICT=0
    SUGGESTED_PORT=""

    if is_port_in_use $PORT; then
        print_warning "Port $PORT is already in use"
        PORT_CONFLICT=1
    fi

    if is_port_in_use $DB_PORT; then
        print_warning "Database port $DB_PORT is already in use"
        PORT_CONFLICT=1
    fi

    # A port the management node named is the one it records: a host agent's
    # install (a new site, or a dormant copy) is refused rather than moved to
    # a port nothing else knows about.
    if [ $PORT_CONFLICT -eq 1 ] && { [ "$NEW_SITE_ONLY" = true ] || [ "$DORMANT_CONTAINER" = true ]; }; then
        print_error "Port $PORT (or its database port $DB_PORT) is already in use on this host. The management node named it; nothing was changed."
        exit 1
    fi

    if [ $PORT_CONFLICT -eq 1 ]; then
        list_docker_containers

        SUGGESTED_PORT=$(find_available_port 8080)

        if [ -n "$SUGGESTED_PORT" ]; then
            if [ "$ASSUME_YES" -eq 1 ]; then
                print_info "Auto-accepting suggested port $SUGGESTED_PORT (-y flag)"
                PORT=$SUGGESTED_PORT
                DB_PORT=$((PORT + 1000))
                print_success "Using port $PORT (database: $DB_PORT)"
            else
                echo ""
                echo -e "Suggested available port: ${GREEN}$SUGGESTED_PORT${NC} (database: $((SUGGESTED_PORT + 1000)))"
                echo ""
                read -p "Would you like to use port $SUGGESTED_PORT instead? [Y/n] " -n 1 -r || true
                echo ""

                if [[ ! $REPLY =~ ^[Nn]$ ]]; then
                    PORT=$SUGGESTED_PORT
                    DB_PORT=$((PORT + 1000))
                    print_success "Using port $PORT (database: $DB_PORT)"
                else
                    print_error "Cannot continue with port conflict. Please specify a different port."
                    exit 1
                fi
            fi
        else
            print_error "Could not find an available port in range 8080-8180"
            exit 1
        fi
    else
        print_success "Ports $PORT and $DB_PORT are available"
    fi

    # Require joinery-base image (all site images build FROM it). A host that
    # has never built it — e.g. a freshly provisioned customer-cloud VPS —
    # gets it built here automatically; Dockerfile.base ships alongside this
    # script in every release archive.
    print_step "Checking for joinery-base:${BASE_IMAGE_VERSION}..."
    if ! site_engine image inspect "joinery-base:${BASE_IMAGE_VERSION}" > /dev/null 2>&1; then
        print_warning "joinery-base:${BASE_IMAGE_VERSION} not found — building it now (one-time per host, 5-10 minutes)."
        do_build_base
    fi
    print_success "joinery-base:${BASE_IMAGE_VERSION} found"

    # Drift detection: warn (do not fail) if the current install.sh
    # do_server_setup differs from the hash baked into the base image. A
    # mismatch means someone edited install.sh without bumping
    # BASE_IMAGE_VERSION and rebuilding the base.
    CURRENT_HASH=$(compute_install_sh_hash)
    BASE_HASH=$(site_engine image inspect "joinery-base:${BASE_IMAGE_VERSION}" \
        --format '{{ index .Config.Labels "joinery.install_sh_hash" }}' 2>/dev/null)
    if [ -n "$BASE_HASH" ] && [ "$BASE_HASH" != "unknown" ] && [ "$CURRENT_HASH" != "$BASE_HASH" ]; then
        print_warning "install.sh do_server_setup has changed since joinery-base was built"
        print_warning "  base image hash:  ${BASE_HASH}"
        print_warning "  current hash:     ${CURRENT_HASH}"
        print_warning "  If system packages or PHP extensions changed, bump BASE_IMAGE_VERSION"
        print_warning "  and rebuild:  ./install.sh build-base"
    fi

    # Verify archive structure
    print_step "Verifying archive structure..."

    if [ ! -d "$ARCHIVE_ROOT/public_html" ]; then
        print_error "Cannot find public_html directory in $ARCHIVE_ROOT"
        print_error "Make sure you've extracted the joinery archive correctly"
        exit 1
    fi

    if [ ! -d "$ARCHIVE_ROOT/config" ]; then
        print_error "Cannot find config directory in $ARCHIVE_ROOT"
        exit 1
    fi

    if [ ! -f "$SCRIPT_DIR/Dockerfile.template" ]; then
        print_error "Cannot find Dockerfile.template in $SCRIPT_DIR"
        exit 1
    fi

    print_success "Archive structure verified"

    # A kept database volume must be one this image's PostgreSQL can open.
    if [ "$WIPE_DATA" -ne 1 ]; then
        refuse_database_major_mismatch "$SITENAME" "joinery-base:${BASE_IMAGE_VERSION}"
    fi

    # Download themes and plugins to the archive while a site that is here is
    # still whole: one that is refused ends the install, and the site is left as
    # it was. A site built from its release tree alone fetches nothing.
    if [ "${RELEASE_TREE_ONLY:-false}" != true ] && { [ -n "$THEMES" ] || [ -n "$UPGRADE_SERVER" ]; }; then
        download_themes_and_plugins "$ARCHIVE_ROOT/public_html" "$THEMES"
    fi

    # Check for existing container
    print_step "Checking for existing container named '$SITENAME'..."

    if grep -q "^${SITENAME}$" < <(site_engine ps -a --format '{{.Names}}'); then
        print_warning "A container named '$SITENAME' already exists"

        if [ "$ASSUME_YES" -eq 1 ]; then
            if [ "$WIPE_DATA" -eq 1 ]; then
                # Full wipe: remove container AND all data volumes (fresh install)
                print_warning "Auto-removing existing container AND data volumes (-y --wipe-data)"
                site_engine stop "$SITENAME" 2>/dev/null || true
                site_engine rm "$SITENAME" 2>/dev/null || true
                STOPPED_FOR_PORT_CHECK=""; trap - EXIT
                remove_site_volumes "$SITENAME"
                print_success "Existing container and volumes removed"
            else
                # Safe rebuild: remove only the container; volumes survive and reattach
                print_info "Auto-removing existing container (-y flag); data volumes preserved"
                print_info "Add --wipe-data to also delete volumes (irreversible)"
                seed_agent_volume "$SITENAME"
                site_engine stop "$SITENAME" 2>/dev/null || true
                site_engine rm "$SITENAME" 2>/dev/null || true
                STOPPED_FOR_PORT_CHECK=""; trap - EXIT
                print_success "Existing container removed (volumes intact)"
            fi
        else
            # Deleting the data volumes is what --wipe-data asks for, and asking
            # interactively does not make it any less irreversible. Answering yes
            # to a rebuild prompt is not consent to lose the database, so the
            # prompt only ever offers what the flags allow.
            echo ""
            if [ "$WIPE_DATA" -eq 1 ]; then
                print_warning "--wipe-data will DELETE this site's database, uploads, storage,"
                print_warning "config (including its secret_box_key) and backups. Irreversible."
                read -p "Remove the container AND every data volume? [y/N] " -n 1 -r || true
                echo ""
                if [[ ! $REPLY =~ ^[Yy]$ ]]; then
                    print_error "Aborted. Nothing was removed."
                    exit 1
                fi
                print_info "Stopping and removing existing container and volumes..."
                site_engine stop "$SITENAME" 2>/dev/null || true
                site_engine rm "$SITENAME" 2>/dev/null || true
                STOPPED_FOR_PORT_CHECK=""; trap - EXIT
                remove_site_volumes "$SITENAME"
                print_success "Existing container and volumes removed"
            else
                print_info "The container will be removed and rebuilt. Data volumes are kept:"
                print_info "the database, uploads, storage, config and backups all survive."
                read -p "Remove and rebuild it? [y/N] " -n 1 -r || true
                echo ""
                if [[ ! $REPLY =~ ^[Yy]$ ]]; then
                    print_error "Aborted. Nothing was removed."
                    exit 1
                fi
                print_info "Stopping and removing existing container..."
                seed_agent_volume "$SITENAME"
                site_engine stop "$SITENAME" 2>/dev/null || true
                site_engine rm "$SITENAME" 2>/dev/null || true
                STOPPED_FOR_PORT_CHECK=""; trap - EXIT
                print_success "Existing container removed (volumes intact)"
            fi
        fi
    else
        print_success "No existing container found"
    fi

    # Warn about orphaned build dirs from previous interrupted installs
    ORPHANED_BUILDS=$(find ~ -maxdepth 1 -type d -name 'joinery-docker-build-*' ! -name "joinery-docker-build-${SITENAME}" 2>/dev/null)
    if [ -n "$ORPHANED_BUILDS" ]; then
        print_warning "Orphaned build directories found from previous installs:"
        echo "$ORPHANED_BUILDS" | while read -r d; do echo "  $d ($(du -sh "$d" 2>/dev/null | cut -f1))"; done
        if [ "$ASSUME_YES" -eq 1 ]; then
            echo "$ORPHANED_BUILDS" | xargs rm -rf
            print_success "Orphaned build directories removed"
        else
            read -p "Remove them now? [y/N] " -n 1 -r || true; echo ""
            if [[ $REPLY =~ ^[Yy]$ ]]; then
                echo "$ORPHANED_BUILDS" | xargs rm -rf
                print_success "Orphaned build directories removed"
            fi
        fi
    fi

    # Prepare build context
    print_step "Preparing build context..."

    BUILD_DIR=~/joinery-docker-build-${SITENAME}

    if [ -d "$BUILD_DIR" ]; then
        print_info "Cleaning up existing build directory..."
        rm -rf "${BUILD_DIR:?}"
    fi

    mkdir -p "$BUILD_DIR/$SITENAME"

    print_info "Copying public_html..."
    cp -r "$ARCHIVE_ROOT/public_html" "$BUILD_DIR/$SITENAME/"
    # The Dockerfile copies the whole staged site directory, so the manifest
    # placed here lands at the container's site root beside public_html.
    deploy_release_manifest "$ARCHIVE_ROOT" "$BUILD_DIR/$SITENAME"

    # Overlay fresh core files from the upgrade server so the image always ships
    # with current code, not whatever was in the local archive. Not over a tree
    # that is the site's release by its signature: that tree is the site.
    if [ "${RELEASE_TREE_ONLY:-false}" != true ]; then
        download_core_archive "$BUILD_DIR/$SITENAME/public_html"
    fi

    print_info "Setting up config directory..."
    mkdir -p "$BUILD_DIR/$SITENAME/config"
    # Only the template travels into the image, never the directory wholesale.
    #
    # A release archive's config/ holds exactly one file, so copying it all
    # looked harmless. A LIVE site's config/ is a different thing: it holds
    # Globalvars_site.php — database password and secret_box_key — beside
    # whatever the deployment keeps next to it, which on a management node is
    # the agent signing key, the provisioning and relay keys, and the DNS
    # token. `install.sh site` run from a site directory rather than an
    # extracted archive baked all of that into an image layer.
    #
    # It breaks the install too: a Globalvars_site.php in the image means the
    # container's start-up test for one finds it, skips _site_init.sh, and
    # the new site comes up with no database and someone else's keys. So
    # nothing is lost by narrowing this — a config/ with more in it than the
    # template has never produced a working site.
    if [ -f "$ARCHIVE_ROOT/config/default_Globalvars_site.php" ]; then
        cp "$ARCHIVE_ROOT/config/default_Globalvars_site.php" "$BUILD_DIR/$SITENAME/config/"
    fi

    local SKIPPED_CONFIG
    SKIPPED_CONFIG=$(find "$ARCHIVE_ROOT/config" -maxdepth 1 -type f \
        ! -name 'default_Globalvars_site.php' -printf '%f ' 2>/dev/null)
    if [ -n "$SKIPPED_CONFIG" ]; then
        print_warning "Live configuration found beside this archive — not copying it into the image:"
        print_warning "  ${SKIPPED_CONFIG}"
        print_warning "  ${ARCHIVE_ROOT} looks like a running site rather than an extracted release."
        print_warning "  The new site generates its own config and keys at first start."
    fi

    print_info "Copying maintenance_scripts..."
    mkdir -p "$BUILD_DIR/maintenance_scripts"
    cp -r "$(dirname "$SCRIPT_DIR")"/* "$BUILD_DIR/maintenance_scripts/"

    print_info "Setting up Dockerfile..."
    cp "$SCRIPT_DIR/Dockerfile.template" "$BUILD_DIR/Dockerfile"

    # config/ is an allowlist, not a denylist: the only file that belongs in a
    # site image is the template. Anything else under config/ is this
    # deployment's live secrets, and a denylist would have to guess their names.
    # Belt and braces over the copy above — it also covers a build directory
    # left behind by an earlier run.
    cat > "$BUILD_DIR/.dockerignore" << 'EOF'
.git
*.log
*/backups/*
*/storage/*
*/config/*
!*/config/default_Globalvars_site.php
EOF

    print_success "Build context prepared at $BUILD_DIR"

    # Build Docker image
    print_step "Building Docker image (this may take 5-10 minutes)..."

    cd "$BUILD_DIR"

    # BASE_IMAGE_VERSION is consumed by Dockerfile.template's `ARG` before FROM.
    if build_site_image "$SITENAME" "$DOMAIN_NAME" . "joinery-$SITENAME"; then
        print_success "Docker image built successfully"
    else
        print_error "Docker image build failed"
        exit 1
    fi

    # Run container
    print_step "Starting container..."

    # The host's Apache proxy is the way in to a site with a domain: it ends
    # HTTPS, and the host's fail2ban reads its log. It reaches the container on
    # 127.0.0.1, so the port is published there and nowhere else; on every
    # interface it would be a plain-HTTP way in from the internet around both
    # (Docker's published ports bypass ufw). A site with no domain gets no
    # proxy, so its port is its only way in and answers on every interface.
    local WEB_PUBLISH=""
    if should_setup_ssl "$DOMAIN_NAME" "$NO_SSL"; then
        WEB_PUBLISH="127.0.0.1:"
    else
        print_info "No domain, so no proxy fronts this site: port $PORT answers on every interface."
    fi

    # --memory bounds the container, and it is also the only way the container
    # can learn what share of a shared host is its own: with a limit set, the
    # cgroup reports it and tune_postgres_memory.sh sizes PostgreSQL from that
    # at every start. Unset means unlimited (Docker's default), and then that
    # sizing is skipped rather than computed from the host's RAM. The run spec
    # pins swap to the same figure (run_spec_args).
    if [ -n "$CONTAINER_MEMORY" ]; then
        print_info "Container memory budget: ${CONTAINER_MEMORY}"
    fi
    [ -z "$CONTAINER_CPUS" ] || print_info "Container CPU ceiling: ${CONTAINER_CPUS} cores"
    [ -z "$CONTAINER_PIDS" ] || print_info "Container process ceiling: ${CONTAINER_PIDS}"

    # The container is run from its spec and only from it: the same arguments
    # every later rebuild, rebase or move reads back.
    # What install.sh does not own (another published port, a volume at a
    # destination of its own) is the site's, and the rebuild keeps it.
    local RENDERED OLD_LINE
    RENDERED="$(run_spec_render "$SITENAME" "${WEB_PUBLISH%:}" "$PORT" "$DB_PORT" "$CONTAINER_MEMORY" "$CONTAINER_CPUS" "$CONTAINER_PIDS")"$'\n'"$NET_LINES"${IDBLOCK_LINE:+$'\n'"$IDBLOCK_LINE"}
    print_info "Network: $(sed -n 's/^network=//p' <<< "$NET_LINES") ($(sed -n 's/^subnet6\?=\(..*\)$/\1/p' <<< "$NET_LINES" | paste -sd ' '))"
    if [ -n "$SPEC_FOREIGN" ]; then
        printf '%s\n' "$SPEC_FOREIGN" | while IFS= read -r l; do print_info "Kept from the run spec: ${l}"; done
    fi
    # Anything else the old spec published or mounted is replaced by what
    # install.sh writes; say so, line by line.
    if run_spec_exists "$SITENAME"; then
        while IFS= read -r OLD_LINE; do
            case "$OLD_LINE" in publish=*|volume=*) ;; *) continue ;; esac
            grep -qxF -- "$OLD_LINE" < <(printf '%s\n' "$RENDERED" "$SPEC_FOREIGN") \
                || print_warning "Not kept from the run spec: ${OLD_LINE}"
        done < "$(run_spec_path "$SITENAME")"
    fi
    [ -z "$SPEC_OUTBOUND" ] || print_info "Outbound figures of its own: $(printf '%s' "$SPEC_OUTBOUND" | sed 's/^outbound_//' | paste -sd ' ')"
    { printf '%s\n' "$RENDERED"; [ -z "$CONTAINER_DISK" ] || printf 'disk=%s\n' "$CONTAINER_DISK"; [ -z "$SPEC_FOREIGN" ] || printf '%s\n' "$SPEC_FOREIGN"; [ -z "$SPEC_OUTBOUND" ] || printf '%s\n' "$SPEC_OUTBOUND"; } \
        | run_spec_write "$SITENAME" \
        || { print_error "Could not write ${SITENAME}'s run spec"; exit 1; }
    run_spec_idblock_claim_clear "$SITENAME"
    local RUN_ARGS=()
    mapfile -d '' RUN_ARGS < <(run_spec_args "$SITENAME")
    [ "${#RUN_ARGS[@]}" -gt 0 ] || { print_error "${SITENAME}'s run spec gave no arguments"; exit 1; }

    # What the container's first boot reads reaches it as a file: written here,
    # put into the container once it is made and before it starts, read and
    # deleted there by _site_init.sh. Never --build-arg, which would bake it
    # into the image; never -e, which every account on this box reads through
    # ps; and never --env-file, which makes it the container's environment for
    # as long as the container lives: every exec carries it, the engine's own
    # record of the container holds it, and a rebuild reads it back and hands
    # it to the next container.
    local INPUTS_STAGE
    INPUTS_STAGE="$(mktemp -d /tmp/joinery-inputs-XXXXXX)" || { print_error "Could not make a folder for the first boot's inputs"; exit 1; }
    FIRST_BOOT_STAGE="$INPUTS_STAGE"
    # A new site's exit trap already drops it; any other run gets one here.
    [ -n "$(trap -p EXIT)" ] || trap first_boot_stage_drop EXIT
    local INPUTS_FILE="$INPUTS_STAGE/etc/joinery/first_boot_inputs"
    ( umask 077; mkdir -p "$INPUTS_STAGE/etc/joinery" && : > "$INPUTS_FILE" ) \
        || { print_error "Could not write the first boot's inputs"; exit 1; }
    chmod 600 "$INPUTS_FILE"
    chmod 755 "$INPUTS_STAGE/etc/joinery"   # as it is to be in the container; the stage above it stays 700
    # Everything _site_init.sh reads from the environment has to cross here:
    # on Docker it runs inside the container on first boot, so a host-side
    # export never reaches it.
    # One list, so a new _site_init.sh input is added here once and cannot be
    # forgotten on the Docker path (JOINERY_INSTALL_BUNDLE once was).
    local env_name
    for env_name in "${SITE_INIT_ENV_INPUTS[@]}"; do
        if [ -n "${!env_name:-}" ]; then
            printf '%s=%s\n' "$env_name" "${!env_name}" >> "$INPUTS_FILE"
        fi
    done
    if [ -n "${UPGRADE_SERVER:-}" ]; then
        printf 'UPGRADE_SERVER=%s\n' "$UPGRADE_SERVER" >> "$INPUTS_FILE"
    fi

    # Made, given its first boot's inputs, and only then started.
    local LOOK_SECRET=""
    if ! site_engine create "${RUN_ARGS[@]}" "joinery-$SITENAME" > /dev/null 5>&-; then
        first_boot_stage_drop
        if [ -n "${JOINERY_DORMANT_COPY_OF:-}" ]; then
            # All of it is this install's (its run spec, volumes and image),
            # and left it would hold the name with nothing that can discard it
            # (reviewer2 WP5 R2c).
            bash "$SCRIPT_DIR/../sysadmin_tools/remove_account.sh" "$SITENAME" -y > /dev/null 2>&1 \
                || print_warning "What the copy left could not all be removed; remove_account.sh ${SITENAME} says what is left"
            print_error "Failed to create the copy's container, and what it made was removed."
        else
            print_error "Failed to create container"
        fi
        exit 1
    fi
    # Its owner and mode travel in the archive: root's, and nobody else's to read.
    # The archive names /etc/joinery and the file, and nothing above them. The
    # folder has to be in it: one the engine makes by itself belongs to the
    # host's root, which on a host that maps container ids is nobody inside,
    # and the container's root then cannot delete the file (a first boot
    # stopped there on a Docker host, 2026-12-13). etc is not in it: the
    # archive would set the container's /etc to the stage's 700.
    if ! ( set -o pipefail; tar -C "$INPUTS_STAGE" --owner=0 --group=0 --numeric-owner --no-recursion -cf - etc/joinery etc/joinery/first_boot_inputs \
            | site_engine cp - "$SITENAME:/" ); then
        # A container started without them would install a site that ignores
        # what its owner chose (the admin password among it) and say nothing.
        first_boot_stage_drop
        site_engine rm -f "$SITENAME" > /dev/null 2>&1
        if [ -n "${JOINERY_DORMANT_COPY_OF:-}" ]; then
            bash "$SCRIPT_DIR/../sysadmin_tools/remove_account.sh" "$SITENAME" -y > /dev/null 2>&1 \
                || print_warning "What the copy left could not all be removed; remove_account.sh ${SITENAME} says what is left"
        fi
        print_error "Could not give the container its first boot's inputs; it was removed without starting."
        exit 1
    fi
    first_boot_stage_drop
    if [ -n "${JOINERY_DORMANT_COPY_OF:-}" ]; then
        # A dormant copy is quiet from its first process: made, given its
        # state, recorded quiet on the host, and only then started.
        LOOK_SECRET="$(od -An -tx1 -N16 /dev/urandom | tr -d ' \n')"
        if ! start_dormant_container "$SITENAME" "$JOINERY_DORMANT_COPY_OF" "${JOINERY_DORMANT_COPY_OF_KEY:-}" "$LOOK_SECRET"; then
            # The name was free when this install began, so all of it is this
            # install's: removed whole, the host's record of it included.
            site_engine rm -f "$SITENAME" > /dev/null 2>&1
            bash "$SCRIPT_DIR/../sysadmin_tools/remove_account.sh" "$SITENAME" -y > /dev/null 2>&1 \
                || print_warning "What the copy left could not all be removed; remove_account.sh ${SITENAME} says what is left"
            print_error "The copy could not be started quiet, and was removed. Nothing of it runs."
            exit 1
        fi
        print_success "Container started, quiet (a copy of node ${JOINERY_DORMANT_COPY_OF})"
    else
        if site_engine start "$SITENAME" > /dev/null 5>&-; then
            print_success "Container started"
        else
            print_error "Failed to start container"
            exit 1
        fi
    fi
    # The host's outbound limits take in the site's network (WP3).
    run_spec_limits_refresh
    # A rebuilt site's hold from the nightly replacement is lifted, as a
    # successful replacement lifts it: it runs on this host's base now.
    rm -f "/var/lib/joinery/site-refresh/held/${SITENAME}"
    # The site's disk allowance, now its volumes exist (docker_disk_pool.sh,
    # WP4); none takes a former one away.
    if [ -n "$CONTAINER_DISK" ]; then
        bash "$SCRIPT_DIR/docker_disk_pool.sh" allow "$SITENAME" "$CONTAINER_DISK" \
            || { print_error "${SITENAME} is running, but its disk allowance of ${CONTAINER_DISK} could not be set. Run: bash ${SCRIPT_DIR}/docker_disk_pool.sh allow ${SITENAME} ${CONTAINER_DISK}"; exit 1; }
    elif bash "$SCRIPT_DIR/docker_disk_pool.sh" check; then
        bash "$SCRIPT_DIR/docker_disk_pool.sh" release "$SITENAME" || true
    fi
    # The site container engine builds with no cache, so a rebuild leaves the
    # whole old image behind, untagged. Untagged images older than ten minutes
    # go: a build running beside this one makes its intermediate images now.
    if site_engine_is_podman; then
        site_engine image prune -f --filter until=10m > /dev/null 2>&1 \
            || print_warning "Could not remove the untagged images earlier builds left (podman image prune)"
    fi

    # Create host-side logs directory for reverse proxy (used by manage_domain.sh)
    # Container has its own /var/www/html/{site}/ but host needs logs dir for proxy
    mkdir -p "/var/www/html/${SITENAME}/logs"

    # Verify installation
    print_step "Waiting for services to initialize..."

    MAX_ATTEMPTS=12
    ATTEMPT=1
    # A dormant copy answers only its owner's look: the probe carries the look
    # cookie, and an anonymous request is asked afterwards.
    PROBE_COOKIE=""
    [ -n "$LOOK_SECRET" ] && PROBE_COOKIE="joinery_look=${LOOK_SECRET}"

    while [ $ATTEMPT -le $MAX_ATTEMPTS ]; do
        # A start that stopped (a first setup that failed marks its config
        # and refuses every later start) is never a finished install. The
        # config is the container's volume, not the host's, and an exited
        # container answers no exec: its state is what the engine knows. An
        # engine that cannot answer yet reads as no state (set -e is on).
        CT_STATE="$(site_engine inspect -f '{{.State.Status}} {{.State.ExitCode}}' "$SITENAME" 2>/dev/null)" || true
        case "$CT_STATE" in
            "exited "[1-9]*|"restarting "*|"dead "*)
                # Stopped, so its restart policy does not start it again and
                # again on a refusal (unless-stopped keeps it stopped across a
                # reboot too).
                site_engine stop "$SITENAME" > /dev/null 2>&1 || true
                print_error "The site's container stopped during its start ($CT_STATE) and has been stopped; the site is not installed."
                site_engine logs --tail 20 "$SITENAME" 2>&1 | sed 's/^/    /'
                print_error "If its first setup failed, run the install again with -y --wipe-data: nothing of this site is worth keeping."
                exit 1
                ;;
        esac
        print_info "Checking site availability (attempt $ATTEMPT/$MAX_ATTEMPTS)..."

        # Probe the site the way a user will reach it: same URL, but carrying
        # the configured domain in the Host header. Apache answering on
        # localhost proves liveness, not reachability — a vhost can 301 every
        # request naming the real domain while localhost sails through.
        probe_site_front "http://127.0.0.1:$PORT"

        if [ "$HTTP_CODE" = "200" ]; then
            print_success "Site is responding with HTTP 200"
            break
        elif [[ "$HTTP_CODE" == 3* ]] && [[ "$LOCATION" == https://* ]] && [ "$NO_SSL" = true ]; then
            # The state --no-ssl must never report green: every request naming
            # the domain lands on an HTTPS vhost this install did not create.
            # Waiting cannot fix configuration, so this is a stop, not a retry.
            print_error "Requests for Host: $DOMAIN_NAME redirect to $LOCATION"
            print_error "This install used --no-ssl, so no HTTPS vhost exists — nobody can load this site by its domain"
            exit 1
        elif [[ "$HTTP_CODE" == 3* ]] && redirect_stays_on_site; then
            print_success "Site is responding (HTTP $HTTP_CODE to $LOCATION)"
            break
        elif [[ "$HTTP_CODE" == 3* ]]; then
            print_warning "Site redirects to ${LOCATION:-an undisclosed location} (HTTP $HTTP_CODE)"
        elif [ "$HTTP_CODE" = "500" ]; then
            print_warning "Site returned HTTP 500 - may still be initializing..."
        else
            print_info "HTTP response: $HTTP_CODE"
        fi

        if [ $ATTEMPT -eq $MAX_ATTEMPTS ]; then
            print_warning "Site not responding after $MAX_ATTEMPTS attempts"
            print_info "This may be normal - check logs with: $(site_engine_kind) logs $SITENAME"
        fi

        ATTEMPT=$((ATTEMPT + 1))
        sleep 5
    done
    if [ -n "$LOOK_SECRET" ]; then
        PROBE_COOKIE=""
        probe_site_front "http://127.0.0.1:$PORT"
        if [ "$HTTP_CODE" != "503" ]; then
            print_error "The copy answers a visitor with HTTP $HTTP_CODE, not 503: it is not quiet. Its container is stopped."
            site_engine stop "$SITENAME" > /dev/null 2>&1
            exit 1
        fi
        print_success "Quiet: a visitor gets 503; the look path opens it to its owner"
        echo "DORMANT_COPY_OF=${JOINERY_DORMANT_COPY_OF}"
    fi

    # A Docker site's agent runs INSIDE the container (its join reads the
    # site's own stg_settings). Its installer runs there now, so the agent is
    # up when the install ends rather than at the container's next start; given
    # a management node, it is asked to join in the same step. agent_control.php
    # validates the URL; the join is a request the plane's operator approves.
    print_step "Starting the Joinery agent inside the container..."
    if site_engine exec "$SITENAME" bash "/var/www/html/${SITENAME}/maintenance_scripts/install_tools/install_agent.sh" "$SITENAME"; then
        print_success "Agent running inside $SITENAME"
    else
        print_warning "The agent installer did not complete inside $SITENAME; the container's next start runs it again"
    fi
    if [ -n "$MANAGEMENT_NODE_URL" ]; then
        if site_engine exec "$SITENAME" php "/var/www/html/${SITENAME}/public_html/utils/agent_control.php" "--join=$MANAGEMENT_NODE_URL"; then
            print_success "Asked to join $MANAGEMENT_NODE_URL"
            emit_site_agent_key site_engine exec "$SITENAME" php "/var/www/html/${SITENAME}/public_html/utils/agent_control.php" --status
        else
            print_warning "Could not ask to join $MANAGEMENT_NODE_URL; ask again from Admin → System → Management Node"
        fi
    fi

    # Cleanup build directory
    print_step "Cleaning up build directory..."
    if [ -d "$BUILD_DIR" ]; then
        # Move out of $BUILD_DIR before removing it — otherwise any subshell
        # spawned after this point (e.g., manage_domain.sh invocation) will
        # print "sh: 0: getcwd() failed" because the cwd was deleted.
        cd "$SCRIPT_DIR"
        rm -rf "${BUILD_DIR:?}"
        print_success "Build directory removed"
    fi

    # The certificate retry timer, armed whether or not this run is quiet. On
    # a host that runs the Joinery host agent the maintained copy of
    # setup_ssl.sh is the agent's bundle; the extracted release is the fallback
    # until that bundle lands (it arrives when the host's join is approved).
    local ssl_candidates="$ARCHIVE_ROOT/maintenance_scripts/sysadmin_tools/setup_ssl.sh"
    if command -v joinery-agent > /dev/null 2>&1 || [ -d /opt/joinery-agent ]; then
        ssl_candidates="/opt/joinery-agent/tree/maintenance_scripts/sysadmin_tools/setup_ssl.sh:${ssl_candidates}"
    fi
    arm_ssl_deferred_retry "$ssl_candidates"

    # A proxied site is reached by its domain; one with no domain, at its port.
    local SITE_URL="http://$DOMAIN_NAME:$PORT/"
    [ -n "$WEB_PUBLISH" ] && SITE_URL="$(site_scheme "$DOMAIN_NAME")://$DOMAIN_NAME/"

    # An admin account first boot could not give a password is a failed
    # install: said in the summary, and the run's last word and exit below.
    local ADMIN_PW_NOT_SET=""
    ADMIN_PW_NOT_SET="$(admin_password_not_set_reason "/var/www/html/$SITENAME/config/admin_credentials.txt" "site_engine exec $SITENAME cat")"
    local SUMMARY_TITLE="Installation Complete!"
    [ -z "$ADMIN_PW_NOT_SET" ] || SUMMARY_TITLE="Installation did not finish: no admin password was set"

    # Summary (always shown, even in quiet mode)
    if [ "$QUIET_MODE" -eq 1 ]; then
        # Minimal summary for quiet mode
        echo ""
        echo -e "${GREEN}${SUMMARY_TITLE}${NC}"
        echo -e "Site: ${GREEN}$SITENAME${NC} | URL: ${GREEN}$SITE_URL${NC}"
    else
        print_header "$SUMMARY_TITLE"

        echo -e "Site Name:        ${GREEN}$SITENAME${NC}"
        echo -e "Domain:           ${GREEN}$DOMAIN_NAME${NC}"
        echo -e "Web Port:         ${GREEN}$PORT${NC}${WEB_PUBLISH:+ (on 127.0.0.1, behind the host proxy)}"
        echo -e "Database Port:    ${GREEN}$DB_PORT${NC} (on 127.0.0.1)"
        echo ""
        echo -e "Access your site: ${GREEN}$SITE_URL${NC}"
        echo ""
        # Commands the operator types name the engine itself: site_engine is
        # this script's own function, which no shell outside it knows.
        local ENGINE_CMD
        ENGINE_CMD="$(site_engine_kind)"
        credentials_name_site_scheme "/var/www/html/$SITENAME/config/admin_credentials.txt" "$ENGINE_CMD exec $SITENAME"
        print_admin_login "/var/www/html/$SITENAME/config/admin_credentials.txt" \
            "$ENGINE_CMD exec $SITENAME cat" \
            "$ENGINE_CMD exec $SITENAME cat /var/www/html/$SITENAME/config/admin_credentials.txt"
        print_ssl_deferred_notice
        echo "Useful commands:"
        echo -e "  View logs:      ${BLUE}$ENGINE_CMD logs $SITENAME${NC}"
        echo -e "  Shell access:   ${BLUE}$ENGINE_CMD exec -it $SITENAME bash${NC}"
        echo -e "  Stop container: ${BLUE}$ENGINE_CMD stop $SITENAME${NC}"
        echo -e "  Start container:${BLUE}$ENGINE_CMD start $SITENAME${NC}"
        echo ""

        CONTAINER_STATUS=$(site_engine ps --filter "name=$SITENAME" --format "{{.Status}}" 2>/dev/null)
        if [ -n "$CONTAINER_STATUS" ]; then
            echo -e "Container status: ${GREEN}$CONTAINER_STATUS${NC}"
        else
            print_warning "Container may not be running. Check logs with: $ENGINE_CMD logs $SITENAME"
        fi

        list_docker_containers

        [ -n "$ADMIN_PW_NOT_SET" ] || print_success "Docker site installation complete!"

        # Remind about source archive disk usage
        ARCHIVE_SIZE=$(du -sh "$ARCHIVE_ROOT" 2>/dev/null | cut -f1)
        if [ "$SSL_RETRY_ARMED" -eq 1 ] && [ ! -d /opt/joinery-agent/tree ]; then
            print_info "Note: Source archive at $ARCHIVE_ROOT (${ARCHIVE_SIZE}) is what the deferred-SSL timer runs until the host agent's bundle lands. Keep it until the certificate is issued."
        else
            print_info "Note: Source archive at $ARCHIVE_ROOT (${ARCHIVE_SIZE}) is no longer needed for this site."
            print_info "If all sites are installed, you can free space with: rm -rf $ARCHIVE_ROOT"
        fi
    fi

    # Machine-readable, whichever summary printed: a management node that
    # drove this install reads the port the container actually publishes here
    # (install.sh moves off a pinned port that is busy).
    echo "CONTAINER_PORT=$PORT"

    # Set up SSL with reverse proxy if domain provided. A dormant copy gets the
    # proxy and its placeholder certificate, and no attempt: its domain still
    # names its source until the switch, which issues one.
    if should_setup_ssl "$DOMAIN_NAME" "$NO_SSL"; then
        if [ -n "$LOOK_SECRET" ]; then
            setup_ssl_docker_proxy "$SITENAME" "$DOMAIN_NAME" "$PORT" nocert
        else
            setup_ssl_docker_proxy "$SITENAME" "$DOMAIN_NAME" "$PORT"
            note_ssl_deferred_if_missing "$DOMAIN_NAME"
        fi
    fi

    fail_install_admin_password_not_set "$ADMIN_PW_NOT_SET"
}

# start_dormant_container SITENAME COPY_OF COPY_OF_KEY LOOK_SECRET: a made,
# never started container is given its quiet state (the state file, whose copy
# it is, its source's key, the look secret), the host's installed
# site_quiet_host records it quiet, and then it starts; the host's table must
# be in its network before this returns 0 (specs/site_container_engine.md D9).
start_dormant_container() {
    local site="$1" copy_of="$2" copy_of_key="$3" secret="$4" stage rc=0
    local quiet_host="/usr/local/sbin/joinery-site-quiet"
    stage="$(mktemp -d)" || return 1
    (
        set -e
        umask 077
        mkdir -p "$stage/etc/joinery/sites/$site"
        printf 'quiet copy\n' > "$stage/etc/joinery/sites/$site/state"
        printf '%s\n' "$copy_of" > "$stage/etc/joinery/sites/$site/copy_of"
        [ -z "$copy_of_key" ] || printf '%s\n' "$copy_of_key" > "$stage/etc/joinery/sites/$site/copy_of_key"
        printf '%s\n' "$secret" > "$stage/etc/joinery/sites/$site/look_secret"
        chmod 644 "$stage/etc/joinery/sites/$site/state" "$stage/etc/joinery/sites/$site/copy_of"
        [ -z "$copy_of_key" ] || chmod 644 "$stage/etc/joinery/sites/$site/copy_of_key"
        chmod 755 "$stage/etc/joinery/sites"
    ) || rc=1
    if [ "$rc" -eq 0 ]; then
        # etc/joinery/sites is named ahead of the site's folder, by itself: a
        # folder the engine makes on its own is the host root's, which is
        # nobody inside on a host that maps container ids (see the first
        # boot's inputs in do_site_docker).
        ( set -o pipefail
          tar -C "$stage" --owner=0 --group=0 --numeric-owner -cf - --no-recursion etc/joinery/sites --recursion "etc/joinery/sites/$site" \
            | site_engine cp - "$site:/" ) || { print_error "Could not give the copy its quiet state"; rc=1; }
    fi
    rm -rf "$stage"
    [ "$rc" -eq 0 ] || return 1
    bash "$quiet_host" on "$site" copy || return 1
    if ! site_engine start "$site" > /dev/null 5>&-; then
        print_error "Failed to start the container"
        bash "$quiet_host" status "$site"
        return 1
    fi
    if [ "$(bash "$quiet_host" status "$site")" != "${site} quiet=copy running=yes table=yes" ]; then
        print_error "The copy started without its host's table: $(bash "$quiet_host" status "$site")"
        site_engine stop "$site" > /dev/null 2>&1
        return 1
    fi
    return 0
}

#------------------------------------------------------------------------------
# Site creation: Bare-metal mode
#------------------------------------------------------------------------------

do_site_baremetal() {
    local SITENAME="$1"
    local DOMAIN_NAME="${2:-localhost}"
    local ACTIVATE_THEME="${3:-}"
    local WITH_TEST_SITE="${4:-false}"
    local NO_SSL="${5:-false}"

    # Auto-detect server IP if domain is localhost
    if [ "$DOMAIN_NAME" = "localhost" ]; then
        SERVER_IP=$(hostname -I | awk '{print $1}')
        if [ -n "$SERVER_IP" ]; then
            DOMAIN_NAME="$SERVER_IP"
            print_info "Auto-detected server IP: $DOMAIN_NAME"
        fi
    fi

    # Archive root: parent of maintenance_scripts, which is parent of install_tools.
    # Resolved here rather than further down because the guard below needs it, and
    # the guard has to run before anything is asked or overwritten.
    ARCHIVE_ROOT="$(dirname "$(dirname "$SCRIPT_DIR")")"

    # Refuse an install that cannot prove it moves this site's code forward,
    # before the overwrite prompt rather than after it: there is no point asking
    # a question the next check is going to override, and a refusal here has
    # touched nothing.
    assert_rebuild_moves_code_forward "$SITENAME" "$ARCHIVE_ROOT" baremetal

    # One site directly on a machine. Its PHP workers, PostgreSQL's memory and
    # the vhost's address handling are all sized and written for one site;
    # several sites share a machine as containers, each sized from a budget of
    # its own. The site's own test site (SITENAME_test) is part of it. Only a
    # NEW site is refused: rebuilding one already here adds none, even on a
    # machine that took two sites before this rule.
    local other_site=""
    if [ ! -f "/var/www/html/$SITENAME/config/Globalvars_site.php" ]; then
        other_site="$(other_baremetal_site "$SITENAME")"
    fi
    if [ -n "$other_site" ]; then
        print_error "This machine already runs the site '$other_site' directly. A machine runs one site directly;"
        print_error "several sites share a machine as containers: install.sh docker (or --site-engine), then install.sh site with a port"
        exit 1
    fi

    # Check if site already exists
    if [ -d "/var/www/html/$SITENAME" ] && [ -f "/var/www/html/$SITENAME/config/Globalvars_site.php" ]; then
        if [ "$ASSUME_YES" -eq 1 ]; then
            print_warning "Site $SITENAME already exists. Overwriting..."
        else
            echo ""
            read -p "Site $SITENAME already exists. Overwrite? [y/N] " -n 1 -r || true
            echo ""
            if [[ ! $REPLY =~ ^[Yy]$ ]]; then
                print_error "Aborted."
                exit 1
            fi
        fi
    fi

    # Verify archive structure and locate source files. ARCHIVE_ROOT is already
    # resolved above, where the forward-only guard needed it.
    print_step "Locating source files..."

    if [ ! -d "$ARCHIVE_ROOT/public_html" ]; then
        print_error "Cannot find public_html directory in $ARCHIVE_ROOT"
        print_error "Make sure you've extracted the joinery archive correctly"
        exit 1
    fi

    print_success "Source files located at $ARCHIVE_ROOT"

    # Download themes and plugins to archive before deployment, unless the
    # site is its release tree alone.
    if [ "${RELEASE_TREE_ONLY:-false}" != true ]; then
        download_themes_and_plugins "$ARCHIVE_ROOT/public_html" "$THEMES"
    fi

    # Deploy application code
    deploy_application_code "$SITENAME" "$ARCHIVE_ROOT"

    # Install PHP extensions the deployed source declares
    install_declared_dependencies "/var/www/html/$SITENAME/public_html"

    # The key root verifies packages against, before _site_init.sh installs the
    # plugin bundle: a tree that ships no agent bundle takes it from the upgrade
    # server here; one that does gets it from _site_init.sh, out of the bundle.
    write_release_verify_key "/var/www/html/${SITENAME}"

    # Verify _site_init.sh exists
    if [ ! -f "${SCRIPT_DIR}/_site_init.sh" ]; then
        print_error "Cannot find _site_init.sh in $SCRIPT_DIR"
        exit 1
    fi

    # Build _site_init.sh arguments.
    #
    # An array, not a string: word-splitting a string breaks the moment any value
    # contains a space, and silently shifts every argument after it — a password
    # with a space would have made the domain land in the password's slot. Glob
    # characters in a password would have been pathname-expanded for the same
    # reason.
    #
    # The second slot is empty: there is no database password to pass (root
    # signs in by peer). It still has to exist: _site_init.sh consumes three
    # leading positionals.
    local INIT_ARGS=("$SITENAME" "" "$DOMAIN_NAME")
    if [ -n "$ACTIVATE_THEME" ]; then
        INIT_ARGS+=(--activate "$ACTIVATE_THEME")
    fi
    if [ "$QUIET_MODE" -eq 1 ]; then
        INIT_ARGS+=(-q)
    fi

    # Call _site_init.sh for shared setup
    print_step "Initializing site via _site_init.sh..."

    # Run the initialization script (root signs in to PostgreSQL by peer)
    if ! "$SCRIPT_DIR/_site_init.sh" "${INIT_ARGS[@]}"; then
        print_error "_site_init.sh failed"
        exit 1
    fi

    # The join, before the installers run: the agent they start finds the
    # request waiting. agent_control.php validates the URL; the join is a
    # request the plane's operator approves.
    if [ -n "$MANAGEMENT_NODE_URL" ]; then
        print_step "Asking to join $MANAGEMENT_NODE_URL..."
        if php "/var/www/html/${SITENAME}/public_html/utils/agent_control.php" "--join=$MANAGEMENT_NODE_URL"; then
            print_success "Asked to join $MANAGEMENT_NODE_URL — the agent starts with the host installers below"
        else
            print_warning "Could not ask to join $MANAGEMENT_NODE_URL; ask again from Admin → System → Management Node"
        fi
    fi

    # Run core and active plugins' declared host installers (idempotent; the
    # agent installer is the core one, and matters when cloning from a site with
    # active plugins that need host services)
    bash "$SCRIPT_DIR/_plugin_installers_start.sh" "$SITENAME" || true
    if [ -n "$MANAGEMENT_NODE_URL" ]; then
        emit_site_agent_key php "/var/www/html/${SITENAME}/public_html/utils/agent_control.php" --status
    fi

    # Create test site if requested
    if [ "$WITH_TEST_SITE" = true ]; then
        create_test_site "$SITENAME" "$DOMAIN_NAME"
    fi

    # Verify site is responding
    print_step "Verifying site installation..."

    sleep 2

    # Same probe contract as the Docker path: ask for the site by its
    # configured domain, and refuse to call a redirect into a vhost that does
    # not exist a healthy site. Every host answers on any address, so the
    # machine's primary address is as good as any; localhost when it has none.
    PROBE_HOST=$(hostname -I 2>/dev/null | awk '{print $1}')
    [ -n "$PROBE_HOST" ] || PROBE_HOST="localhost"
    probe_site_front "http://${PROBE_HOST}"

    if [ "$HTTP_CODE" = "200" ]; then
        print_success "Site is responding with HTTP 200"
    elif [[ "$HTTP_CODE" == 3* ]] && [[ "$LOCATION" == https://* ]] && [ "$NO_SSL" = true ]; then
        print_error "Requests for Host: $DOMAIN_NAME redirect to $LOCATION"
        print_error "This install used --no-ssl, so no HTTPS vhost exists — nobody can load this site by its domain"
        exit 1
    elif [[ "$HTTP_CODE" == 3* ]] && redirect_stays_on_site; then
        print_success "Site is responding (HTTP $HTTP_CODE to $LOCATION)"
    elif [[ "$HTTP_CODE" == 3* ]]; then
        print_warning "Site redirects to ${LOCATION:-an undisclosed location} (HTTP $HTTP_CODE) - may need manual verification"
    else
        print_warning "Site returned HTTP $HTTP_CODE - may need manual verification"
    fi

    # The certificate retry timer's script, named whether or not this run is
    # quiet; it is armed below when the certificate step defers.
    arm_ssl_deferred_retry "/var/www/html/$SITENAME/maintenance_scripts/sysadmin_tools/setup_ssl.sh"

    # The certificate, before the summary, as the container path does: the
    # summary's addresses, the credentials file it prints and its deferred
    # notice all read whether one is in place. A deferred one arms the retry
    # timer named above.
    if should_setup_ssl "$DOMAIN_NAME" "$NO_SSL"; then
        setup_ssl_baremetal "$DOMAIN_NAME"
        note_ssl_deferred_if_missing "$DOMAIN_NAME"
    fi

    # A dormant copy goes quiet now that it is proven to serve: from here it
    # serves no visitor, sends nothing, runs no cron and no installer, until it
    # takes over its source's node (_site_state.sh). Asserted here, at once,
    # rather than left to the converger's next minute.
    if [ -n "${JOINERY_DORMANT_COPY_OF:-}" ]; then
        print_step "Making this site dormant: a copy of node ${JOINERY_DORMANT_COPY_OF}..."
        # Under the host runner lock, as site_quiet.sh does: the converger's
        # timer, installed a moment ago, must not assert the state beside us.
        if ( . "${SCRIPT_DIR}/../sysadmin_tools/host_runner_lock.sh" \
             && hold_host_runner_lock "$SITENAME" "/var/www/html/$SITENAME" "The site is not dormant yet." \
             && . "${SCRIPT_DIR}/_site_state.sh" \
             && site_state_init "$SITENAME" \
             && site_state_write copy "$JOINERY_DORMANT_COPY_OF" "${JOINERY_DORMANT_COPY_OF_KEY:-}" \
             && site_state_assert copy ); then
            print_success "Dormant: quiet copy of node ${JOINERY_DORMANT_COPY_OF}"
        else
            print_error "The site is installed but could not be made fully dormant; the host converger retries every minute"
            exit 1
        fi
    fi

    # As for a container site: a locked admin account is a failed install.
    local ADMIN_PW_NOT_SET=""
    ADMIN_PW_NOT_SET="$(admin_password_not_set_reason "/var/www/html/$SITENAME/config/admin_credentials.txt")"
    local SUMMARY_TITLE="Installation Complete!"
    [ -z "$ADMIN_PW_NOT_SET" ] || SUMMARY_TITLE="Installation did not finish: no admin password was set"

    # Summary (always shown, even in quiet mode)
    if [ "$QUIET_MODE" -eq 1 ]; then
        # Minimal summary for quiet mode
        echo ""
        echo -e "${GREEN}${SUMMARY_TITLE}${NC}"
        echo -e "Site: ${GREEN}$SITENAME${NC} | URL: ${GREEN}$(site_scheme "$DOMAIN_NAME")://$DOMAIN_NAME/${NC}"
    else
        print_header "$SUMMARY_TITLE"

        echo -e "Site Name:        ${GREEN}$SITENAME${NC}"
        echo -e "Domain:           ${GREEN}$DOMAIN_NAME${NC}"
        echo -e "Location:         ${GREEN}/var/www/html/$SITENAME/${NC}"
        if [ -n "$ACTIVATE_THEME" ]; then
            echo -e "Theme:            ${GREEN}$ACTIVATE_THEME${NC}"
        fi
        if [ "$WITH_TEST_SITE" = true ]; then
            echo -e "Test Site:        ${GREEN}/var/www/html/${SITENAME}_test/${NC}"
        fi
        echo ""
        echo -e "Access your site: ${GREEN}$(site_scheme "$DOMAIN_NAME")://$DOMAIN_NAME/${NC}"
        if [ "$WITH_TEST_SITE" = true ]; then
            echo -e "Test site:        ${GREEN}http://test.$DOMAIN_NAME/${NC}"
        fi
        echo ""
        credentials_name_site_scheme "/var/www/html/$SITENAME/config/admin_credentials.txt"
        print_admin_login "/var/www/html/$SITENAME/config/admin_credentials.txt"
        print_ssl_deferred_notice
        echo "Useful commands:"
        echo -e "  View logs:      ${BLUE}tail -f /var/www/html/$SITENAME/logs/error.log${NC}"
        echo -e "  Restart Apache: ${BLUE}sudo systemctl restart apache2${NC}"
        echo ""

        list_baremetal_sites

        [ -n "$ADMIN_PW_NOT_SET" ] || print_success "Bare-metal site installation complete!"
    fi

    fail_install_admin_password_not_set "$ADMIN_PW_NOT_SET"
}

#==============================================================================
# SUBCOMMAND: list - List existing Joinery sites
#==============================================================================

do_list() {
    local arg
    for arg in "$@"; do
        consume_global_flag "$arg" || { print_error "Unknown option for list: $arg"; exit 1; }
    done

    print_header "Existing Joinery Sites"

    # Check for Docker sites
    if command -v "$(site_engine_bin)" &> /dev/null; then
        echo -e "${BLUE}Site containers ($(site_engine_kind)):${NC}"

        local found=false
        while IFS= read -r line; do
            if [ -n "$line" ]; then
                local name=$(echo "$line" | awk '{print $1}')
                local status=$(echo "$line" | awk '{$1=""; print $0}' | xargs)
                local ports=$(site_engine port "$name" 2>/dev/null | head -1 | sed 's/.*://')

                # Only show joinery containers
                if [[ "$name" == joinery-* ]] || grep -q "^joinery-" < <(site_engine_image "$(site_engine inspect "$name" --format '{{.Config.Image}}' 2>/dev/null)"); then
                    echo "  $name	$status	Port: ${ports:-N/A}"
                    found=true
                fi
            fi
        done < <(site_engine ps -a --format "{{.Names}} {{.Status}}" 2>/dev/null)

        # Also show stopped containers
        local stopped=$(site_engine ps -a --filter "status=exited" --format "{{.Names}}" 2>/dev/null | grep "^joinery-")
        if [ -n "$stopped" ]; then
            echo "$stopped" | while read name; do
                if ! grep -q "^${name}$" < <(site_engine ps --format "{{.Names}}" 2>/dev/null); then
                    echo "  ${name}	(stopped)"
                    found=true
                fi
            done
        fi

        if [ "$found" = false ]; then
            echo "  (none)"
        fi
        echo ""
    else
        print_info "Docker not installed"
        echo ""
    fi

    # Check for bare-metal sites
    echo -e "${BLUE}Bare-metal sites:${NC}"
    local found=false
    for dir in /var/www/html/*/; do
        if [ -f "${dir}config/Globalvars_site.php" ]; then
            local sitename=$(basename "$dir")
            # Skip test sites in listing (show as suffix)
            if [[ "$sitename" != *"_test" ]]; then
                local status="configured"
                if [ -f "/etc/apache2/sites-enabled/${sitename}.conf" ]; then
                    status="enabled"
                fi
                # Check for companion test site
                local test_suffix=""
                if [ -d "/var/www/html/${sitename}_test" ]; then
                    test_suffix=" (+test site)"
                fi
                echo "  ${sitename}	${status}${test_suffix}"
                found=true
            fi
        fi
    done
    if [ "$found" = false ]; then
        echo "  (none)"
    fi
}

#==============================================================================
# HELP OUTPUT
#==============================================================================

show_help() {
    echo ""
    echo "Joinery Installation Script v${INSTALLER_VERSION}"
    echo ""
    echo "Usage:"
    echo "  ./install.sh [global-options] <command> [options]"
    echo ""
    echo "Global Options:"
    echo "  -y, --yes     Auto-accept all prompts (non-interactive mode)"
    echo "  -q, --quiet   Suppress most output, show only errors and final status"
    echo ""
    echo "Commands:"
    echo "  docker       Install Docker (one-time, for Docker deployments)"
    echo "  build-base   Build the shared joinery-base image (one-time per Docker host)"
    echo "  server       Set up base server (one-time, for bare-metal deployments)"
    echo "  site         Create a new Joinery site"
    echo "  list         List existing Joinery sites (Docker and bare-metal)"
    echo ""
    echo "Server Command Options:"
    echo "  --allow-unsupported-os Proceed on an OS other than Ubuntu 26.04 LTS or later"
    echo "  --allow-old-kernel     Proceed on a kernel older than Linux 6.12 (server, docker, site);"
    echo "                         uploaded files may then not be processed"
    echo ""
    echo "Docker and Server Command Options:"
    echo "  --no-slim              Keep every package Ubuntu came with. Without it a new"
    echo "                         machine loses what a server does not use: on a"
    echo "                         virtual machine the hardware firmware and kernel"
    echo "                         headers, snap where no snap is installed, and a few"
    echo "                         tools (about 1.4 GB)."
    echo "  --slim                 Remove the same from a machine that is already set up"
    echo "                         (one with a data root, a site or a container engine),"
    echo "                         which is otherwise left as it is."
    echo "  --keep-root-login      Keep SSH login. Without it SSH login is turned off"
    echo "                         for every account at the end of the install, root's"
    echo "                         keys and the sudo account included, and a run at a"
    echo "                         terminal asks for Confirm first. With it: key-only"
    echo "                         for root when root holds keys, root off under sudo"
    echo "                         (that account keeps its access), left as it is when"
    echo "                         root's password is the only way in"
    echo "  --no-outbound-limits   No limits on the connections sites open, and no"
    echo "                         UDP drop (sudo joinery-limits on turns them on)"
    echo "  --outbound-ceiling=MBIT|off  The machine's speed ceiling per site (200)"
    echo "  --outbound-conn-rate=N, --outbound-conn-burst=N, --outbound-open-conns=N"
    echo "                         New connections a second (20), the burst above it"
    echo "                         (100), and connections open at once (256). Later:"
    echo "                         sudo joinery-limits ceiling 500, sudo joinery-limits show"
    echo ""
    echo "Site Command Options:"
    echo "  --admin-email=EMAIL    Address for the admin account (default none: it signs in as admin)"
    echo "  Environment (optional): JOINERY_ADMIN_PASSWORD, JOINERY_INSTALL_BUNDLE,"
    echo "                         JOINERY_MAIL_API_KEY (+ JOINERY_MAIL_PROVIDER),"
    echo "                         JOINERY_BACKUP_BUCKET + JOINERY_BACKUP_KEY_ID + JOINERY_BACKUP_KEY"
    echo "                         (+ JOINERY_BACKUP_PROVIDER, JOINERY_BACKUP_REGION),"
    echo "                         JOINERY_DNS_CREDENTIAL. See './install.sh site --help'."
    echo "  --activate THEME       Activate specified theme after installation"
    echo "  --with-test-site       Also create a test site (bare-metal only)"
    echo "  --no-ssl               Skip automatic SSL certificate setup"
    echo "  --docker               Force Docker mode"
    echo "  --bare-metal           Force bare-metal mode"
    echo ""
    echo "SSL (Automatic):"
    echo "  When a domain name is provided (not localhost/IP), SSL is automatically"
    echo "  configured using Let's Encrypt. DNS must point to this server."
    echo "  Use --no-ssl to skip SSL setup."
    echo ""
    echo "Examples:"
    echo "  # Install Docker (once)"
    echo "  sudo ./install.sh docker"
    echo ""
    echo "  # Create Docker site (with automatic SSL)"
    echo "  sudo ./install.sh site production SecurePass! prod.example.com 8080"
    echo ""
    echo "  # Create site without SSL"
    echo "  sudo ./install.sh site staging StagePass! stage.example.com 8081 --no-ssl"
    echo ""
    echo "  # Set up bare-metal server (once)"
    echo "  sudo ./install.sh server"
    echo ""
    echo "  # Create bare-metal site (with automatic SSL)"
    echo "  sudo ./install.sh site client1 Pass1! client1.example.com"
    echo ""
    echo "  # Create site with test site"
    echo "  sudo ./install.sh site client2 Pass2! client2.example.com --with-test-site"
    echo ""
    echo "  # Non-interactive deployment (for scripting/CI)"
    echo "  sudo ./install.sh -y -q site mysite SecurePass! mysite.com 8080"
    echo ""
    echo "  # List all sites"
    echo "  sudo ./install.sh list"
    echo ""
    echo "Auto-Detection:"
    echo "  'install.sh site' automatically detects the environment:"
    echo "  - With PORT specified: Docker mode"
    echo "  - Without PORT: Bare-metal mode"
    echo "  - Use --docker or --bare-metal flags to override"
    echo ""
    echo "Run './install.sh <command> --help' for command-specific help."
    echo ""
}

#==============================================================================
# MAIN DISPATCHER
#==============================================================================

# Allow other scripts (e.g., scripts/setup_ssl.sh) to source this file just to
# pick up the helper functions, without running the install dispatcher.
if [ "${BASH_SOURCE[0]}" != "${0}" ]; then
    return 0
fi

# Parse global flags first (before command)
while [[ $# -gt 0 ]]; do
    case "$1" in
        -y|--yes)
            ASSUME_YES=1
            shift
            ;;
        -q|--quiet)
            QUIET_MODE=1
            shift
            ;;
        *)
            break
            ;;
    esac
done

case "${1:-}" in
    docker)
        shift
        do_docker_install "$@"
        ;;
    build-base)
        shift
        do_build_base "$@"
        ;;
    server)
        shift
        do_server "$@"
        ;;
    site)
        shift
        do_site_create "$@"
        ;;
    list)
        shift
        do_list "$@"
        ;;
    site-limits)
        shift
        do_site_limits "$@"
        ;;
    --help|-h|"")
        show_help
        ;;
    *)
        print_error "Unknown command: $1"
        show_help
        exit 1
        ;;
esac
