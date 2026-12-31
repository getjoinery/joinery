<?php
/**
 * JobCommandBuilder - Decides how each operation reaches a node.
 *
 * All job-type intelligence lives here. Almost every operation now builds a
 * {primitive, params} envelope: a NAME the node looks up in its own compiled-in
 * vocabulary, never a command this plane composed. The only step lists left are
 * the two bootstrap jobs, which the plane runs itself before the machine has an
 * agent to dispatch to.
 *
 * @version 1.214 - build_build_own_agent(): the site that writes new release numbers has its own agent build
 *                  itself from the agent's source and restart into it, with no release
 * @version 1.213 - a node's API key goes to an https address only (api_creds_problem)
 * @version 1.212 - FORWARD_REACH_MIN_VERSION: the first release a copy can be issued its certificate through
 * @version 1.211 - Why? and Clear for the platform's own timed services (security check, package fix builds, site
 *                  refresh, outbound limits) from agent 1.156.4; the agent a unit needs is one list (UNIT_JOURNAL_UNIT_MIN_AGENT)
 * @version 1.210 - a verify takes a standalone backup by its archive's name (filename): three links and no others,
 *                  refused for an agent below 1.156.3 or a site below release 0.8.805 (StandaloneVerifyRefused)
 * @version 1.209 - a survey of a run's offloaded files carries its epochs' envelope links, so the node names the files it
 *                  can open first
 * @version 1.208 - no_backup_word() tells an agent that has not said yet what it can do, and one that does not offer
 *                  the word on this machine, from one that is too old
 * @version 1.207 - FILE_HEAD_FILES reads Apache's joinery-uploads.conf (agent 1.156.0)
 * @version 1.206 - build_php_sandbox, the switch for a machine's PHP fence, is gone
 * @version 1.205 - no_backup_word(): why a server's own backups cannot be listed or deleted, in plain words;
 *                  a database update is refused for a server its site moved away from
 * @version 1.204 - build_php_sandbox_status and build_php_sandbox: the state of a machine's PHP fence, and its off
 *   switch (agent 1.155.0)
 * @version 1.203 - build_top_processes: what is using a machine's processor and memory, and what its kernel killed
 *                  for memory (agent 1.153.0); takes nothing, asks no leave of the owner's log-access switch
 * @version 1.202 - build_kernel_module: whether one named kernel module is loaded on a machine and what holds it
 *                  (agent 1.152.0), asking no leave of the owner's log-access switch
 * @version 1.201 - build_request_publish, build_rollout_status (agent 1.151.0): a management node in its manager's
 *                 rollout republishes and rolls out to its own nodes (specs/release_from_one_page.md WP4)
 * @version 1.200 - build_package_signatures (agent 1.150.11): what a site's signature check says of its core and of each
 *                 plugin and theme folder, a verdict word each
 * @version 1.199 - build_disable_root_login, its primitive form and disable_root_login_refusal are gone: no agent word
 *                 turns root login off (specs/remove_emergency_root_access.md)
 * @version 1.198 - SITE_LOG_FILES reads the agent's own log file (agent, agent 1.150.9): where the agent runs in a site container; a host answers that it is in the journal
 * @version 1.197 - reset_failed_unit clears the cloud-init units too (CLEAR_ONLY_UNITS, clearable_units_for), from agent 1.150.7; their journals are not read
 * @version 1.196 - build_vault_unlocker_counts (agent 1.150.4): how the site's vaults are opened, as counts; no parameters
 * @version 1.195 - build_update_database (agent 1.150.3): the site's schema pass alone, refused for a machine with no site, a copy and a site being switched over
 * @version 1.194 - build_site_validations (agent 1.150.2): the site's settings checks, a status and a reason word
 *                 each (specs/site_validations_report.md WP4)
 * @version 1.193 - log_table_tail takes table=installs, the site's install history, from agent 1.149.4 (LOG_INSTALLS_AGENT)
 * @version 1.192 - build_unit_journal takes a window (ago_minutes, window_minutes) and a count of one compiled
 *   marker (UNIT_JOURNAL_COUNT_MARKERS), from agent 1.149.4 (UNIT_JOURNAL_WINDOW_MIN_AGENT_VERSION)
 * @version 1.191 - build_data_root_recipient refuses an agent older than 1.149.4 by name: it has the word and
 *   takes only a shorter key
 * @version 1.190 - a verify and an offloaded-files restore link each epoch's current envelope in backup
 *                  storage (shelf_object_signer), as a backup run's links do; they followed the run's
 *                  index, which a manager run written after a key change did not fill in. Current is
 *                  the one re-sealed to the node's recovery key on record, else the newest
 * @version 1.189 - build_apply_update refuses a site that has a copy: a release left the copy unusable
 * @version 1.188 - build_managed_domain_prepare refuses a dormant copy here, not at the node
 * @version 1.187 - the agents that cannot move a quiet site's backup data are a range (1.117.0 up to 1.148.0), not
 *                  everything below 1.148.0: quiet_transfer_agent_ok(); QUIET_TRANSFER_FIXED_RELEASE names the first
 *                  release that carries a fixed agent
 * @version 1.186 - release notes are measured in bytes, as the node measures them (PUBLISH_NOTES_MAX_BYTES):
 *                  assert_publish_notes_fit refuses longer ones before a job is made; fit_publish_notes cuts a draft
 * @version 1.185 - build_copy_stage, and build_site_quiet on, refuse an agent older than
 *                  QUIET_TRANSFER_MIN_AGENT_VERSION: a quiet site's firewall refuses its web user, and only an agent
 *                  from that version carries the transfer itself, so an older one's download or final backup fails
 * @version 1.184 - build_publish_upgrade refuses any node but this management node itself: a management node
 *                 upgrades another node but does not publish for it
 * @version 1.183 - build_follow_plane_upgrade_source: a site takes its releases from this plane (agent 1.143.0)
 * @version 1.183 - SITE_LOG_FILES reads the list of scripts root ran that are not its own tools (root_scripts,
 *                 agent 1.146.0, a per-value floor; specs/root_loads_no_plugin_class.md WP5)
 * @version 1.182 - build_install_node, build_retire_install_password and keep_root_login_flag are gone: a server
 *                 installs itself from its first boot (SiteRolloutPayload, specs/server_rollouts.md D9); disable_root_login
 *                 is refused only for a site in a container
 * @version 1.181 - log_table_tail reads the mailbox log's hourly counts and filed reports (agent 1.141.0)
 * @version 1.180 - build_log_table_tail takes older_than_hours and reads the outbox (agent 1.139.0,
 *                specs/agent_words_outbox_email_window.md WP1, WP2)
 * @version 1.179 - build_mail_log_summary: what the site's Postfix did with its mail, compiled counts (agent 1.136.0,
 *                specs/mailbox_diagnosis_words.md WP3)
 * @version 1.178 - a bare-metal install whose install.sh signs root in to PostgreSQL by peer is handed no postgres password
 *                 and needs no /root/.joinery_postgres_password (specs/postgres_superuser_peer_auth.md)
 * @version 1.177 - build_hosted_ai_settings: a site's AI credit key, one value, to an agent of 1.135.0 or later (specs/hosted_ai_credit.md)
 * @version 1.176 - build_quiet_check: whether anyone is busy on the machine, before a reboot when it is quiet
 *                (specs/automatic_reboot_when_quiet.md WP1)
 * @version 1.175 - build_unban_address reads the jail name as given: one with a line break or space around it is refused
 * @version 1.174 - SITE_LOG_FILES reads the dev box's follow_main pull log (agent 1.131.0, a per-value floor)
 * @version 1.173 - build_unban_address: lift one fail2ban ban on a node, a jail name and an IPv4 or IPv6 address (agent 1.131.0)
 * @version 1.172 - FILE_HEAD_FILES reads Apache's joinery-http2.conf (apache_http2, agent 1.130.0)
 * @version 1.171 - build_log_table_tail reads the site's error table (table errors, agent 1.127.0) and narrows it to one
 *                kind of error: script policy refusals, database errors, exceptions
 * @version 1.170 - build_decommission_node takes decommission_held_site (agent 1.123.0) for a held Starter site
 *                 marked ready to remove: the host's own hold stands in for the approval (hosting_paid_launch B1)
 * @version 1.169 - build_mail_test_send: one fixed test message to the probe mailbox (operate)
 * @version 1.168 - build_mailbox_status: spam_learning_status widened to one hosted domain's Setup rows, flags and DNS
 * @version 1.167 - SITE_LOG_COUNT_MARKERS: dkim_unsigned, authoritative_dns_fallback, dns_reconciler_failed; the
 *                  word counts the scheduled-task log too
 * @version 1.166 - hosted_mail_settings carries dkim_key_name to an agent of 1.120.0 or later (HOSTED_MAIL_KEY_NAME_AGENT, B7)
 * @version 1.165 - a node whose vault host checks are unmet shows amber (security_weak_spots_2026_11 WP3)
 * @version 1.164 - install_node in bare mode with starter_host installs the docker host with --site-engine --multi-tenant
 * @version 1.163 - build_site_create (agent 1.119.0): a new live Starter site as a container on its host, its
 *                  admin password a slot opened at hand-out, its limits required; never a dormant copy
 * @version 1.162 - hosted_mail_settings carries a test site's trap (test_recipient), only to agent 1.118.0+
 * @version 1.161 - this site's own publish is offered and built only where it publishes releases (SmPublishing)
 * @version 1.160 - log_table_tail takes event and hours (agent 1.113.0, sent only to agents that have them), up to
 *   LOG_EVENT_MAX_COUNT rows for an event read (specs/agent_event_log_filter.md)
 * @version 1.159 - both copy floors at 0.8.580, the first release signed by the rotated release key
 * @version 1.158 - build_unseal_hold (agent 1.112.0): the sentinel's drop and hold, no parameters; install_unseal_daemon.sh
 *                  on RUN_INSTALLER_CORE
 * @version 1.157 - build_never_do_check (agent 1.106.0): the never-do list, no parameters
 * @version 1.156 - build_v1_census removed with the v1 code (v1_key_retirement WP2)
 * @version 1.155 - build_v1_census (agent 1.103.0): what a site still holds on an old X25519 key, no parameters; TEMPORARY (v1_key_retirement)
 * @version 1.154 - build_site_converger: no machine log-switch check, the site's own switch decides (agent 1.102.0);
 *                 log_access_refusal names a machine with no site rather than a site's switch (machine_has_no_site:
 *                 no web root); unit_journal_readable_units_for: no gateway journal on a machine with no site
 * @version 1.153 - relay_status (agent 1.101.0): this site's view of its mail relay, no parameters
 * @version 1.152 - build_largest_files (agent 1.100.0): a site's biggest files by name, behind the log switch
 * @version 1.151 - data_root_recipient and install_node take an X-Wing recovery key (1216 bytes); a copy_take_key request carries a v2 box;
 *                 copy_export carries the copy's X-Wing key and its agent key's signature, and refuses without them (post_quantum_sealing WP3)
 * @version 1.150 - build_site_converger (agent 1.98.0): whether one site container's converger is running, read by its machine
 * @version 1.149 - unit_journal and reset_failed_unit take joinery-host-converger, per value from agent 1.97.0
 *                  (unit_journal_units_for): its journal is the only record of
 *                  which installer failed a run on a host with a data root
 * @version 1.148 - build_data_root_provider_layer (agent 1.96.0): the machine is told the provider's own disk
 *                 encryption under it, enabled or disabled (specs/site_copy_final_test.md E2, B114)
 * @version 1.147 - a copy's install passes --keep-root-login only to a release that knows it (keep_root_login_flag,
 *                 KEEP_ROOT_LOGIN_MIN_VERSION 0.8.535), and both copy floors are COPY_INSTALL_MIN_VERSION 0.8.497, the
 *                 first install.sh that takes every other option a copy's install passes (B115)
 * @version 1.146 - disable_root_login_refusal: a Docker host's own node (whose placement record names it) is the machine,
 *                 not a container; container_node_host() says which (live check 2026-10-25)
 * @version 1.145 - build_disable_root_login (agent 1.95.0): root SSH login off for good on a machine through its own
 *                 agent; refused on a container node (named its host's node) and while this management node still
 *                 logs in with the install password (specs/implemented/beta_break_glass_root_access.md 5.3)
 * @version 1.144 - the node's API secret is read sealed (ManagedNode::api_secret_key()): the probe, the status fetch
 *                 and has_api_creds(), where a secret that no longer opens counts as none
 * @version 1.143 - build_install_node: beta_root_access passes --beta-root-access to a fresh install's install.sh site, so
 *                 the site offers its owner the emergency root access checkbox (beta_break_glass_root_access 4.1)
 * @version 1.142 - build_install_node passes --keep-root-login to install.sh docker and server, which turn root SSH
 *                 login off by default (specs/implemented/beta_break_glass_root_access.md section 2)
 * @version 1.141 - net_health and web_workers (agent 1.93.0, specs/slow_request_diagnosis_words.md WP2/WP3):
 *                 two reads that take nothing. net_health is asked of a container site's host, never of
 *                 the container (its network is not where an edge connects). site_log offers the access
 *                 log as the node's compiled shape (method, path with unsafe segments cut, status, bytes,
 *                 duration), per value from agent 1.93.0 (SITE_LOG_ACCESS_MIN_AGENT_VERSION)
 * @version 1.140 - build_copy_probes() refuses a container site's own node and names its host: inside the
 *                 container the probes see no engine and misread its database as listening nowhere
 * @version 1.139 - build_site_log_count(): the site_log_count word (agent 1.92.0), counts of compiled problem
 *                 markers in the error log since a time, with how far back the read reached
 * @version 1.138 - build_site_certificate_stage(): a container site's certificate staged inside it for its copy's export
 *                 (agent 1.91.0+, the site_certificate_stage word), and cleared after
 * @version 1.137 - build_refresh_site_containers(): the refresh_site_containers word (agent 1.88.0+), a container
 *                  host's nightly replacement of its site containers started now (fleet_security_patching WP4)
 * @version 1.136 - build_install_security_updates(): the install_security_updates word (agent 1.87.0+), the nightly
 *                  security updates installed now, so a fix for a hole being attacked need not wait for the morning run
 * @version 1.135 - build_site_state_report(): the site_state_report word (agent 1.86.0+), what every site state
 *                  directory on the machine holds, so a kept copy's leftover records can be seen
 * @version 1.134 - build_copy_probes(): the copy_probes word (agent 1.84.2+), a site's walls proven by acting as it
 * @version 1.133 - a forward's or trust's address is refused in shared, protocol, benchmarking and reserved IPv4
 *                  space too (NOT_PUBLIC_V4)
 * @version 1.132 - is_cloudflare_domain reads the one Cloudflare range list (SessionControl::cloudflare_edge_ranges)
 *                over A and AAAA records, matched by IpAddress::inPrefix; its own fetched and baked list is gone
 * @version 1.131 - build_site_quiet_forward, build_site_quiet_host_forward and build_trust_forwarder: a frozen site
 *                 forwards its visitors to its copy while a DNS switch settles, and the copy's machine believes
 *                 its X-Forwarded-For (specs/site_copy_anything_to_anything.md D1), from FORWARD_MIN_AGENT_VERSION
 * @version 1.130 - objects_missing goes as two flat parameters the agent declares (objects_missing_space and
 *                 the list objects_missing), only to an agent at BACKUP_RUN_MISSING_MIN_AGENT_VERSION or newer
 *                 (an older one refused the whole run), and a page of it that fits in the job
 * @version 1.130 - build_copy_export asks for the site's backup history when the source and the copy both carry it
 *                  (COPY_HISTORY_MIN_AGENT_VERSION), so the site's backups from before a switch restore on the copy (B20)
 * @version 1.129 - a backup run carries objects_missing from the scheduler: the locations its space's listing proved
 *                 absent, for the node to store again (FleetBackupRetention::check_shelf())
 * @version 1.128 - build_recreate_site: a host replaces one site's container on a fresh image of its current base
 *                 (agent word recreate_site; specs/multi_tenant_host_hardening.md D9)
 * @version 1.127 - the old machine of a switch-over is removed only through a host agent from 1.80.0, the first whose
 *                  proof covers a container held stopped (site_container_engine B29); an older one is named, to update
 * @version 1.126 - copy_stage takes vouched_seq: that run's own manifest is sent (a version-3 chain keeps one per
 *                  run), not the newest, which names runs nobody vouched for to the copy (B20)
 * @version 1.125 - build_repair_release_files: every deployment file that differs from the signed release put
 *                  back in one word (agent 1.79.0, specs/release_file_repair_by_hash.md)
 * @version 1.124 - build_site_install, build_site_quiet_host and build_discard_copy: a dormant copy installed
 *                  as a container on a host from its source's verified release, the host's half of a site
 *                  container's quiet state for a switch-over, and a dormant copy removed from its host
 *                  (specs/site_container_engine.md D9)
 * @version 1.123 - listening_sockets, container_inventory, spam_learning_status and reboot_machine (agent 1.76.0,
 *                  the running list of specs/agent_recipes_and_vocabulary.md); reboot_refusal() names what the node
 *                  would refuse before a reboot is queued
 * @version 1.122 - COPY_SOURCE_MIN_VERSION is BROKER_MIN_CORE_VERSION's 0.8.472: a copy run backs the source up
 *                  through this management node's backup broker first (B53)
 * @version 1.121 - run_installer may name host_swap.sh (agent 1.75.2)
 * @version 1.120 - install_node fetches its release, and names its upgrade server, from ReleaseStream: this plane
 *                  when it serves releases, else this plane's own upgrade source (B38: a management node built
 *                  from a release serves none, and its servers came up with no themes or plugins)
 * @version 1.119 - joinery-mail-gateway may be restarted and its journal read (agent 1.74.0)
 * @version 1.118 - build_data_root_rekey: re-encrypt a data root under a new volume key (D8)
 * @version 1.117 - build_install_node: encrypted_data_root with recovery_public_key passes install.sh docker / server
 *                  --encrypted-data-root --recovery-public-key=KEY (hosted_data_promise_disk_encryption D1a, D2)
 * @version 1.116 - build_data_root_enrol (encrypted data root escrow, WP2); fetch_status_via_api reads a locked
 *                  machine (503, X-Joinery-Locked) as reason locked; locked shows as a red dot
 * @version 1.115 - build_upgrade_preflight / build_restore_release_file: the two words of specs/release_file_repair.md
 * @version 1.114 - build_data_root_migrate: move a host's data onto its data root (one_data_root WP4), never
 *                  addressed to a site container, whose data is its volumes on its host
 * @version 1.113 - build_copy_take_key sends manifest_url, the copy's own read of the backup at its provider; a copy
 *                  whose agent predates COPY_TAKE_KEY_MIN_AGENT_VERSION is refused; COPY_KEY_DATE_MIN_VERSION
 *                  (specs/storage_targets.md F7)
 * @version 1.112 - a node on a core older than LOCK_MIN_CORE_VERSION is refused a backup or re-upload to a space whose target
 *                  locks (specs/storage_targets.md F8)
 * @version 1.111 - build_move_to_plane: ask another management node to adopt this node's machine (agent 1.67.0),
 *                  under this node's slug; the machine stays here until that is approved
 * @version 1.110 - an install carrying the buyer's admin password exports JOINERY_ADMIN_PASSWORD_SHOWN=1: the plane's
 *                  password is shown on a page, so the site asks for a new one at first sign-in
 * @version 1.109 - a backup run and a re-upload carry a broker run in the credential slot (__SM_BROKER_<space>_<kind>__),
 *                  never a bucket key, and are refused for a node below BROKER_MIN_CORE_VERSION; a chain job
 *                  signs the chain's newest manifest and none of its older run manifests (specs/storage_targets.md WP5)
 * @version 1.108 - build_retire_install_password writes every root key (the last line of the list had no
 *                 newline and `read` dropped it: a single key was never written) and fails unless each is on root
 * @version 1.107 - a node's backups are in its storage spaces (specs/storage_targets.md WP4): new backups and
 *                  uploads go to its active space, its folder there as the space names it; downloads, staging,
 *                  verify and object restore read the space a backup is in (space_id, the active one when
 *                  absent); node_space(), write_space()
 * @version 1.106 - get_target() is the target a node names, switched on or off, for reads; write_target() is
 *                  that target only while switched on, for new backups; nothing is inferred from the enabled
 *                  targets (specs/storage_targets.md R6); comments name S3Signer::list()
 * @version 1.105 - get_target() never returns a soft-deleted target, named or not
 * @version 1.104 - build_retire_install_password($node, $root_keys): root login is off (PermitRootLogin no) unless keys are
 *                 given, which are put in root's authorized_keys and keep key login (specs/site_copy.md WP15)
 * @version 1.103 - build_site_limits: change a site's memory, CPU ceiling and disk allowance on its
 *                  host without a rebuild (multi_tenant_docker_hosts WP6)
 * @version 1.102 - install_node refuses a one-letter site name: Docker takes no such container name
 * @version 1.101 - build_outbound_limits: turn a machine's outbound limits on or off, or set their figures,
 *                  the machine's or one container site's (agent 1.62.0, node_outbound_and_transfer WP5)
 * @version 1.100 - build_decommission_node refuses a container another live site row on the same
 *                 host (or on no recorded host) names, compared without case or spaces: the
 *                 container name is editable on a row, so a retired row must not reach a live
 *                 site's container; the site name must start with a letter or digit, as
 *                 remove_account.sh requires
 * @version 1.99 - build_suspended_page: a site's suspended page on its host's proxy (agent 1.61.0,
 *                 multi_tenant_docker_hosts WP8)
 * @version 1.98 - install_state_color: a site held stopped is grey (multi_tenant_docker_hosts WP7)
 * @version 1.97 - COPY_KEY_LOOK_MIN_VERSION: the first release whose copy answers the key look path;
 *                 build_hold_container: a switch-over's old container stopped and kept stopped on its host
 * @version 1.96 - build_moved_site_reach: a probe on the NEW server of a switch-over, fetched over the domain;
 *                 build_decommission_node removes the old machine only after a fresh one came back;
 *                 build_remove_site_certificate (agent 1.59.0) removes the certificate a removed old container left
 * @version 1.95 - FILE_HEAD_FILES (agent 1.57.0) reads rspamd's signing, rbl and options files; opendkim.conf,
 *                 opendmarc.conf and redis.conf no longer exist on any box
 * @version 1.94 - FILE_HEAD_FILES labels opendkim.conf and opendmarc.conf as absent on a box where rspamd
 *                 checks mail alone
 * @version 1.93 - build_moved_site_check (agent 1.56.0): the host runs decommission_moved_site's proof and
 *                 removes nothing, so the old machine's page can say where its domain goes
 * @version 1.92 - build_decommission_node routes the old machine of a switch-over (state retired) to
 *                 decommission_moved_site (agent 1.55.0): the host's proof that the domain left stands in
 *                 for the approval its unreachable page would ask (site_copy.md WP14)
 * @version 1.91 - COPY_FROM_BACKUPS_MIN_VERSION: a copy from backups needs the release with the copy's key page
 * @version 1.90 - build_copy_look / build_copy_take_key (agent 1.54.0): a copy from backups, its key taken
 *                 with the recovery key on the copy's own page (site_copy.md WP10)
 * @version 1.89 - the rspamd_classifier_bayes and rspamd_redis descriptions say what each file means now
 *   that spam learning is in the app (an absent redis.conf is the expected answer)
 * @version 1.88 - build_copy_vouch / build_copy_take_vouch (agent 1.53.0): the switch-over's final copy is a
 *                 signed vouch for the newest manifest, no secret and no approval (site_copy.md B44)
 * @version 1.87 - Clone is retired (site_copy.md WP9): build_clone_export_arm, mint_clone_export_key and
 *                 build_install_node's from_backup mode are gone; a site on a new machine is a site copy
 * @version 1.86 - site copy WP8: build_install_node mode 'copy' (a dormant install at the source's release, fetched
 *                 with latest_release?version=, --dormant --copy-of --copy-of-key); build_take_node_id (agent 1.50.0);
 *                 COPY_SOURCE_MIN_VERSION
 * @version 1.85 - build_copy_export / build_copy_import / build_copy_stage (agent 1.49.0): the source seals its
 *                 chain key, certificate and DKIM keys to its copy under its owner's approval, the copy opens
 *                 them, and stages its source's chain under the source's slug (site_copy.md WP4); chain links
 *                 for a copy row are signed on the node its backups belong to (ManagedNode::backup_node_of)
 * @version 1.84 - build_site_census / build_site_census_primitive (agent 1.48.0): count a site's rows, files
 *                 and sealed secrets, for checking a copy against its source (site_copy.md WP3)
 * @version 1.83 - build_copy_restore / build_copy_restore_primitive (agent 1.47.0): apply a staged chain of
 *                 the site a dormant copy is a copy of, with that site's secret key (site_copy.md WP2)
 * @version 1.82 - install_state_color(): one colour map for the status dot and the fleet badge
 * @version 1.81 - build_site_quiet / build_site_quiet_primitive (agent 1.46.0): freeze a site for a
 *                 switch-over, or let it run again (site_copy.md WP5)
 * @version 1.80 - status_color_for_node(): a node in an install state is blue, a retired source grey
 *                 (ManagedNode::is_operational())
 * @version 1.79 - shelf_newest_run() counts a run by any artifact kind BackupChain names, so a run carrying
 *                only code, data and a database is not missed
 * @version 1.78 - stage_chain and verify_backup carry a whole long chain's links (agent 1.45.0: CHAIN_LINKS_MAX
 *                 under CHAIN_PARAMS_BYTES); a chain past that fails at build. The size check moved out of
 *                 sign_chain_links into the two builders that send the links (restore_objects sends none of
 *                 them, and was refused for a long chain it never had to describe)
 * @version 1.77 - build_install_node: a clone's export key rides the bootstrap's stdin (step stdin names
 *                'clone_key' after 'admin_password') into JOINERY_CLONE_KEY; the command carries only
 *                --clone-from (B7)
 * @version 1.76 - WP6 of specs/agent_recipes_and_vocabulary.md: PRIMITIVE_MIN_AGENT_VERSION and the
 *                 no-vocabulary fallback are deleted; AgentVocabulary::FLOOR decides, a node below it is
 *                 offered apply_update only, and every refusal for a missing word is the one standard
 *                 "needs a newer agent" sentence. New builders: restart_unit, restart_container,
 *                 run_installer, file_head, schema_probe. The per-value floors the new one passes are
 *                 deleted too: SITE_LOG_POSTGRES_MIN_AGENT_VERSION, BACKUP_RUN_OBJECTS_ and
 *                 VERIFY_BACKUP_OBJECTS_MIN_AGENT_VERSION (all below 1.43.0).
 * @version 1.75 - plugin_checks_failing(): a plugin check the node reports as not passing
 *                 (plugin_checks, the node's recorded fleet_report checks) fails the node's badge
 * @version 1.74 - reset_failed_unit (agent 1.41.0): the Clear beside a failed unit, the same compiled
 *                 unit list as unit_journal, operate, no log-access check (it reads nothing)
 * @version 1.73 - site_log offers the PostgreSQL cluster log (agent 1.40.0): the database is the only
 *                 thing on a node that records a connection dying or a write being refused, and
 *                 nothing else read it. The floor is per VALUE (SITE_LOG_POSTGRES_MIN_AGENT_VERSION,
 *                 site_log_files_for) because an older agent refuses the value, not the word
 * @version 1.72 - unit_journal / disk_usage: the two observe words of
 *                 specs/disk_headroom_and_unit_diagnosis.md (agent 1.39.0). unit_journal answers "why"
 *                 about a failed unit the Host card already names, from a compiled list mirrored here;
 *                 disk_usage answers "with what" about a disk that is filling, and takes nothing
 * @version 1.71 - restore_objects: bring a run's offloaded files home from the manager-profile backup storage, paged
 *                 (specs/implemented/backup_offloaded_files.md § Restore). build_restore_objects signs the run's
 *                 index and, on a page job, a page of object links with the envelopes of their epochs,
 *                 filled to the job's byte ceiling (FleetObjectRestore::page); a survey carries the
 *                 index alone. PRIMITIVE_MIN_AGENT_VERSION['restore_objects'] is the agent floor.
 * @version 1.70.1 - shelf_run_index() takes the newest run from the highest run number in backup storage, not
 *                   the highest-numbered index: a newest run made before the agent carried offloaded
 *                   files has no index, and an older run's links for it would be refused on the node
 * @version 1.70 - verify_backup carries the offloaded-files links to a node whose agent accepts them
 *                 (VERIFY_BACKUP_OBJECTS_MIN_AGENT_VERSION): the run's index is read from backup storage, a
 *                 link is signed per epoch envelope it names, and a rehearsal's request also carries
 *                 the sample (specs/implemented/backup_offloaded_files.md § Verification)
 * @version 1.69 - services joins the hosting states the banner renders (one list in four places)
 * @version 1.68 - backup_run carries the object store to a node whose agent accepts it
 *                 (BACKUP_RUN_OBJECTS_MIN_AGENT_VERSION): objects, a signed link to the newest index
 *                 in the manager-profile backup storage, and a signed link per epoch envelope — from the
 *                 listing the scheduler already took, or one taken here for a run started by hand
 *                 (specs/implemented/backup_offloaded_files.md § Rollout)
 * @version 1.67 - the management-node fact is read at poll (mgn_agent_server_manager) before check_status
 * @version 1.66 - can_publish_release / build_publish_upgrade: a publish is offered to, and built for, a
 *                 node that reports itself a management node (server_manager_active), not to every
 *                 agent that compiles the primitive in
 * @version 1.65 - site_log / log_table_tail: the two log words of specs/agent_log_access.md (agent 1.35.0).
 *                Closed choices mirrored here (SITE_LOG_FILES, LOG_TABLES) so a bad pick fails on the
 *                plane with a message; the node validates again and refuses when its owner's switch is off
 * @version 1.64 - agent_report / agent_converge: the two words of recipe agent_supervision
 *                 (agent 1.34.0) are addressable from the plane like host_report / host_converge,
 *                 so the vocabulary parity the agent ships is the vocabulary the plane can dispatch
 * @version 1.63 - build_apply_update refuses a node that hosts no site (ManagedNode::hosts_site): a
 *                 machine in machine posture has no release to apply and its agent updates itself
 *                 from this plane; the Docker host was being sent one (2026-09-15)
 * @version 1.62 - host_converge: run host_housekeeping.sh (fail2ban and the host's daily housekeeping)
 *                 through the host runner's single-installer mode, the first operate word of
 *                 specs/agent_tier1_recipes.md. Primitive only, no parameters; the installer name is a
 *                 constant compiled into the agent, never a value this plane sends
 * @version 1.61 - host_report: the machine as one bounded object (units, jails, sshd posture, an SSH
 *                 auth-failure count, disk, memory, reboot-required, unattended-upgrades), the first
 *                 observe word of specs/agent_tier1_recipes.md. Primitive only, no parameters, refused
 *                 on a node whose reported vocabulary lacks it
 * @version 1.60 - verify_backup joins the primitive transport: build_verify_backup signs the same link
 *                 set as stage_chain (the signing body is sign_chain_links, shared by both) and adds a
 *                 level of 2 or 3; the node stages the set and proves it recoverable without a restore
 * @version 1.59 - retire_install_password reads sshd -T once and tests it without a pipe: under pipefail
 *                 `sshd -T | grep -q` returned 141 and a retired box read as still accepting passwords
 * @version 1.58 - a failed retire_install_password prints the effective sshd auth settings and every file that sets them
 * @version 1.57 - the fleet_enroll guard names the address it rejected
 * @version 1.56 - the api transport is gone with the agent's local queue, which was its only
 *                 executor: build_check_status_api, build_list_backups_api and has_api() are
 *                 deleted, and 'api' is no longer a transport can_run() will offer. The
 *                 management API itself stays — this plane still probes /health and refreshes
 *                 node status over it (specs/agent_local_queue_retirement.md, WP4).
 * @version 1.55 - build_publish_upgrade is a primitive of the management node's OWN agent: the
 *                 plane pairs to itself and the Publish form dispatches to that node. The local
 *                 step that ran the publisher out of the plane-local queue is gone
 *                 (specs/agent_local_queue_retirement.md, G1).
 * @version 1.56 - build_retire_install_password writes sshd drop-in config itself instead of running
 *                 install.sh host-harden, which no longer exists: the retire job is the only thing that
 *                 turns password login off, and it needs no release on the machine to do it
 * @version 1.54 - build_retire_install_password: the bootstrap's closing session, once every agent the
 *                 install put on the machine is admitted — host-harden --agent-managed over the sealed
 *                 password, so the machine stops accepting it (specs/keyless_provisioning.md WP2)
 * @version 1.53 - the bootstrap passes --upgrade-server=<this plane> with the site install, so the core
 *                 overlay, the downloads, upgrade_source and the container's agent all come from the plane
 *                 whose release the box fetched (found live: the default overlaid getjoinery.com's core and
 *                 agent, and that agent refused this plane's signed manifest for good)
 * @version 1.52 - review fixes: the release lands under /opt/joinery-install (not /tmp, which Ubuntu empties
 *                 at boot); the bare-metal prerequisite block has no password harvest and cannot mask
 *                 a failed password generation under set -e
 * @version 1.53 - the hosted tier's two compiled-names settings writers: build_hosted_mail_settings
 *                 (the nine mail names) and build_hosted_plan_notice (the five banner names). No
 *                 general settings writer exists — one was built for this feature and removed,
 *                 because a primitive that can NAME a setting can redirect any managed site's mail
 * @version 1.52 - build_install_node names the buyer's address (--admin-email) and declares that the
 *                 bootstrap session's stdin carries the site admin account's first password, so a
 *                 provisioned site is one its buyer can log into (specs/hosted_trial_provisioning.md B1)
 * @version 1.51 - SSH is one bootstrap, run once (specs/ssh_single_bootstrap.md): build_install_node is
 *                 one remote command (fetch, docker + host agent, site with the universal vhost; a clone
 *                 pulls over HTTPS with --clone-from); build_provision_ssl, proto_patch_cmd,
 *                 build_enable_agent, build_discover_nodes, ssh_prefix and the sudo/credential helpers
 *                 are gone; provision_certificate resolves a container's HOST as issuer
 *                 (certificate_issuer_for); clone_export_arm and fleet_enroll are compiled-names primitives
 * @version 1.50 - decommission crosses to the channel: build_decommission_node routes ONE
 *                 destructive primitive (decommission_site) to the Docker HOST's own paired
 *                 agent, or refuses naming the fix; the scp/ssh teardown bodies are deleted.
 *                 The victim approves its own removal on its own admin (docker_host_agent.md)
 * @version 1.49 - the last SSH fallbacks behind primitive-routed ops are gone: upload_backup and
 *                 delete_backup route primitive or refuse, and upload_step /
 *                 build_node_uploader_script / strip_php_tags go with them
 * @version 1.48 - the dead SSH surface comes out: build_backup_database and build_backup_project
 *                 (superseded by backup_run), the SSH step composition behind the three restore
 *                 builders (every restore travels as a primitive), build_list_backups_ssh, and the
 *                 helpers only those paths used
 * @version 1.47 - managed domains cross to the channel: build_managed_domain_prepare and
 *                 build_managed_domain_notice, both primitive-only with no SSH sibling
 * @version 1.47 - install_report: how a node's first-boot install went, read off the logs the
 *                 install left on the machine (observe primitive, 1.23.0). No SSH sibling.
 * @version 1.46 - check_status routes primitive -> api -> probe; build_check_status_ssh deleted.
 *                 A machine with no agent and no site reports itself over HTTP instead of
 *                 being read over a shell
 * @version 1.45 - the three restore operations gain primitive builders so the plane can address
 *                 what the agent ships, and a destructive-class gate keeps them OFF the primitive
 *                 transport: node_can_dispatch_destructive() is false until a node-verified
 *                 approval verifier exists, so live restore stays on SSH
 * @version 1.45 - the relay job builders are gone (specs/relay_without_a_shell.md WP4): a relay is
 *                 born from first-boot user-data and reached only through its own API; no job
 *                 ever runs on one
 * @version 1.44 - relay provision pre-flight tarred bin/ for the SSH-era relay build
 * @version 1.43 - has_primitive asks the NODE what it can do: the vocabulary an agent reports on
 *                 every claim decides routing, and PRIMITIVE_MIN_AGENT_VERSION stays as the
 *                 fallback for agents that predate the report (1.10.0 and earlier)
 * @version 1.42 - has_primitive gates on the agent version that introduced the primitive, so the
 *                 upgrade delivering a new agent is never dispatched as a primitive the fielded
 *                 agent does not ship (nine refusals on the 0.8.352 rollout)
 * @version 1.41 - apply_update crosses the agent channel: build_apply_update_primitive, with the
 *                 SSH builder kept behind it until the Phase 3 cutover
 * @version 1.40 - status_color_for_node greys a node whose health figures are stale or undateable,
 *                 off the fold's provenance — the same rule the node detail overview applies
 * @version 1.39 - fetch_status_via_api folds into the stored status instead of replacing it, so a
 *                 dashboard refresh no longer deletes the facts only the agent can see
 * @version 1.38 - upload_backup, delete_backup and run_plugin_installers join the primitive
 *                 transport. upload/delete send a FILENAME, never a path — the node resolves it
 *                 inside its own backup directory. delete_backup is local-only: the SSH cloud
 *                 branch shipped the delete-capable bucket credential to the node, which the
 *                 write-only node key exists to prevent, so cloud deletes stay plane-side.
 *                 run_plugin_installers sends nothing at all.
 * @version 1.37 - restart_agent joins the primitive transport, and is the first operation with
 *                 NO ssh implementation at all: the SSH equivalent is pkill, which is a command,
 *                 so the operation exists only where it is safe. The node refuses unless it can
 *                 prove a supervisor will start it again.
 * @version 1.36 - A1/A3 retirement: build_run_command and both copy_database builders are gone.
 *                 No builder composes an instruction a node executes as text; a database copy is
 *                 backup-on-source then restore-on-target, through the backup target
 * @version 1.35 - backup_run joins the primitive transport: the same config as declared params,
 *                 composed into the engine's stdin ON THE NODE, so no credential enters argv
 * @version 1.34 - list_backups joins the primitive transport: the node reads its own backup
 *                 directory from a compiled-in path, so no glob crosses the wire
 * @version 1.33 - build_enable_agent: turn a node's agent on and optionally have it ask to join,
 *                 over SSH. Exists only while SSH does — Phase 3 takes both
 * @version 1.32 - a connected agent IS the cutover: has_agent_channel() asks only whether the
 *                 node's key is bound (the per-node routing flag is gone — hard cutover, owner-set)
 * @version 1.31 - no builder supplies encryption key material to a node. Backup jobs seal to the
 *                 recovery key the node holds and has proven, read there; a node without one is
 *                 refused at build time with the reason, rather than backed up to a key from here
 * @version 1.30 - the Cloudflare routing probe documents its serving contract:
 *                 the node's /sm-ssl-probe.txt route is what makes the token fetchable
 * @version 1.29 - the publish-upgrade step cds to the running site's web root
 *                 instead of the path of the machine it was written on
 * @version 1.28 - fetch_status_via_api returns the curl errno alongside reason 'transport',
 *                 so a caller can tell an unreachable node from an unresolvable name
 * @version 1.27 - a node that names no backup target falls back to the management
 *                 node's sole enabled one, so a registered node is backed up
 *                 without per-node setup; two or more and it still refuses
 * @version 1.26 - paths and the site URL are cast before parsing, so an unset one
 *                 raises nothing on PHP 8.5
 * @version 1.25 - node-bound backup steps carry __SM_NODE_CREDS_<id>__ when the target holds a
 *                 write-only node credential, so a node is handed a key that can add to backup storage
 *                 but never erase it; the main (delete-capable) credential then stays on the
 *                 management node. With no node credential configured, the main token is emitted
 *                 and nothing changes.
 * @version 1.26 - every restore path reconciles the site to the machine it lands on and proves it
 *                 (identity + served-over-HTTPS gates); the Apache choice is gone, the domain is a
 *                 required parameter, and build_restore_chain() makes the fleet's actual backups —
 *                 incremental chains — restorable from the dashboard for the first time
 * @version 1.24 - build_backup_run(): this management node's own backup of a node, run by the node's
 *                 own engine with the bucket, a write-only credential and the recovery key supplied
 *                 per run and never stored there. Writing a node's own recovery key is retired —
 *                 that slot's custodian is whoever administers the site. Backup jobs now resolve
 *                 their archive against a before-list rather than `ls -t`, and mint their envelope
 *                 at a per-job scratch path, so a concurrent run cannot be sealed or uploaded by
 *                 mistake; a From-Backup install no longer clones the source's site key
 * @version 1.23 - build_run_command(): one ad-hoc command from the node detail Console tab, bounded by
 *                 a closed timeout set rather than by inspecting the command
 * @version 1.21 - build_upload_backup(): push one already-existing backup from the node to its cloud
 *                 target (the per-file Backups tab action), sharing upload_step() with the automatic
 *                 post-backup upload; the step timeout is sized from S3Signer's retry budget
 * @version 1.22 - the docker step also names the host for the plane's pending list (--node-name)
 * @version 1.21 - install_node names this plane (--management-node=URL) on the docker and site
 *                 steps, so a machine it builds asks to join without a human at a terminal
 * @version 1.20 - backup key escrow runs as a management-node step (step_escrow_backup_key) instead of
 *                 inside the web request: node SSH keys are operator-owned, so only the agent can read
 *                 them, and encrypting backups seal the key on their way in
 * @version 1.19 - local backup delete is sudo-prefixed on bare-metal nodes (root-owned /backups files;
 *                 the job runs as user1 there, so a plain rm failed Permission denied)
 * @version 1.18 - status dot reflects uptime for skip-Joinery nodes (a relay's dot follows its TCP/HTTP
 *                 probe, not a status check that is expected to fail; also a general no-data uptime fallback)
 * @version 1.17 - decommission verify: join per-resource checks with '; ' (a space made `fi if`,
 *                 a bash syntax error that exited 2 and failed the verify step)
 * @version 1.16 - build_decommission_node: ship + run the tested remove_account.sh on the host, then
 *                 verify the site is gone (container/volumes/vhost/root all absent)
 * @version 1.15 - retention rm rides the heredoc redirect line (a chain after the terminator is
 *                 swallowed into the uploader's stdin); credentials are placeholder-only (no inline
 *                 fallback); Cloudflare SSL requires a routing probe; one container-port allocator
 * @version 1.15 - the primitive transport joins api/ssh in transports_for(): build_<op>_primitive,
 *                 has_agent_channel()/has_primitive() gating on pairing + the per-node cutover flag,
 *                 and check_status as the first crossed operation
 * @version 1.14 - fingerprint step hashes the key VALUE (matches escrow) + quote-robust for the agent
 * @version 1.13 - P-18: allocate + record + pass the container published port to install.sh (mgn_port no longer diverges)
 * @version 1.12 - is_cloudflare_domain made public (ProvisionPendingSsl P-6 dispatch)
 */

require_once(PathHelper::getIncludePath('includes/DnsResolver.php'));

/**
 * A verify of a standalone backup that was not sent, because the node's agent
 * or its site's release is too old to do one. A class of its own because it is
 * no fault: the weekly pass says it and goes on (FleetBackupRun).
 */
class StandaloneVerifyRefused extends Exception {}

class JobCommandBuilder {

	// ── Transport capability helpers ──
	//
	// Two orthogonal questions:
	//   1. Does the node HAVE the transport configured? (has_ssh)
	//   2. Does the operation HAVE an implementation for a transport? (transports_for)
	// can_run() combines both: this node + this operation ⇒ can the builder build a job?
	//
	// has_api_creds() is NOT one of these any more. A job never travels over the
	// management API: the agent that used to run an `api` step is gone with the
	// local queue, so the only remaining reader of those credentials is this
	// plane making an HTTP call itself — the health probe and the node status
	// refresh. Configured credentials therefore say nothing about what a node
	// can be asked to DO.

	public static function has_api_creds($node) {
		return self::api_creds_problem($node) === null;
	}

	/**
	 * Why this plane may not call the node's management API, or null when it
	 * may: the key pair and the address are there, and the address is one a
	 * secret may be sent to. Asked by every call that sends the key.
	 */
	public static function api_creds_problem($node): ?string {
		if (empty($node->get('mgn_api_public_key')) || $node->api_secret_key() === null || empty($node->get('mgn_site_url'))) {
			return 'API credentials or site URL not configured';
		}
		return ServiceClient::mayCarrySecret((string)$node->get('mgn_site_url')) ? null
			: 'The API key was not sent: the site URL must begin with https://';
	}

	public static function has_ssh($node) {
		return !empty($node->get('mgn_host'))
			&& !empty($node->get('mgn_ssh_user'))
			&& !empty($node->get('mgn_ssh_key_path'));
	}

	/**
	 * Which transports does this operation have an implementation for?
	 * Looks for build_<op>_primitive, build_<op>_probe and build_<op>_ssh methods.
	 *
	 * Order is preference order. The primitive transport comes first because it
	 * is the one where the node decides what it will run
	 * (specs/agent_on_node_architecture.md §3.1). A probe asks the node nothing
	 * and reads what it already publishes. SSH is down to the one bootstrap
	 * session in a machine's life and its closing session.
	 */
	public static function transports_for($operation) {
		$transports = [];
		if (method_exists(static::class, "build_{$operation}_primitive")) {
			$transports[] = 'primitive';
		}
		if (method_exists(static::class, "build_{$operation}_probe")) {
			$transports[] = 'probe';
		}
		if (method_exists(static::class, "build_{$operation}_ssh")) {
			$transports[] = 'ssh';
		}
		return $transports;
	}

	/**
	 * Has this node's agent joined this plane? Connected IS the cutover:
	 * approving the join is the operator's routing decision, and every
	 * operation with a primitive travels the channel from that moment.
	 * Operations without one keep using api/ssh — transports_for() decides
	 * per operation, not per node.
	 */
	public static function has_agent_channel($node) {
		return !empty($node->get('mgn_agent_public_key'));
	}

	/**
	 * The log files site_log may name, and how the plane labels them. A mirror
	 * of the enum compiled into the agent (primitives/observe_site_log.go): the
	 * node refuses anything outside its own list whatever this says, so the
	 * mirror exists only so the picker offers what the node accepts and a bad
	 * value fails here with a message rather than there with a refusal.
	 */
	const SITE_LOG_FILES = [
		'error'                => 'Error log',
		'access'               => 'Access log (method, path, status, duration)',
		'cron_scheduled_tasks' => 'Scheduled tasks log',
		'joinery_ai_worker'    => 'AI worker log',
		'install_executor'     => 'Install executor log',
		'host_converger'       => 'Host converger log',
		'follow_main'          => 'Follow-main pull log (a box that follows git main)',
		'root_scripts'         => 'Scripts root ran that are not its own tools',
		'postgresql'           => 'PostgreSQL cluster log',
		'agent'                => 'The agent\'s own log (a site container; a host keeps it in the journal)',
	];

	/** The unit whose journal holds a site log that a host keeps there, by SITE_LOG_FILES value. */
	const SITE_LOG_JOURNAL_UNITS = [
		'host_converger' => 'joinery-host-converger',
		'agent'          => 'joinery-agent',
	];

	/**
	 * Which of SITE_LOG_FILES this node's agent will answer about: all of them,
	 * on every agent at the version floor (AgentVocabulary::FLOOR).
	 */
	public static function site_log_files_for($node) {
		$files = self::SITE_LOG_FILES;
		$agent = (string)AgentVocabulary::version($node);
		foreach (self::SITE_LOG_VALUE_MIN_AGENT_VERSION as $value => $floor) {
			if ($agent === '' || version_compare($agent, $floor, '<')) {
				unset($files[$value]);
			}
		}
		return $files;
	}

	/**
	 * The access log is a per-VALUE floor, as the PostgreSQL log once was: an
	 * older agent refuses the value, not the word. It returns the node's
	 * compiled shape of each line, never the line.
	 */
	const SITE_LOG_ACCESS_MIN_AGENT_VERSION = '1.93.0';

	/**
	 * Values an older agent refuses, each with the first agent that accepts it.
	 * follow_main is the pull log dev_tools/follow_main.sh writes on a box that
	 * follows git main; anywhere else the node answers present: false.
	 * root_scripts is the list RootEntry keeps in root's directory for the
	 * site: one line per script root started that is not on its list of tools.
	 * agent is the agent's own log file, /var/log/joinery-agent.log, written
	 * where it runs under a site container's keepalive.
	 */
	const SITE_LOG_VALUE_MIN_AGENT_VERSION = [
		'access'      => self::SITE_LOG_ACCESS_MIN_AGENT_VERSION,
		'follow_main' => '1.131.0',
		'root_scripts' => '1.146.0',
		'agent'        => '1.150.9',
	];

	/** The log tables log_table_tail may name; same mirror discipline. */
	const LOG_TABLES = [
		'logins'      => 'Logins',
		'requests'    => 'Request log',
		'events'      => 'Event log',
		'form_errors' => 'Form errors',
		'webhooks'    => 'Webhook log',
		'errors'      => 'Error table',
		'outbox'      => 'Outbox',
		'mailbox_outcomes' => 'Mailbox: messages per hour, domain and outcome',
		'mailbox_reports'  => 'Mailbox: delivery reports filed',
		'installs'    => 'Updates the site ran',
	];

	/**
	 * log_table_tail's error table and its kind words (table=errors only), and
	 * the agent that first has them. An older agent refuses a table or a field
	 * it does not know, so the plane offers neither before this version.
	 */
	const LOG_ERROR_KINDS = [
		'script_policy' => 'Script policy refusals',
		'database'      => 'Database errors',
		'exceptions'    => 'Exceptions',
	];
	const LOG_ERRORS_AGENT = '1.127.0';

	/**
	 * The agent that first reads a window of a log table (older_than_hours)
	 * and the outbox (table=outbox): an older one refuses both, so the plane
	 * neither sends nor offers them before this version
	 * (specs/agent_words_outbox_email_window.md WP1, WP2).
	 */
	const LOG_WINDOW_AGENT = '1.139.0';

	/**
	 * The agent that first reads the mailbox log: hourly counts per receiving
	 * domain and outcome (mailbox_outcomes) and the delivery reports filed
	 * (mailbox_reports); never a message's sender, subject or address.
	 */
	const LOG_MAILBOX_AGENT = '1.141.0';
	const LOG_MAILBOX_TABLES = ['mailbox_outcomes', 'mailbox_reports'];

	/**
	 * The agent that first reads the site's install history (table=installs):
	 * each update it ran, what it ended as and why.
	 */
	const LOG_INSTALLS_AGENT = '1.149.4';

	/** The log tables this node's agent can read: LOG_TABLES less what its agent is too old for. */
	public static function log_tables_for($node) {
		$tables = self::LOG_TABLES;
		if (version_compare(AgentVocabulary::version($node) ?: '0', self::LOG_ERRORS_AGENT, '<')) {
			unset($tables['errors']);
		}
		if (version_compare(AgentVocabulary::version($node) ?: '0', self::LOG_WINDOW_AGENT, '<')) {
			unset($tables['outbox']);
		}
		if (version_compare(AgentVocabulary::version($node) ?: '0', self::LOG_MAILBOX_AGENT, '<')) {
			foreach (self::LOG_MAILBOX_TABLES as $t) { unset($tables[$t]); }
		}
		if (version_compare(AgentVocabulary::version($node) ?: '0', self::LOG_INSTALLS_AGENT, '<')) {
			unset($tables['installs']);
		}
		return $tables;
	}

	/** The most lines or rows either log word returns; the node caps at the same figure. */
	const LOG_MAX_COUNT = 200;

	/**
	 * log_table_tail's event words (table=events only), the most rows an event
	 * read returns, how far back hours reaches, and the agent that first takes
	 * either parameter: an older one refuses a job carrying a field it does not
	 * know, so the plane sends them only from this version on.
	 */
	const LOG_EVENTS = [
		'vault_windows'       => 'Vault windows (opened and closed)',
		'vault_window_opened' => 'Vault windows opened',
		'vault_window_closed' => 'Vault windows closed',
	];
	const LOG_EVENT_MAX_COUNT = 1000;
	const LOG_MAX_HOURS = 168;
	const LOG_FILTER_AGENT = '1.113.0';

	/**
	 * The units unit_journal may be asked about, and how the plane labels them.
	 * A mirror of the enum compiled into the agent
	 * (primitives/observe_unit_journal.go) and of the list in the node's
	 * unit_journal.sh: the node refuses anything outside its own copy whatever
	 * this says, so the mirror exists only so the picker offers what the node
	 * accepts and a bad value fails here with a message rather than there with
	 * a refusal.
	 *
	 * sshd is deliberately absent: that journal is a record of who connected
	 * and from where, which host_report counts and refuses to quote.
	 */
	const UNIT_JOURNAL_UNITS = [
		'fail2ban'            => 'fail2ban',
		'apache2'             => 'Apache',
		'cron'                => 'cron',
		'postgresql'          => 'PostgreSQL',
		'joinery-agent'       => 'Joinery agent',
		'man-db'              => 'man-db (man page index)',
		'unattended-upgrades' => 'Unattended upgrades',
		'logrotate'           => 'logrotate',
		'apt-daily'           => 'apt-daily',
		'apt-daily-upgrade'   => 'apt-daily-upgrade',
		'fstrim'              => 'fstrim',
		'e2scrub_all'         => 'e2scrub_all',
		'joinery-mail-gateway' => 'Mail apps gateway',
		'joinery-host-converger' => 'Host converger',
		'joinery-security-check'   => 'Look for security fixes',
		'joinery-package-fix-auto' => 'Package fix builds',
		'joinery-site-refresh'     => 'Site container refresh',
		'joinery-limits'           => 'Outbound limits',
	];

	/**
	 * Units reset_failed_unit clears and unit_journal never reads (cloud-init's
	 * five stage services on Ubuntu 26.04): a server
	 * this platform made can show a cloud-init unit failed after a power
	 * cycle. A cloud-init journal can hold a generated password and the
	 * authorised keys, so there is no Why? for them. A mirror of
	 * resetFailedOnlyUnits in the agent and CLEAR_ONLY in reset_failed_unit.sh.
	 */
	const CLEAR_ONLY_UNITS = [
		'cloud-init-local'   => 'cloud-init (local stage)',
		'cloud-init-network' => 'cloud-init (network stage)',
		'cloud-init-main'    => 'cloud-init (main)',
		'cloud-config'       => 'cloud-init (config stage)',
		'cloud-final'        => 'cloud-init (final stage)',
	];
	/** An older agent refuses these values, not the word. */
	const CLEAR_ONLY_MIN_AGENT_VERSION = '1.150.7';

	/**
	 * The first agent that knows a unit of UNIT_JOURNAL_UNITS, for the ones
	 * added after the word was: an older agent refuses the value, not the word.
	 */
	const UNIT_JOURNAL_UNIT_MIN_AGENT = [
		'joinery-host-converger'   => '1.97.0',
		'joinery-security-check'   => '1.156.4',
		'joinery-package-fix-auto' => '1.156.4',
		'joinery-site-refresh'     => '1.156.4',
		'joinery-limits'           => '1.156.4',
	];

	/**
	 * What unit_journal can count over a window, and how the plane labels each.
	 * A MIRROR of unitJournalCountMarkers in the agent and of marker_pattern in
	 * the node's unit_journal.sh, where each is a compiled pattern: the answer
	 * is a number, never a line.
	 */
	const UNIT_JOURNAL_COUNT_MARKERS = [
		'not_run'          => 'A root script refused',
		'installer_failed' => 'An installer failed',
		'exit_70'          => 'Exit status 70',
	];

	/** The first agent whose unit_journal takes a window or a count. An older one refuses the keys. */
	const UNIT_JOURNAL_WINDOW_MIN_AGENT_VERSION = '1.149.4';

	/** How far back a window may end and how long a counted one may be (a week), and the longest window lines are read from. */
	const UNIT_JOURNAL_MAX_AGO_MINUTES = 10080;
	const UNIT_JOURNAL_MAX_WINDOW_MINUTES = 60;

	/**
	 * Which of UNIT_JOURNAL_UNITS this node's agent will answer about (and
	 * clear, since reset_failed_unit validates against the same list).
	 */
	public static function unit_journal_units_for($node) {
		$units = self::UNIT_JOURNAL_UNITS;
		$agent = (string)AgentVocabulary::version($node);
		foreach (self::UNIT_JOURNAL_UNIT_MIN_AGENT as $unit => $needs) {
			if ($agent === '' || version_compare($agent, $needs, '<')) {
				unset($units[$unit]);
			}
		}
		return $units;
	}

	/**
	 * The units this node's agent will clear: the ones it answers about, and
	 * the clear-only ones from the agent that knows them.
	 */
	public static function clearable_units_for($node) {
		$units = self::unit_journal_units_for($node);
		$agent = (string)AgentVocabulary::version($node);
		if ($agent !== '' && version_compare($agent, self::CLEAR_ONLY_MIN_AGENT_VERSION, '>=')) {
			$units += self::CLEAR_ONLY_UNITS;
		}
		return $units;
	}

	/**
	 * The units whose journal this node will read: unit_journal_units_for,
	 * less the mail apps gateway on a machine with no site, where that journal
	 * is the container sites' members' sign-ins, which no switch there can
	 * allow (the agent refuses it: unit_journal's SitelessRefuses, agent
	 * 1.102.0). Clearing a failed gateway reads nothing and is not affected.
	 */
	public static function unit_journal_readable_units_for($node) {
		$units = self::unit_journal_units_for($node);
		if (self::machine_has_no_site($node)) {
			unset($units['joinery-mail-gateway']);
		}
		return $units;
	}

	/**
	 * Whether the machine has no Joinery site of its own (a container host):
	 * its agent reports no web root. Not hosts_site(), which is also false for
	 * a site whose checks are skipped.
	 */
	public static function machine_has_no_site($node): bool {
		return trim((string)$node->get('mgn_web_root')) === '';
	}

	/**
	 * The refusal for a unit this node's agent is too old for, or null.
	 */
	private static function unit_too_new_for_agent($node, $unit) {
		if (array_key_exists($unit, self::UNIT_JOURNAL_UNITS) && !array_key_exists($unit, self::unit_journal_units_for($node))) {
			return "Node '{$node->get('mgn_slug')}' cannot name the unit '{$unit}': its agent is "
				. ((string)AgentVocabulary::version($node) ?: 'of an unknown version') . ', and this needs '
				. self::UNIT_JOURNAL_UNIT_MIN_AGENT[$unit] . ' or newer.';
		}
		return null;
	}

	/**
	 * The platform release that carries the decommission approval panel
	 * (the decommission scope of ApprovalChallengePanel, and its settings rows). A victim below this
	 * cannot RENDER the consent it would be asked for, so dispatch refuses
	 * with the fix in the message rather than staging a ceremony into rows no
	 * page reads.
	 */
	const DECOMMISSION_PANEL_MIN_CORE_VERSION = '0.8.357';

	/**
	 * The platform release whose backup engine writes through the management
	 * node's backup broker (specs/storage_targets.md WP5). A node below it
	 * would read the broker slot as a bucket key and fail half way through a
	 * run, so a backup or a re-upload is refused at build with the upgrade
	 * named (owner, 2026-10-09: no node is handed a key while it catches up).
	 * It is the release that ships WP5: if another release goes out first,
	 * this moves to the one that does.
	 */
	const BROKER_MIN_CORE_VERSION = '0.8.472';

	/**
	 * The first core that sends the object-lock headers a broker link signs
	 * (specs/storage_targets.md F8). An older one would be refused by the
	 * provider on every write; it is refused here, naming the upgrade.
	 */
	const LOCK_MIN_CORE_VERSION = '0.8.474';

	/**
	 * The first release whose utils/verify_backup.php reads a standalone
	 * backup. An older one would refuse the request, and that refusal would be
	 * stamped as a failed verify, so it is never sent one.
	 */
	const VERIFY_FILENAME_MIN_CORE_VERSION = '0.8.805';

	/**
	 * The first agent whose copy_take_key reads the backup at its provider
	 * itself (manifest_url, specs/storage_targets.md F7). An older one refuses
	 * the parameter; it is refused here, naming the update.
	 */
	const COPY_TAKE_KEY_MIN_AGENT_VERSION = '1.68.0';

	/**
	 * The first agent whose verify_backup takes a standalone backup, by its
	 * archive's name (filename). An older one refuses the parameter, and a
	 * refused job reads as a failed verify, so it is never sent one.
	 */
	const VERIFY_FILENAME_MIN_AGENT_VERSION = '1.156.3';

	/** The agent that reports its own X-Wing key at poll, which a copy export is sealed to. */
	const COPY_EXPORT_KEM_MIN_AGENT_VERSION = '1.99.0';

	/**
	 * The first agent whose backup_run takes the storage check's missing
	 * objects (objects_missing_space, objects_missing). An older one refuses
	 * any run that names them, so it is not told: the run goes ahead and the
	 * objects stay missing, and the storage check keeps saying so, until its
	 * agent is updated.
	 */
	const BACKUP_RUN_MISSING_MIN_AGENT_VERSION = '1.83.0';

	/**
	 * The first agent whose site_quiet and site_quiet_host forward, and which
	 * has trust_forwarder (specs/site_copy_anything_to_anything.md D1): an older
	 * site_quiet refuses the forward action as a value it does not know.
	 */
	const FORWARD_MIN_AGENT_VERSION = '1.84.0';

	/**
	 * The first release whose forwarding site passes on the test file a
	 * server fetches to see that a name reaches it (_site_state.sh 1.16), so
	 * a copy with no certificate can be issued one through it. Under an older
	 * one the site's address moves first.
	 */
	const FORWARD_REACH_MIN_VERSION = '0.8.808';
	/**
	 * The agents that cannot move a quiet site's backup data: from the first
	 * that ran those steps as the web user (1.117.0, which a quiet site's
	 * firewall refuses) up to the first that carries the transfer itself, as a
	 * proxy on loopback (1.148.0). An older agent ran them as root and a newer
	 * one carries them. Under one in between, a copy's download and a frozen
	 * source's final backup fail with a connection error that names nothing.
	 *
	 * An agent comes with its site's release, and a copy installs its source's
	 * release, so a copy's agent is its source's: QUIET_TRANSFER_FIXED_RELEASE
	 * is the first release that carries a fixed one.
	 */
	const QUIET_TRANSFER_BROKEN_FROM_AGENT_VERSION = '1.117.0';
	const QUIET_TRANSFER_MIN_AGENT_VERSION = '1.148.0';
	const QUIET_TRANSFER_FIXED_RELEASE = '0.8.750';

	/** Whether an agent of this version can move a quiet site's backup data. An unknown version cannot be vouched for. */
	public static function quiet_transfer_agent_ok($version): bool {
		$version = trim((string)$version);
		if ($version === '') {
			return false;
		}
		return version_compare($version, self::QUIET_TRANSFER_BROKEN_FROM_AGENT_VERSION, '<')
			|| version_compare($version, self::QUIET_TRANSFER_MIN_AGENT_VERSION, '>=');
	}
	/** The first agent that knows copy_probes. */
	const COPY_PROBES_MIN_AGENT_VERSION = '1.84.2';

	/**
	 * The first agent whose copy_export hands over the site's backup history
	 * and whose copy_import takes it (B20). Asked for only when the source and
	 * the copy are both at it: an older source refuses the parameter, and an
	 * older copy refuses a bundle carrying anything it does not know.
	 */
	const COPY_HISTORY_MIN_AGENT_VERSION = '1.85.0';

	/** The most missing objects one backup run names (the agent's own limit). */
	const BACKUP_RUN_MISSING_MAX = 2000;

	/**
	 * The first agent whose decommission_moved_site proves a container held
	 * stopped has left its host (site_container_engine B29). A switch-over
	 * holds the old container stopped, and an older agent's proof needs the
	 * container to serve a token, so it refuses every such removal.
	 */
	const MOVED_SITE_HELD_MIN_AGENT_VERSION = '1.80.0';

	/**
	 * The oldest release a site can be copied from (specs/site_copy.md WP8). A
	 * copy installs the source's own release, and what that release's tree
	 * carries is what the copy runs: the dormant install that records the
	 * source's key (install.sh 2.90), restore_chain's --adopt-secret-key, the
	 * converger's quiet gate, and a quiet state that answers the owner's look
	 * from off the machine (_site_state.sh 1.4), 0.8.453 and later. And each
	 * copy run backs the source up first, through this management node's
	 * backup broker (BROKER_MIN_CORE_VERSION), so the copy is of the site as it
	 * is at its release: 0.8.472. And that release's install.sh takes every
	 * option a copy's first boot passes: COPY_INSTALL_MIN_VERSION. And
	 * that release must be signed by a key a new server trusts: 0.8.580, the
	 * first release signed by the release key of the 2026-11-05 rotation
	 * (specs/release_key_rotation.md R8). An older one is signed by a retired
	 * key, which every node refuses.
	 */
	const COPY_SOURCE_MIN_VERSION = '0.8.580';

	/**
	 * The oldest release a site can be copied from its backups (site_copy.md
	 * WP10). The owner types the recovery key on the copy's own /copy-key
	 * page, and that page is part of the release the copy installs: the
	 * source's (0.8.456 and later). And that release's install.sh takes every
	 * option a copy's first boot passes: COPY_INSTALL_MIN_VERSION. And
	 * signed by a key a new server trusts: 0.8.580, as COPY_SOURCE_MIN_VERSION.
	 */
	const COPY_FROM_BACKUPS_MIN_VERSION = '0.8.580';

	/**
	 * The oldest release whose install.sh takes every option a copy's install
	 * passes, on either target; a copy runs its source's own release's
	 * install.sh. Onto a new server (site_first_boot.sh, mode copy):
	 * --outbound-set-by=plane from 0.8.465, and an encrypted data root's
	 * --encrypted-data-root --recovery-public-key from 0.8.484. Onto a host
	 * (the host agent's site_install word): --release-tree-only from 0.8.497.
	 * An older one stops at the first it does not know, after the server or
	 * container is made (B115).
	 */
	const COPY_INSTALL_MIN_VERSION = '0.8.497';

	/**
	 * The first release whose install.sh server and docker turn root SSH login
	 * off by default, and take --keep-root-login to leave it on. An older one
	 * never turns it off. A copy a person installs by hand runs its source's
	 * release's install.sh (the Copy tab says which it does); one this
	 * management node installs closes root password login itself
	 * (site_first_boot.sh).
	 */
	const KEEP_ROOT_LOGIN_MIN_VERSION = '0.8.535';

	/**
	 * The oldest release whose dormant copy answers its key look path,
	 * /.joinery-look/{secret}/key: the look cookie, then the copy's /copy-key
	 * page (_site_state.sh 1.5). A copy installed at an older release answers
	 * only the plain look path, which lands on its home page.
	 */
	const COPY_KEY_LOOK_MIN_VERSION = '0.8.463';

	/**
	 * The first release whose /copy-key page shows when the backup's provider
	 * stored it (specs/storage_targets.md F7). A copy installs its source's
	 * release, so a copy of an older source has the agent's checks and not the
	 * page's date line; the Copy tab says so and shows the date itself.
	 */
	const COPY_KEY_DATE_MIN_VERSION = '0.8.475';

	/**
	 * Operations the agent registers as ClassDestructive.
	 *
	 * Kept as a plane-side list rather than read from the agent because it is a
	 * ROUTING decision, and routing has to be answerable on a management node
	 * with no agent source beside it. The agent's own class declaration is the
	 * enforcement — a destructive primitive is refused at its compiled ceiling
	 * whatever this plane believes — so the two are not a duplicated authority:
	 * this list decides what the plane will not ask for, and the agent decides
	 * what it will not do.
	 */
	const DESTRUCTIVE_PRIMITIVES = ['restore_database', 'restore_project', 'restore_chain', 'decommission_site', 'copy_export', 'decommission_moved_site', 'decommission_held_site'];

	/**
	 * May this node be sent a destructive primitive job?
	 *
	 * TRUE FOR A NODE WHOSE AGENT CAN ASK ITS OWN OPERATOR, and that is the
	 * whole of what this method decides. It is not permission to destroy
	 * anything: this plane grants none, holds none, and is not in the approval
	 * path at all — not as a gate, and not as a relay.
	 *
	 * WHAT ACTUALLY AUTHORIZES A RESTORE happens entirely on the node. Its agent
	 * claims the job, runs nothing, composes its OWN statement of what it would
	 * do from its own records, seals a one-time challenge to the backup recovery
	 * public key it already holds, and stages it for the node's own site. An
	 * operator there opens the challenge with their recovery key and answers.
	 * Only then does the restore run. This plane sees neither half, and the
	 * restore vocabulary declares no parameter through which an approval answer
	 * could travel — so relaying one is impossible by wire format rather than by
	 * builder care (specs/restore_dispatch_approval_mechanism.md).
	 *
	 * So a compromised management node can dispatch a restore job and can do
	 * nothing whatsoever to get it approved.
	 *
	 * THE VERSION FLOOR IS CHECKED HERE, and it has to be here rather than left
	 * to has_primitive()'s general path. That path returns early for a node that
	 * REPORTS its vocabulary — the node's own list wins, which is right for
	 * every other operation — so a node running 1.12.0 reports
	 * `restore_database,restore_project,restore_chain` (it ships them) and is
	 * routed at, while its agent refuses the whole class at a compiled ceiling
	 * because the approval verifier only landed in 1.13.0. Shipping the
	 * vocabulary and being able to AUTHORIZE a job in it are different facts,
	 * and only this method knows the difference.
	 *
	 * What that cost, before the floor moved here: a mid-rollout node collected
	 * the agent's opaque "this node does not accept destructive primitives"
	 * instead of this plane's "apply an update first, there is no SSH route
	 * left" — the worse of the two messages, at the worse of the two moments.
	 *
	 * @param ManagedNode $node The node a job would be dispatched to.
	 */
	public static function node_can_dispatch_destructive($node, $operation = 'restore_database') {
		if (!self::has_agent_channel($node)) {
			return false;
		}
		// A destructive job needs the node's own approval verifier, which every
		// agent at or above the floor carries. The operation's own presence in
		// the node's vocabulary is then has_primitive's question.
		return !AgentVocabulary::below_floor($node) && AgentVocabulary::version($node) !== '';
	}

	public static function has_primitive($node, $operation) {
		if (!self::has_agent_channel($node)
				|| !method_exists(static::class, "build_{$operation}_primitive")) {
			return false;
		}

		// The destructive gate comes FIRST, ahead of every capability question
		// below it. Shipping the primitive is not the same as being able to
		// authorize a job in it: a node that ships restore_database and would
		// refuse it at a compiled ceiling is still a node this plane must not
		// dispatch restore to. The version and vocabulary checks below then
		// apply as they do to everything else.
		if (in_array($operation, self::DESTRUCTIVE_PRIMITIVES, true)
				&& !self::node_can_dispatch_destructive($node, $operation)) {
			return false;
		}

		// BELOW THE FLOOR, the only job a node is offered is the one that
		// raises it (specs/agent_recipes_and_vocabulary.md, Different agent
		// versions). The compatibility code for older agents is deleted when
		// the floor rises, so there is nothing else this plane can say to them.
		if (AgentVocabulary::below_floor($node) && $operation !== AgentVocabulary::BELOW_FLOOR_OPERATION) {
			return false;
		}

		// THE NODE'S OWN LIST WINS, because it is the only account of a node's
		// vocabulary that is not a guess (rule 7). A primitive absent from the
		// reported vocabulary is not routed to that node: dispatching to a
		// node that cannot run it buys a guaranteed refusal.
		$reported = AgentVocabulary::reported_words($node);
		if ($reported) {
			return in_array($operation, $reported, true);
		}

		// No report at all is an agent too old to send one, which is below the
		// floor: apply_update is offered (it has been in every agent since
		// 1.10.0, and an older one refuses it legibly); nothing else is.
		return $operation === AgentVocabulary::BELOW_FLOOR_OPERATION;
	}

	/**
	 * Optimistic: do we have at least one viable (transport, credentials) pair for this
	 * node + operation? Every check here is a configuration read, never a live
	 * call, so the UI isn't gray-out-flickering on a transient endpoint hiccup.
	 */
	public static function can_run($node, $operation) {
		$op_transports = self::transports_for($operation);
		if (in_array('primitive', $op_transports) && self::has_agent_channel($node)) return true;
		if (in_array('probe', $op_transports) && NodeHealthProbe::has_target($node)) return true;
		if (in_array('ssh', $op_transports) && self::has_ssh($node)) return true;
		return false;
	}

	/**
	 * Return a human-readable reason explaining why can_run() is false.
	 * Used for tooltips on disabled action buttons.
	 */
	public static function why_cannot_run($node, $operation) {
		$op_transports = self::transports_for($operation);
		if (empty($op_transports)) {
			return "Operation '{$operation}' has no implementation on the management node.";
		}
		$parts = [];
		if (in_array('primitive', $op_transports) && !self::has_agent_channel($node)) {
			$parts[] = empty($node->get('mgn_agent_public_key'))
				? 'no agent has paired with this plane'
				: 'the agent channel is not switched on for this node';
		}
		if (in_array('probe', $op_transports) && !NodeHealthProbe::has_target($node)) {
			$parts[] = 'there is no health check URL or port to probe';
		}
		if (in_array('ssh', $op_transports) && !self::has_ssh($node)) {
			$parts[] = 'SSH is not configured';
		}
		// Only worth saying where SSH could still be the answer. An operation
		// that reaches nodes by primitive or probe has no SSH implementation by
		// design, and reporting that as a shortfall points the reader at a
		// transport that is being retired.
		if (!in_array('ssh', $op_transports)
				&& !in_array('primitive', $op_transports)
				&& !in_array('probe', $op_transports)) {
			$parts[] = 'no SSH implementation exists';
		}
		return "Cannot run '{$operation}' on this node: " . implode('; ', $parts) . '.';
	}

	/**
	 * Synchronously probe /api/v1/management/health on a node.
	 * Returns ['ok' => bool, 'elapsed_ms' => int, 'message' => string|null, 'reason' => string|null].
	 * Never throws — all failures come back as ok=false with a reason string.
	 */
	public static function probe_api_health($node, $timeout_seconds = 2) {
		$start = microtime(true);
		$site_url = rtrim((string)$node->get('mgn_site_url'), '/');
		$public_key = (string)$node->get('mgn_api_public_key');
		$secret_key = (string)$node->api_secret_key();

		$problem = self::api_creds_problem($node);
		if ($problem !== null) {
			return [
				'ok' => false,
				'elapsed_ms' => 0,
				'message' => $problem,
				'reason' => 'config',
			];
		}

		$url = $site_url . '/api/v1/management/health';
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => $timeout_seconds,
			CURLOPT_TIMEOUT        => $timeout_seconds,
			CURLOPT_HTTPHEADER     => [
				'public-key: ' . $public_key,
				'secret-key: ' . $secret_key,
				'Accept: application/json',
			],
			CURLOPT_SSL_VERIFYPEER => $node->get('mgn_tls_insecure') ? false : true,
			CURLOPT_SSL_VERIFYHOST => $node->get('mgn_tls_insecure') ? 0 : 2,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_MAXFILESIZE_LARGE => SameSiteFetch::MAX_BYTES,
		]);
		$body = curl_exec($ch);
		$errno = curl_errno($ch);
		$errmsg = curl_error($ch);
		$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

		$elapsed_ms = intval(round((microtime(true) - $start) * 1000));

		if ($errno) {
			return [
				'ok' => false,
				'elapsed_ms' => $elapsed_ms,
				'message' => $errmsg ?: 'transport failure',
				'reason' => 'transport',
			];
		}
		if ($status === 401 || $status === 403) {
			return [
				'ok' => false,
				'elapsed_ms' => $elapsed_ms,
				'message' => 'authentication failed',
				'reason' => 'auth',
			];
		}
		if ($status !== 200) {
			return [
				'ok' => false,
				'elapsed_ms' => $elapsed_ms,
				'message' => 'HTTP ' . intval($status),
				'reason' => 'status',
			];
		}

		$decoded = json_decode((string)$body, true);
		if (!is_array($decoded) || empty($decoded['data']['ok'])) {
			return [
				'ok' => false,
				'elapsed_ms' => $elapsed_ms,
				'message' => 'unexpected response body',
				'reason' => 'body',
			];
		}

		return [
			'ok' => true,
			'elapsed_ms' => $elapsed_ms,
			'message' => null,
			'reason' => null,
		];
	}

	/**
	 * Synchronously call GET /api/v1/management/stats, fold the result into the
	 * node record (mgn_last_status_check, mgn_last_status_data via
	 * JobResultProcessor::fold_status_data, and mgn_joinery_version if returned),
	 * and return the parsed data.
	 *
	 * What comes back is what this call measured. What the node record holds is
	 * that folded over what other transports measured earlier — the API cannot
	 * see everything an agent can, so it stamps its own keys and leaves the rest
	 * carrying the provenance they already had.
	 *
	 * No job record is created — this is a lightweight refresh used by the
	 * dashboard on page load. For user-initiated status checks with audit
	 * history, go through the job pipeline (build_check_status).
	 *
	 * Returns ['ok' => bool, 'elapsed_ms' => int, 'data' => array|null,
	 *          'message' => string|null, 'reason' => string|null].
	 */
	public static function fetch_status_via_api($node, $timeout_seconds = 5) {
		$start = microtime(true);
		$site_url = rtrim((string)$node->get('mgn_site_url'), '/');
		$public_key = (string)$node->get('mgn_api_public_key');
		$secret_key = (string)$node->api_secret_key();

		$problem = self::api_creds_problem($node);
		if ($problem !== null) {
			return [
				'ok' => false, 'elapsed_ms' => 0, 'data' => null,
				'message' => $problem,
				'reason' => 'config',
			];
		}

		// Declared before the header callback that sets it takes it by reference.
		$locked = false;
		$ch = curl_init($site_url . '/api/v1/management/stats');
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => $timeout_seconds,
			CURLOPT_TIMEOUT        => $timeout_seconds,
			CURLOPT_HTTPHEADER     => [
				'public-key: ' . $public_key,
				'secret-key: ' . $secret_key,
				'Accept: application/json',
			],
			CURLOPT_SSL_VERIFYPEER => $node->get('mgn_tls_insecure') ? false : true,
			CURLOPT_SSL_VERIFYHOST => $node->get('mgn_tls_insecure') ? 0 : 2,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_MAXFILESIZE_LARGE => SameSiteFetch::MAX_BYTES,
			// A locked encrypted data root answers 503 with X-Joinery-Locked (D2b).
			CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$locked) {
				if (preg_match('/^X-Joinery-Locked:\s*1\s*$/i', trim($line))) {
					$locked = true;
				}
				return strlen($line);
			},
		]);
		$body = curl_exec($ch);
		$errno = curl_errno($ch);
		$errmsg = curl_error($ch);
		$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

		$elapsed_ms = intval(round((microtime(true) - $start) * 1000));

		if ($errno) {
			// Carry the curl error number out with the message. 'transport' covers
			// everything from a refused connection to an unresolvable name, and
			// callers that must tell those apart cannot do it from prose alone.
			return ['ok' => false, 'elapsed_ms' => $elapsed_ms, 'data' => null,
				'message' => $errmsg ?: 'transport failure', 'reason' => 'transport',
				'errno' => $errno];
		}
		if ((int)$status === 503 && $locked) {
			return ['ok' => false, 'elapsed_ms' => $elapsed_ms, 'data' => null,
				'message' => 'locked: its data root is waiting for its key', 'reason' => 'locked'];
		}
		if ($status === 401 || $status === 403) {
			return ['ok' => false, 'elapsed_ms' => $elapsed_ms, 'data' => null,
				'message' => 'authentication failed', 'reason' => 'auth'];
		}
		if ($status !== 200) {
			return ['ok' => false, 'elapsed_ms' => $elapsed_ms, 'data' => null,
				'message' => 'HTTP ' . intval($status), 'reason' => 'status'];
		}

		$decoded = json_decode((string)$body, true);
		if (!is_array($decoded) || !isset($decoded['data']) || !is_array($decoded['data'])) {
			return ['ok' => false, 'elapsed_ms' => $elapsed_ms, 'data' => null,
				'message' => 'unexpected response body', 'reason' => 'body'];
		}
		$data = $decoded['data'];

		$node->set('mgn_last_status_check', gmdate('Y-m-d H:i:s'));
		if (!empty($data['joinery_version'])) {
			$node->set('mgn_joinery_version', $data['joinery_version']);
		}

		// Successful HTTPS API call proves SSL is working — mark active
		$api_domain = parse_url($site_url, PHP_URL_HOST) ?: '';
		if (!$node->get('mgn_tls_insecure') && strpos($site_url, 'https://') === 0
				&& $api_domain && !filter_var($api_domain, FILTER_VALIDATE_IP)
				&& $api_domain !== 'localhost') {
			$node->set('mgn_ssl_state', 'active');
			$data['ssl_state']            = 'active';
			$data['ssl_domain']           = $api_domain;
			$data['ssl_detection_method'] = 'https_probe';
			$data['ssl_https_probe']      = true;
		}

		// Through the same fold every other status writer uses. This path used to
		// replace the blob wholesale, so whichever facts the API cannot see — the
		// certificate lineages the agent reads out of /etc/letsencrypt, among
		// others — were deleted from the node record every time the dashboard
		// refreshed, then restored by the next agent check. Which of the two ran
		// last decided what the node appeared to know.
		$folded = JobResultProcessor::fold_status_data(
			$node->get('mgn_last_status_data'), $data, 'api');

		$node->set('mgn_last_status_data', json_encode($folded));
		$node->save();

		// The caller is told what THIS call measured, not what the node now
		// holds — it is reporting on a request it just made.
		return ['ok' => true, 'elapsed_ms' => $elapsed_ms, 'data' => $data,
			'message' => null, 'reason' => null];
	}

	/**
	 * Quick HTTPS probe: HEAD request to https://$domain/ with full cert verification.
	 * Returns ['ok' => true] when a valid SSL connection is made.
	 * Used as a fallback SSL detection method for Cloudflare and other edge SSL.
	 */
	public static function probe_https($domain, $timeout = 4) {
		if (!$domain || filter_var($domain, FILTER_VALIDATE_IP) || $domain === 'localhost') {
			return ['ok' => false];
		}
		$ch = curl_init('https://' . $domain . '/');
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_NOBODY         => true,
			CURLOPT_CONNECTTIMEOUT => $timeout,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		]);
		SameSiteFetch::exec($ch, 3);
		$errno  = curl_errno($ch);
		$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		return ['ok' => ($errno === 0 && $status > 0)];
	}

	/**
	 * Derive the dashboard badge color for a node. Single source of truth used by
	 * both the dashboard page render and the AJAX refresh endpoint.
	 *
	 * $status_data - the parsed mgn_last_status_data blob. It must be the FOLDED
	 *                blob, not a raw transport response: the staleness test reads
	 *                the per-key provenance the fold writes, and a response that
	 *                carries none is undateable and greys out — including one
	 *                measured a moment ago. A caller holding a fresh reading wants
	 *                the node record it was just folded into.
	 * $last_job_failed - true if the most recent check_status job failed (page-render path)
	 */
	/**
	 * The colour of a node in an install state, for its status dot and its
	 * fleet-list badge alike: a failed install red, a retired source and a
	 * site held stopped grey, every other state blue.
	 */
	public static function install_state_color($install_state): string {
		if ($install_state === 'install_failed') return 'danger';
		if ($install_state === 'retired')        return 'secondary';
		if ($install_state === 'held')           return 'secondary';
		return 'info';
	}

	public static function status_color_for_node($node, $status_data = null, $last_job_failed = false) {
		if (!ManagedNode::is_operational_from($node)) {
			return self::install_state_color($node->get('mgn_install_state'));
		}

		// Skip-Joinery infrastructure (a mail relay, a DNS box) is health-checked by
		// its uptime probe, not by the SSH status check — a failed status check against
		// it is expected, not a health signal. So the uptime result is authoritative for
		// these nodes and takes precedence over a failed status job.
		if ($node->get('mgn_skip_joinery_checks') && $node->get('mgn_uptime_enabled')) {
			$uptime = $node->get('mgn_uptime_last_status');
			if ($uptime === 'up')   return 'success';
			if ($uptime === 'down' || $uptime === 'locked') return 'danger';
			return 'secondary'; // not yet probed
		}

		if ($last_job_failed) return 'danger';

		$last_check = $node->get('mgn_last_status_check');
		if (!$last_check || !is_array($status_data) || empty($status_data)) {
			// No status-check data yet, but the node may still be uptime-monitored
			// (a Joinery node awaiting its first status check). Prefer the uptime
			// result over a grey "unknown" dot.
			if ($node->get('mgn_uptime_enabled')) {
				$uptime = $node->get('mgn_uptime_last_status');
				if ($uptime === 'up')   return 'success';
				if ($uptime === 'down' || $uptime === 'locked') return 'danger';
			}
			return 'secondary';
		}

		// Grey rather than green when the three figures below are too old to draw a
		// conclusion from, or cannot be dated at all. Same rule and same threshold
		// as the node detail overview, read off the fold's per-key provenance —
		// mgn_last_status_check above answers only "did a check run", which a probe
		// that measured nothing can satisfy.
		if (JobResultProcessor::status_figures_are_stale($status_data,
				['disk_usage_percent', 'postgres_status', 'load_1m'])) {
			return 'secondary';
		}

		if ((isset($status_data['disk_usage_percent']) && $status_data['disk_usage_percent'] > 90) ||
			(isset($status_data['postgres_status']) && $status_data['postgres_status'] !== 'accepting connections')) {
			return 'danger';
		}

		// A plugin check the node reports as not passing. Each one is a plugin
		// saying its own feature is broken or accumulating something it should
		// not (the mailbox's search-index copies filled a disk in ten weeks), so
		// it fails the badge the way a full disk does.
		if (count(self::plugin_checks_failing($status_data)) > 0) {
			return 'danger';
		}

		// SSL absence: FQDN domain with SSL not active → warning
		$ssl_domain = $node->get('mgn_site_url') ? parse_url($node->get('mgn_site_url'), PHP_URL_HOST) : null;
		$ssl_warn = $ssl_domain
			&& !filter_var($ssl_domain, FILTER_VALIDATE_IP)
			&& $ssl_domain !== 'localhost'
			&& $node->get('mgn_ssl_state') !== 'active';

		// A stored secret a human must act on (a dead operator credential, or a
		// destructive re-mint awaiting acknowledgement) shows amber on the node's
		// badge. The fix happens ON the node — the management node never holds the
		// node's keys — so this is notify-and-link, never remote-fix.
		$sealed = isset($status_data['sealed_secrets']) && is_array($status_data['sealed_secrets'])
			? $status_data['sealed_secrets'] : array();
		$sealed_attention = (int)($sealed['dead_operator'] ?? 0) + (int)($sealed['dead_needs_ack'] ?? 0);

		// A host that lets an open vault window's key reach the disk (swap in
		// the clear, core dumps on) is posture, not an incident: amber, and
		// fixed on the node.
		$vault_host_unmet = (int)($status_data['vault_host']['unmet'] ?? 0);

		if ((isset($status_data['disk_usage_percent']) && $status_data['disk_usage_percent'] > 80) ||
			(isset($status_data['load_1m']) && $status_data['load_1m'] > 5) ||
			$sealed_attention > 0 ||
			$vault_host_unmet > 0 ||
			$ssl_warn) {
			return 'warning';
		}
		return 'success';
	}

	/**
	 * The plugin checks a node reports as not passing, from its status blob.
	 *
	 * plugin_checks is the node's recorded result of every provisioning check a
	 * plugin declares fleet_report (PluginProvisioning::recordFleetReport on the
	 * node), carried by check_status and the stats endpoint alike. It is the
	 * node's own words, so every field is capped here and escaped wherever it
	 * is shown. Passing is 'verified' or 'reachable'; anything else fails.
	 *
	 * @param array|null $status_data the folded status blob
	 * @return array [['plugin', 'key', 'label', 'state', 'reason'], ...]
	 */
	public static function plugin_checks_failing($status_data) {
		$checks = (is_array($status_data) && isset($status_data['plugin_checks']['checks'])
				&& is_array($status_data['plugin_checks']['checks']))
			? $status_data['plugin_checks']['checks'] : array();
		$failing = array();
		foreach (array_slice($checks, 0, 50) as $check) {
			if (!is_array($check)) {
				continue;
			}
			$state = substr((string)($check['state'] ?? ''), 0, 16);
			if ($state === 'verified' || $state === 'reachable') {
				continue;
			}
			$failing[] = array(
				'plugin' => substr((string)($check['plugin'] ?? ''), 0, 64),
				'key'    => substr((string)($check['key'] ?? ''), 0, 64),
				'label'  => substr((string)($check['label'] ?? ''), 0, 200),
				'state'  => $state !== '' ? $state : 'unknown',
				'reason' => substr((string)($check['reason'] ?? ''), 0, 500),
			);
		}
		return $failing;
	}

	/**
	 * Check system health metrics on a node.
	 *
	 * Two routes, and the node's own posture picks between them. A machine with
	 * an agent answers for itself, as a primitive. A machine that will never
	 * carry one — the DNS resolvers, the mail relay — is not asked at all: this
	 * plane reads what that machine already publishes about itself over HTTP.
	 * There is no third route; check_status has no SSH implementation anywhere.
	 */
	public static function build_check_status($node) {
		if (self::has_primitive($node, 'check_status')) {
			return self::build_check_status_primitive($node);
		}
		if (NodeHealthProbe::has_target($node)) {
			return self::build_check_status_probe($node);
		}
		throw new Exception(
			"Node '{$node->get('mgn_slug')}' cannot run check_status: it has no agent, and no "
			. "health check URL or port for this plane to probe."
		);
	}

	/**
	 * Primitive path: {primitive: check_status, params: {}} — a NAME the node
	 * looks up in its own compiled-in vocabulary, not an instruction this plane
	 * composed. The node collects disk, memory, load, uptime and its own
	 * database facts without running a command at all, and returns the same key
	 * set the management API's stats endpoint returns, so the two transports
	 * leave mgn_last_status_data identical and JobResultProcessor needs to know
	 * nothing about which one ran.
	 *
	 * Returned as an envelope rather than a step list; ManagementJob::
	 * createPrimitiveJob is what stores it.
	 */
	public static function build_check_status_primitive($node) {
		return ['primitive' => 'check_status', 'params' => []];
	}

	/**
	 * Probe path: the node is asked nothing and runs nothing. This plane reads
	 * what the machine already publishes about itself over HTTP, or establishes
	 * that it answers on its port.
	 *
	 * For the machines that will never carry an agent and host no site - the DNS
	 * servers and the mail relay - this is the whole of check_status. Those boxes
	 * report their own disk and memory in their /health document, taken by the
	 * same syscalls the agent's check_status primitive uses, so the figures are
	 * published by the machine rather than extracted from it.
	 *
	 * Returned as an envelope, like the primitive path. NodeHealthProbe runs it,
	 * and it runs to completion inside the request that asked for it.
	 */
	public static function build_check_status_probe($node) {
		return ['probe' => 'check_status'];
	}


	/**
	 * A management node's own backup of a node — the manager profile.
	 *
	 * The node does the work. It builds the archive, extends the chain, seals the
	 * envelope, uploads and sweeps its own local copies, all through the same
	 * BackupRunner that takes its own backups. Routing any of that through the
	 * management node would drag whole archives down and push them back up for no
	 * reason, and would put the management node in the path of every restore.
	 *
	 * What the management node contributes is the two things the node has no other
	 * way to reach: the bucket and the credential. Both arrive with the run and
	 * leave with it.
	 *
	 * What opens the archive is not among them. The node seals to the recovery
	 * key it holds and has proven, read on the node, and refuses a run that
	 * arrives carrying key material. Supplying one from here would be the
	 * convenient arrangement — one key opening any node's backups — and is
	 * exactly why it is not built: sealing to a public key always appears to
	 * succeed, so a management node that had been tampered with could re-seal
	 * every node's next backup, databases and mail included, to a key of its
	 * choosing, and nothing on any machine would look wrong until someone tried
	 * to restore. The price is paid knowingly: recovering a node's backup needs
	 * that node's recovery key, and no key here opens the fleet.
	 *
	 * The credential is a WRITE-ONLY one. The node can add objects to backup storage
	 * and cannot remove any, so a compromised node cannot erase the fleet's
	 * backups — which is why manager retention runs on the management node instead
	 * (see FleetBackupRetention) and why this job never asks the node to prune.
	 *
	 * Config travels on stdin, not argv: argv is world-readable on the box for
	 * the life of the process and one of these fields is a credential.
	 */
	public static function build_backup_run($node, $params = []) {
		// Config problems refuse first, paired or not: 'no shelf' or 'no
		// verified key' is the reason an operator can act on, and it must not
		// be shadowed by a generic pairing message.
		self::backup_run_config($node, $params);
		if (!self::has_primitive($node, 'backup_run')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot run a backup: that needs a paired agent. "
				. 'Pair the node.');
		}
		return self::build_backup_run_primitive($node, $params);
	}

	/**
	 * The config as declared parameters. The node validates every field
	 * against its compiled-in spec, composes the engine's config itself, and
	 * hands it to run_backup.php on stdin — so the credential never reaches
	 * argv, and nothing this plane sends is executed as syntax.
	 *
	 * A4 becomes structural here: the node declares no parameter through
	 * which encryption key material could arrive, so a job carrying one is
	 * refused as out-of-vocabulary rather than inspected and rejected.
	 *
	 * This method's EXISTENCE is what routes backup_run onto the channel —
	 * has_primitive() and transports_for() discover operations by
	 * method_exists on build_<op>_primitive, so an inline envelope inside
	 * build_backup_run would leave the gate permanently false.
	 */
	public static function build_backup_run_primitive($node, $params = []) {
		return ['primitive' => 'backup_run', 'params' => self::backup_run_config($node, $params)];
	}

	/**
	 * The shared config both transports carry: validated here on the plane,
	 * revalidated field by field on the node.
	 */
	private static function backup_run_config($node, $params = []) {
		self::assert_node_can_be_backed_up($node);
		self::assert_node_takes_broker($node, 'back up');

		$space = self::write_space($node);
		if (!$space) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' has nowhere to put a backup this management node takes: "
				. self::write_target_refusal($node) . '.');
		}
		self::assert_node_takes_lock($node, $space, 'back up');
		$target = $space->target();

		$web_root = rtrim((string)$node->get('mgn_web_root'), '/');
		if ($web_root === '') {
			throw new Exception("Node '{$node->get('mgn_slug')}' hosts no Joinery site to back up.");
		}

		// The node composes every key as {path_prefix}/{slug}/{profile}/…, so
		// the two are the space's own: its target's folder and the node's
		// folder in it — the base key the broker signs inside. The credential
		// slot is a broker run, opened in this space when the agent claims the
		// job; the space the broker answers is where the node's chain is.
		$slug = $space->folder();
		$config = [
			'target_name'               => (string)$target->get('bkt_name'),
			'provider'                  => (string)$target->get('bkt_provider'),
			'bucket'                    => (string)$target->get('bkt_bucket'),
			'path_prefix'               => $space->prefix_part(),
			'credentials_b64'           => self::broker_slot($space, 'backup'),
			'slug'                      => $slug,
			'type'                      => (($params['type'] ?? 'project') === 'database') ? 'database' : 'project',
			'mode'                      => (($params['mode'] ?? 'chain') === 'full') ? 'full' : 'chain',
			'full_interval_days'        => (int)($params['full_interval_days'] ?? 7),
			'keep_local_days'           => (int)($params['keep_local_days'] ?? 7),
			'delete_local_after_upload' => (bool)($params['delete_local_after_upload']
				?? $node->get('mgn_delete_local_after_upload')),
		];

		// The object store (every agent at the version floor accepts it). The newest
		// index in the manager-profile backup storage and every epoch envelope are
		// signed here, per run; the node reads them by link and never holds
		// a credential that could. The scheduler hands over the keys it read
		// from the listing it took to prune; a run started by hand lists.
		if ($config['type'] === 'project') {
			$links = $params['objects_links'] ?? null;
			if (!is_array($links)) {
				$links = self::shelf_index_links($space, (string)$node->get('mgn_backup_recovery_fpr'));
			}
			$expires = self::signed_link_seconds('backup_run');
			$sign = function ($key) use ($target, $expires) {
				return (self::$shelf_listing_for_tests !== null)
					? 'https://shelf.invalid/' . ltrim($key, '/') . '?X-Amz-Expires=' . $expires . '&X-Amz-Signature=test'
					: S3Signer::presign_get($target->get_credentials(), $target->get('bkt_bucket'), '/' . ltrim($key, '/'), $expires);
			};
			$config['objects'] = true;
			if (!empty($links['index'])) {
				$config['objects_index_url'] = $sign((string)$links['index']);
			}
			$envelopes = [];
			foreach ((array)($links['envelopes'] ?? []) as $epoch => $key) {
				if (preg_match('/^epoch-\d{8}_\d{6}$/', (string)$epoch)) {
					$envelopes[(string)$epoch] = $sign((string)$key);
				}
			}
			if ($envelopes) {
				$config['epoch_envelope_urls'] = $envelopes;
			}
			// What the scheduler's listing of this same space proved absent
			// (FleetBackupRetention::check_shelf()). The node applies it only
			// to a run in that space; a run started by hand carries none. As
			// many as fit in the job go; the rest are still missing at the
			// next storage check and go with a later run.
			$missing = $params['objects_missing'] ?? null;
			$agent = AgentVocabulary::version($node);
			if (is_array($missing) && (int)($missing['space'] ?? 0) === (int)$space->key
				&& is_array($missing['locations'] ?? null) && $missing['locations']
				&& $agent !== '' && version_compare($agent, self::BACKUP_RUN_MISSING_MIN_AGENT_VERSION, '>=')) {
				$room = ManagementJob::MAX_PARAMS_BYTES - strlen(json_encode($config)) - 2048;
				$page = array();
				foreach (array_map('strval', $missing['locations']) as $loc) {
					if (strlen($loc) > 300 || !preg_match('#^epoch-\d{8}_\d{6}/[^/\x00-\x1f]+(/[^/\x00-\x1f]+)?$#', $loc)) {
						continue;
					}
					$room -= strlen(json_encode($loc)) + 1;
					if ($room < 0 || count($page) >= self::BACKUP_RUN_MISSING_MAX) {
						break;
					}
					$page[] = $loc;
				}
				if ($page) {
					$config['objects_missing_space'] = (int)$space->key;
					$config['objects_missing'] = $page;
				}
			}
		}

		return $config;
	}

	/** The newest index and every epoch envelope in the space's manager-profile backups, by key, from a fresh listing. */
	private static function shelf_index_links(StorageSpace $space, $recovery_fpr = '') {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetBackupRetention.php'));
		$base = $space->base() . BackupProfile::path_segment(BackupProfile::MANAGER) . '/';
		$target = $space->target();
		$listing = (self::$shelf_listing_for_tests !== null)
			? self::$shelf_listing_for_tests
			: S3Signer::list($target->get_credentials(), $target->get('bkt_bucket'), $base);
		return FleetBackupRetention::index_links(is_array($listing) ? $listing : [], $base, $recovery_fpr);
	}


	/**
	 * Restore a database from one of the node's own backup archives.
	 *
	 * Primitive only: the job travels to the node's agent, which asks its own
	 * operator for approval. A node that cannot take one is refused with the
	 * fix named — there is no other transport.
	 *
	 * Params:
	 *   filename - archive name; the node resolves it in its own backup directory
	 */
	public static function build_restore_database($node, $params) {
		if (self::has_primitive($node, 'restore_database')) {
			return self::build_restore_database_primitive($node, $params);
		}
		self::refuse_dead_restore_transport($node, 'restore_database');
	}

	/**
	 * The one artifact name a restore primitive may carry, checked here.
	 *
	 * A NAME, NEVER A PATH — the same fence upload_backup and delete_backup
	 * stand behind, and the reason the primitive transport is worth crossing to
	 * at all. Under SSH this plane composed an absolute path and the node ran
	 * it, which is read-and-overwrite-anything wearing a restore's clothes. The
	 * node resolves this name inside its own compiled-in backup directory, so
	 * the shape of the dangerous request no longer exists.
	 *
	 * It REFUSES a path rather than quietly taking the basename. A caller that
	 * sends /backups/x.sql.gz means something by the directory part, and the
	 * two readings — "that file" and "whatever x.sql.gz is on this node" —
	 * are not reliably the same file. Silently discarding it would restore the
	 * second while the operator believed the first.
	 */
	private static function restore_artifact_name($params) {
		$name = trim((string)($params['filename'] ?? ''));
		if ($name === '') {
			throw new Exception('No backup filename given to restore.');
		}
		// The agent's own backupFileName pattern and length, deliberately
		// duplicated rather than approximated. A plane rule that is merely
		// STRICTER would still be wrong: it would refuse jobs the node would
		// have run, from a message that blames the wrong side. Requiring an
		// alphanumeric first character is what excludes "." and ".." along with
		// every hidden file; excluding the separators is what excludes a path.
		if (strlen($name) > 255 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
			throw new Exception(
				"A restore names a backup, not a path: '{$name}' cannot be sent to a node. "
				. 'The node resolves the name inside its own backup directory.');
		}
		return $name;
	}

	/**
	 * Whose backup directory a restore looks in. REQUIRED by the agent for
	 * database and project restores, and not defaulted there for a reason worth
	 * repeating here: the two profiles keep separate directories, an archive of
	 * the same name exists in both often enough, and a guess would eventually
	 * restore the management node's own backup over a site.
	 *
	 * This plane's own backups are manager-profile, which is why that is the
	 * answer when a caller does not say — the same default upload_backup and
	 * delete_backup already send.
	 */
	private static function restore_profile($params) {
		return in_array(($params['profile'] ?? ''), ['site', 'manager'], true)
			? $params['profile'] : 'manager';
	}

	/**
	 * The project a restore lands in: one directory name under the web root's
	 * parent, bound to the agent's own project_name pattern.
	 */
	private static function restore_project_name($node) {
		$web_root = rtrim((string)$node->get('mgn_web_root'), '/');
		if ($web_root === '') {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' has no recorded web root, so there is no project to restore into.");
		}
		$name = basename(dirname($web_root));
		if (strlen($name) > 128 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
			throw new Exception("Cannot derive a usable project name from web root '{$web_root}'.");
		}
		return $name;
	}

	/**
	 * Primitive path: the node restores one of its own database backups.
	 *
	 * NOT REACHABLE IN THIS BUILD. restore_database is ClassDestructive, and
	 * node_can_dispatch_destructive() is false, so has_primitive() is false and
	 * build_restore_database() above always takes the SSH path. This exists so
	 * the plane can address what the agent ships (primitive_transport_parity)
	 * and so the approval round has a builder to switch on rather than a
	 * builder to write.
	 *
	 * TWO THINGS THE PLANE STOPS BEING ABLE TO SAY, both deliberate:
	 *
	 * - A PATH. See restore_artifact_name(). The node's own backup directory is
	 *   compiled in; a filename is the whole of what crosses.
	 * - A KEY. The SSH path unseals a decryption key into a temp file on the
	 *   node and passes --key-file. The primitive sends nothing of the sort:
	 *   the node decrypts with its own key on its own disk, and a job carrying
	 *   key material is refused. This is A4 exfiltration doctrine applied to
	 *   the write side — a plane that cannot hand a node a key cannot use a
	 *   node to open something the node could not open by itself.
	 *
	 * db_name and db_user are sent ONLY when a caller supplies them, and no
	 * caller does. THIS PLANE HOLDS NO RECORD OF A NODE'S DATABASE NAME: there
	 * is no mgn_ column for it, and the SSH path greps it out of the node's own
	 * Globalvars_site.php at run time, which is the only place it exists. So the
	 * node is the sole party that knows, and composing a value here to satisfy a
	 * required parameter would be this plane asserting a fact it does not have —
	 * against the wrong node, that asserted fact names somebody else's database.
	 * Absent, the agent resolves both from the config it already reads.
	 *
	 * The parameter stays in the vocabulary because an operator restoring into a
	 * deliberately different database is a real case and the node cannot infer
	 * it. It is optional, not defaulted.
	 *
	 * WHAT THIS PATH CANNOT DO YET, and must before the gate opens: a cloud-only
	 * backup. The SSH path downloads the object to /backups first, using bucket
	 * credentials; the primitive contract carries no bucket, key or credential,
	 * by design, so the file must already be on the node. Restoring a cloud-only
	 * backup over the channel needs upload_backup's mirror image, and that is a
	 * separate primitive, not a parameter added here.
	 */
	public static function build_restore_database_primitive($node, $params) {
		$primitive_params = [
			'file' => self::restore_artifact_name($params),
			// SENT EXPLICITLY, not left to the node's default. The agent treats
			// an absent profile as the site's own directory — the backup base
			// itself — while a manager profile lives in manager/ beneath it, and
			// THIS PLANE'S OWN BACKUPS ARE MANAGER-PROFILE. upload_backup and
			// delete_backup already default the same way for the same reason. A
			// silent disagreement about which of two directories a name is
			// resolved in is how a restore reads "no such backup" for a file the
			// operator is looking at, or finds a same-named one that is not it.
			'profile' => self::restore_profile($params),
		];

		// The agent's patterns, matched exactly. db_name is a PostgreSQL
		// identifier with no dash; db_user allows one. Both are bounded at 63,
		// which is PostgreSQL's own identifier limit.
		$patterns = [
			'db_name' => '/^[A-Za-z_][A-Za-z0-9_]*$/',
			'db_user' => '/^[A-Za-z_][A-Za-z0-9_-]*$/',
		];
		foreach ($patterns as $key => $pattern) {
			$value = trim((string)($params[$key] ?? ''));
			if ($value === '') {
				continue;
			}
			if (strlen($value) > 63 || !preg_match($pattern, $value)) {
				throw new Exception("'{$value}' is not a usable {$key} for a restore.");
			}
			$primitive_params[$key] = $value;
		}

		return ['primitive' => 'restore_database', 'params' => $primitive_params];
	}

	/**
	 * Restore a full project backup (.tar.gz) onto an existing node.
	 *
	 * Primitive only, like every restore: the node's agent runs it, the node's
	 * operator approves it.
	 *
	 * $params:
	 *   filename      - archive name; the node resolves it in its own backup directory
	 *   skip_database - bool
	 *   skip_files    - bool
	 *
	 * There is no "restore the Apache config" choice. The captured virtualhost is
	 * never installed, in any case: the restore regenerates the serving config
	 * for this box from the platform's own templates and keeps a differing
	 * capture beside it for review. Making that an operator choice made the
	 * correct behaviour something you had to know to ask for.
	 */
	public static function build_restore_project($node, $params) {
		if (self::has_primitive($node, 'restore_project')) {
			return self::build_restore_project_primitive($node, $params);
		}
		self::refuse_dead_restore_transport($node, 'restore_project');
	}

	/**
	 * Primitive path: the node restores one of its own project archives.
	 *
	 * NOT REACHABLE IN THIS BUILD — see build_restore_database_primitive() for
	 * why, and node_can_dispatch_destructive() for the single place that
	 * changes.
	 *
	 * `force` is always true and is not a caller's choice. It is what makes
	 * restore_project.sh non-interactive, and a job dispatched to an agent has
	 * no terminal to answer a prompt on: an unforced restore over the channel
	 * would not ask anybody anything, it would hang until the primitive's
	 * deadline killed it.
	 *
	 * NO DOMAIN CROSSES, AND ITS ABSENCE IS THE POINT. The primitive answers a
	 * narrow question — restore this node's own backup onto itself — and
	 * restore_project.sh defaults to the machine's own configured domain when
	 * --domain is absent. So the node keeps its own identity and a compromised
	 * plane cannot redirect a restore onto a domain of its choosing. Moving a
	 * site to a different name is a site copy's job, not this one's.
	 *
	 * Cloud-only archives have the same gap as restore_database: no bucket, no
	 * key, no credential crosses, so the file must already be on the node.
	 */
	public static function build_restore_project_primitive($node, $params) {
		return ['primitive' => 'restore_project', 'params' => [
			'project_name' => self::restore_project_name($node),
			'file'         => self::restore_artifact_name($params),
			'profile'      => self::restore_profile($params),
			'force'        => true,
		]];
	}

	/**
	 * Restore a node from an incremental backup CHAIN.
	 *
	 * Chains are what the fleet actually produces — the manager backup profile
	 * writes a full plus incrementals, not standalone archives — so without this
	 * the backups every scheduled run uploads could not be restored from the
	 * dashboard at all.
	 *
	 * Primitive only: stage_chain puts the artifacts and the recovered chain key
	 * on the node first, then this job has restore_chain.sh verify and apply
	 * them. The node's agent runs it; the node's operator approves it.
	 *
	 * $params:
	 *   chain_id  - e.g. chain-20260807_231507 (required)
	 *   seq       - restore as at this run; default the newest in the manifest
	 *   skip_database - bool
	 */
	public static function build_restore_chain($node, $params) {
		if (self::has_primitive($node, 'restore_chain')) {
			return self::build_restore_chain_primitive($node, $params);
		}
		self::refuse_dead_restore_transport($node, 'restore_chain');
	}

	/**
	 * Primitive path: the node restores one of its own backup chains.
	 *
	 * NOT REACHABLE IN THIS BUILD — see build_restore_database_primitive() for
	 * why, and node_can_dispatch_destructive() for the single place that
	 * changes.
	 *
	 * The chain is named, never located. `chain_id` is checked against the same
	 * pattern the SSH path checks it against, and the node resolves it inside
	 * its own chain store — so the plane cannot name a bucket, a prefix or a
	 * directory, and the object layout stops being a thing two implementations
	 * both compute.
	 *
	 * NO RECOVERY KEY CROSSES, which is the sharpest difference from the SSH
	 * path. That path fetches the chain manifest and has the node open the
	 * sealed data key with its OWN site key, refusing when the chain belongs to
	 * a different machine — the plane's recovery private key never travels
	 * because it is the key of last resort for a machine that no longer exists,
	 * and a job record holding it would be a copy of it in every job table. The
	 * primitive keeps exactly that property by having no parameter that could
	 * carry it: recovery from the plane's key stays a human at a shell.
	 *
	 * No domain crosses, for the reason set out in
	 * build_restore_project_primitive(): the script defaults to the machine's
	 * own configured domain, so a node restoring its own chain keeps its own
	 * identity and the plane has no way to point a restore at another name.
	 *
	 * THE ARTIFACTS MUST ALREADY BE STAGED. Under SSH this plane composes six
	 * steps around restore_chain.sh — workspace, manifest fetch, envelope open,
	 * artifact download, pre-restore dump, restore — and one ScriptSpec starts
	 * one program. The primitive therefore resolves the artifact directory and
	 * the chain key at fixed node-side paths and refuses legibly when they are
	 * not there. Staging them (a node-side job script, and the bucket-read
	 * credential question that artifact download raises) belongs to
	 * specs/restore_dispatch_approval_mechanism.md, and this path cannot be
	 * dispatched before that lands anyway.
	 *
	 * seq and skip_database are sent only when they say something. An optional
	 * key that is always present as its own default is a value the node has to
	 * interpret and a reader has to check — "restore the whole chain" is what
	 * an absent seq means, and it means it more clearly by being absent.
	 */
	public static function build_restore_chain_primitive($node, $params) {
		$chain_id = trim((string)($params['chain_id'] ?? ''));
		if ($chain_id === '' || strlen($chain_id) > 64 || !preg_match('/^chain-[0-9_]+$/', $chain_id)) {
			throw new Exception('A chain restore needs the chain id (for example chain-20260807_231507).');
		}

		// normalize('') means the SITE profile, a different backup storage — so an unset
		// parameter defaults to manager here rather than falling through to it,
		// exactly as the SSH path does.
		// NO PROFILE. The SSH path needs one to compose the bucket key
		// ({prefix}/{slug}/{profile}/{chain_id}), and the node needs none: it
		// resolves the chain inside its own store, where the staged artifact
		// directory is named by the chain id alone. A parameter the node would
		// ignore is a lie the sender believes, and the agent refuses undeclared
		// keys outright — so sending it would not be harmlessly redundant, it
		// would be a refusal.
		$primitive_params = [
			'project'  => self::restore_project_name($node),
			'chain_id' => $chain_id,
		];

		if (isset($params['seq']) && $params['seq'] !== '') {
			$seq = (int)$params['seq'];
			// The agent's own bounds. Out of range is refused here so the
			// operator sees it, rather than travelling to a node to be refused
			// there — a refusal on the wire reads as a node problem.
			if ($seq < 0 || $seq > 100000) {
				throw new Exception('A chain run number must be between 0 and 100000.');
			}
			$primitive_params['seq'] = $seq;
		}
		if (!empty($params['skip_database'])) {
			$primitive_params['skip_database'] = true;
		}

		return ['primitive' => 'restore_chain', 'params' => $primitive_params];
	}

	/**
	 * Apply a Joinery update on the node via its own upgrade.php.
	 *
	 * The most-used operation this plane has. Primitive only: the node runs its
	 * own upgrade.php from its own compiled-in paths — this plane sends a name,
	 * never a command string or its belief about where someone else's site
	 * lives.
	 */
	public static function build_apply_update($node, $params = []) {
		// A machine with no site has no release to apply. Its agent keeps
		// itself current from this plane's artifact endpoint, and its scripts
		// arrive in the support bundle on the same clock; upgrade.php is not
		// in that bundle and there is no tree for it to upgrade.
		if (!$node->hosts_site()) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' hosts no Joinery site, so there is no release to apply. "
				. 'Its agent updates itself from this management node.');
		}
		// A copy must run its site's exact release: an update here would leave
		// the copy fit only to be discarded, or the way back from a switch-over
		// leading to data a newer release wrote.
		$copy = $node->key ? SiteCopy::live_for_source((int)$node->key) : null;
		if ($copy) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is not updated while it has a copy (" . strtolower($copy->status_label())
				. '): a new release would leave the copy unusable. Switch over to the copy and keep it, or discard the '
				. 'copy on its Copy tab, then update.');
		}
		if (!self::has_primitive($node, 'apply_update')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot apply an update: it has no paired agent that "
				. 'offers apply_update. Pair the node.');
		}
		return self::build_apply_update_primitive($node);
	}

	/**
	 * Primitive path: a NAME, and nothing else.
	 *
	 * A node upgrades from the source IT is configured with. Every parameter the
	 * SSH string carried was either this plane's belief about the node (the web
	 * root, which the node knows better) or a flag the node fixes for itself
	 * (--verbose, compiled into the primitive because the result processor reads
	 * the transcript). There is deliberately nothing here through which this
	 * plane could name a version, a source, or an argument.
	 *
	 * WHAT THE NODE DOES WITH ITS AGENT WHILE THIS RUNS. An upgrade runs the
	 * host installers, and the first of those installs and restarts the agent —
	 * the process running this job. install_agent.sh 2.7 defers both while a job
	 * is in progress and the agent takes the new binary through its own signed
	 * self-update about a minute later. The consequence for this plane is that
	 * an apply_update job on a paired node routinely completes and is THEN
	 * followed by the node's agent going away and coming back; a poll gap of a
	 * minute or two after a successful upgrade is the design working.
	 *
	 * This method's EXISTENCE is what routes the operation — has_primitive() and
	 * transports_for() discover by method_exists on build_<op>_primitive.
	 */
	public static function build_apply_update_primitive($node) {
		return ['primitive' => 'apply_update', 'params' => []];
	}

	/**
	 * Run the site's own schema pass on the node (agent 1.150.3): its tables,
	 * columns and the migrations not yet run, for the release it already has.
	 * What an apply runs after its swap, alone: no release is installed, so a
	 * table that is behind no longer costs a whole redeploy. It drops no
	 * column and no table.
	 */
	public static function build_update_database($node) {
		if (!$node->hosts_site()) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' hosts no Joinery site, so it has no database to update.");
		}
		// A copy holds its site's data as it was copied; what it becomes is
		// decided by keeping or discarding it, not by a pass run on it.
		$state = trim((string)$node->get('mgn_install_state'));
		if ($state === 'copy') {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is a copy of another site, so its database is not updated on its own. "
				. 'Keep or discard the copy first.');
		}
		// A site being switched over to its copy is frozen: its last backup
		// is what the copy becomes, and nothing may change after it. A pass
		// run before the freeze travels with the data like any other write,
		// which is why a site that merely has a copy is not refused.
		if ($state === 'switching') {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is being switched over to its copy and is frozen, so its database is not "
				. 'updated now. Run it on the site that is live once the switch-over has finished.');
		}
		// What the way back starts again, as it was left.
		if ($state === 'retired') {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is the server its site moved away from, so its database is not updated. "
				. 'Run it on the site that is live.');
		}
		if (!self::has_primitive($node, 'update_database')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot run a database update on its own: its agent does not have that "
				. 'word yet (agent 1.150.3). Apply an update to the node, or wait for its agent to update itself.');
		}
		return self::build_update_database_primitive($node);
	}

	/**
	 * Primitive path: a NAME, and nothing else. The node runs its own
	 * utils/update_database.php --upgrade as its site's web user; there is no
	 * table, migration or statement this management node could name.
	 */
	public static function build_update_database_primitive($node) {
		return ['primitive' => 'update_database', 'params' => []];
	}

	/**
	 * Run every active plugin's host installer on the node via
	 * maintenance_scripts/install_tools/_plugin_installers_start.sh. Container
	 * starts and code upgrades already run it; this job is the root moment a
	 * bare-metal node otherwise lacks after activating a plugin whose
	 * host_installer configures system services (e.g. mailbox -> Postfix).
	 * The runner is fail-safe by contract (inactive plugin, unreachable DB, or
	 * an installer failure all exit 0), so the job output is the record of what
	 * ran — read it, don't infer from the green.
	 */
	public static function build_run_plugin_installers($node) {
		if (!self::has_primitive($node, 'run_plugin_installers')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot run plugin installers: that needs a "
				. 'paired agent. Pair the node.');
		}
		return self::build_run_plugin_installers_primitive($node);
	}

	/**
	 * Primitive path: NO PARAMETERS AT ALL.
	 *
	 * Both values the SSH step carries are dropped rather than translated:
	 *
	 *  - the site name, because the node knows what it is called. Under SSH it
	 *    was computed here from mgn_web_root, so a node was told its own name by
	 *    a remote party — as correct as a row someone else can edit, and since
	 *    the name becomes a filesystem path, as safe.
	 *  - PGPASSWORD, which existed only because sudo drops the caller's
	 *    environment. The agent is already root on the node.
	 *
	 * So nothing crosses but the node id and a name. Nothing the plane sends can
	 * influence what runs.
	 *
	 * The runner meets it there: it derives its own site root from where the file
	 * lives and reads its own database credentials out of the site config, so it
	 * needs neither an argument nor anything in the environment. SITENAME stays
	 * optional for the callers that still pass one — the Dockerfile CMD,
	 * install.sh, upgrade.php — which is why this primitive can send nothing at
	 * all and still have the plugin loop run.
	 *
	 * What the runner reports, JobResultProcessor::process_run_plugin_installers
	 * reads: the runner exits 0 on every path because it also runs at container
	 * start, where a failing installer must not stop a site from booting, so the
	 * job's colour comes from parsing its output rather than from its exit code.
	 */
	public static function build_run_plugin_installers_primitive($node) {
		return ['primitive' => 'run_plugin_installers', 'params' => []];
	}

	/**
	 * Which backup recovery key a node holds.
	 *
	 * PRIMITIVE ONLY, and it exists to close a hole this transport could not see
	 * in itself. Every backup is gated on backup_recovery_state
	 * (RecoveryKeyFleet::node_state), and that fact comes from
	 * BackupRecoveryKey::key_report() — PHP the agent cannot call. So a primitive
	 * check_status answered everything except the field backups depend on. The
	 * SSH check_status asks for it as one of its steps; the primitive one has no
	 * equivalent, which is why it is asked for separately here.
	 *
	 * It runs the node's own shipped reporting tool rather than anything new:
	 * set_recovery_key.php --report is reports-only (its write path was removed
	 * deliberately — a recovery key arriving from outside cannot be verified by
	 * the site receiving it), and the plane already parses its RECOVERY_KEY=
	 * line from the SSH path. One definition of what counts as proven, used by
	 * both transports.
	 */
	public static function build_recovery_key_report($node) {
		if (!self::has_primitive($node, 'recovery_key_report')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its recovery key over the agent channel: "
				. "no agent has paired with this plane. The SSH check_status asks for it as a step.");
		}
		return self::build_recovery_key_report_primitive($node);
	}

	public static function build_recovery_key_report_primitive($node) {
		return ['primitive' => 'recovery_key_report', 'params' => []];
	}

	/**
	 * Count what a site holds: the rows in every table, the files and bytes
	 * under each top-level directory, and whether its sealed secrets open
	 * (SiteCensus). Run on a source and its copy, SiteCensus::compare() says
	 * what differs. The node's own site_census.php does the counting, so there
	 * is one list of what is counted and what each machine keeps as its own.
	 * Read-only: it runs on a dormant copy and a frozen source alike.
	 */
	public static function build_site_census($node) {
		if (!self::has_primitive($node, 'site_census')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot count its site. "
				. AgentVocabulary::needs_newer_agent_text($node, ['site_census']));
		}
		return self::build_site_census_primitive($node);
	}

	public static function build_site_census_primitive($node) {
		return ['primitive' => 'site_census', 'params' => []];
	}

	/**
	 * Have a management node this one manages republish the release it runs
	 * and roll it out to its own nodes: none of them, the first in its order, or all
	 * (specs/release_from_one_page.md WP4). The node files its own publish
	 * request; nothing but the one word travels.
	 */
	public static function build_request_publish($node, string $deploy = 'all') {
		if (!in_array($deploy, ['none', 'first', 'all'], true)) {
			throw new Exception('deploy is none, first or all.');
		}
		if (!self::has_primitive($node, 'request_publish')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be asked to republish. "
				. AgentVocabulary::needs_newer_agent_text($node, ['request_publish']));
		}
		return self::build_request_publish_primitive($node, $deploy);
	}

	public static function build_request_publish_primitive($node, string $deploy = 'all') {
		return ['primitive' => 'request_publish', 'params' => ['deploy' => $deploy]];
	}

	/** Where a management node's own rollout of a release stands: a status word, four counts, a reason word. */
	public static function build_rollout_status($node, string $version = '') {
		if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
			throw new Exception('A rollout is asked after by its release number.');
		}
		if (!self::has_primitive($node, 'rollout_status')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot say where its rollout stands. "
				. AgentVocabulary::needs_newer_agent_text($node, ['rollout_status']));
		}
		return self::build_rollout_status_primitive($node, $version);
	}

	public static function build_rollout_status_primitive($node, string $version = '') {
		return ['primitive' => 'rollout_status', 'params' => ['version' => $version]];
	}

	/**
	 * Run the site's settings checks: whether its payment keys open and its
	 * Stripe webhook endpoints carry the events it needs, its mail services
	 * and domain records, Composer, and whether a hosted order can be
	 * fulfilled. The node's own site_validations.php runs them and answers a
	 * status, a reason word and declared detail words per check; nothing it
	 * says names a key, an account, a domain or an error. No parameters.
	 */
	public static function build_site_validations($node) {
		if (!self::has_primitive($node, 'site_validations')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot run its settings checks. "
				. AgentVocabulary::needs_newer_agent_text($node, ['site_validations']));
		}
		return self::build_site_validations_primitive($node);
	}

	public static function build_site_validations_primitive($node) {
		return ['primitive' => 'site_validations', 'params' => []];
	}

	/**
	 * How a node's first-boot install went: whether it finished, how its DNS
	 * and certificate steps ended, and the tail of the install log itself.
	 *
	 * The node reads a compiled-in list of the logs a first-boot install leaves
	 * (the Linode StackScript log, cloud-init's) and answers off the marker
	 * lines the installer prints. Nothing crosses the wire but the request: no
	 * path, no line count. An install log has only ever been readable by a
	 * shell on the box, which is the errand this exists to end.
	 *
	 * PRIMITIVE ONLY. The SSH way to read a log is `tail`, a command; there is
	 * no build_install_report_ssh and there never will be.
	 */
	public static function build_install_report($node) {
		if (!self::has_primitive($node, 'install_report')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its install. "
				. AgentVocabulary::needs_newer_agent_text($node, ['install_report']));
		}
		return self::build_install_report_primitive($node);
	}

	public static function build_install_report_primitive($node) {
		return ['primitive' => 'install_report', 'params' => []];
	}

	/**
	 * The machine a node runs on, as one bounded object: failed units, the
	 * expected units and their state, fail2ban's jails and ban counts, how many
	 * SSH logins failed in the last day (a COUNT, never who or from where),
	 * sshd's password and root-login posture, disk, memory, swap, whether a
	 * reboot is pending, and when unattended-upgrades last ran.
	 *
	 * The node runs maintenance_scripts/sysadmin_tools/host_report.sh from its
	 * own tree, verified against the release manifest, with no argv and no
	 * stdin. Nothing crosses the wire but the request: no unit, no jail, no
	 * path, no line count. What comes back is untrusted input from the node —
	 * JobResultProcessor::process_host_report caps every field on intake, and
	 * the Host card escapes every field on render.
	 *
	 * PRIMITIVE ONLY. There is no build_host_report_ssh and no API route, and
	 * there never will be: the SSH way to read a machine is a list of commands,
	 * which is the shape this vocabulary exists to end. A node whose reported
	 * vocabulary lacks the word is refused here with the fix in the message.
	 * Its own word rather than a part of check_status (agent_tier1_recipes.md,
	 * settled question Q2): check_status is the site, this is the machine.
	 */
	public static function build_host_report($node) {
		if (!self::has_primitive($node, 'host_report')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its host. "
				. AgentVocabulary::needs_newer_agent_text($node, ['host_report']));
		}
		return self::build_host_report_primitive($node);
	}

	public static function build_host_report_primitive($node) {
		return ['primitive' => 'host_report', 'params' => []];
	}

	/**
	 * The last lines of one of the site's own log files, read on the node,
	 * redacted there, and refused there when the owner's log-access switch is
	 * off (specs/agent_log_access.md §2.1). PRIMITIVE ONLY, like host_report,
	 * and for the same reason: the SSH way to read a log is a command.
	 *
	 * @param string $file     one of SITE_LOG_FILES' keys
	 * @param bool   $previous the most recent rotation instead of the current file
	 * @param int    $lines    1..LOG_MAX_COUNT
	 */
	public static function build_site_log($node, $file, $previous = false, $lines = 100) {
		if (!self::has_primitive($node, 'site_log')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot read its logs. "
				. AgentVocabulary::needs_newer_agent_text($node, ['site_log']));
		}
		self::assert_log_access($node);
		return self::build_site_log_primitive($node, $file, $previous, $lines);
	}

	public static function build_site_log_primitive($node, $file, $previous = false, $lines = 100) {
		$file = (string)$file;
		if (isset(self::SITE_LOG_VALUE_MIN_AGENT_VERSION[$file]) && !array_key_exists($file, self::site_log_files_for($node))) {
			$what = $file === 'access' ? 'its access log' : "its {$file} log";
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot read {$what}: its agent is "
				. ((string)AgentVocabulary::version($node) ?: 'of an unknown version') . ', and this needs '
				. self::SITE_LOG_VALUE_MIN_AGENT_VERSION[$file] . ' or newer.');
		}
		if (!array_key_exists($file, self::SITE_LOG_FILES)) {
			throw new Exception("'" . $file . "' is not a log file the node offers. Choose one of: "
				. implode(', ', array_keys(self::SITE_LOG_FILES)) . '.');
		}
		return ['primitive' => 'site_log', 'params' => [
			'file'     => $file,
			'previous' => (bool)$previous,
			'lines'    => self::bounded_log_count($lines, 'lines'),
		]];
	}

	/**
	 * The markers site_log_count counts, in the agent's order, with how the
	 * plane labels them. A mirror of primitives/observe_site_log_count.go: a
	 * name the node sends that is not here is dropped on intake.
	 */
	const SITE_LOG_COUNT_MARKERS = [
		'entry_script_missing'   => 'serve.php missing (Failed opening required)',
		'primary_script_unknown' => 'Primary script unknown',
		'permission_denied'      => 'Permission denied',
		'php_fatal'              => 'PHP Fatal error',
		'critical'               => 'CRITICAL logged',
		'error_logged'           => 'ERROR logged',
		'undefined_column'       => 'Undefined column',
		'transaction_left_open'  => 'TRANSACTION_LEFT_OPEN',
		'get_write'              => 'GET_WRITE',
		'get_mutation'           => 'GET_MUTATION',
		'dkim_unsigned'          => 'Mail sent unsigned (MailboxDkimSigner)',
		'authoritative_dns_fallback' => 'DNS read fell back to the system resolver (AuthoritativeDns)',
		'dns_reconciler_failed'  => 'DNS record write failed (DnsReconciler)',
	];

	/**
	 * How many times each known problem marker appears in the site's error log
	 * and its scheduled-task log since a time, read back through their
	 * rotations (site_log_count). The
	 * answer says how far back the read reached, so a check after an upgrade
	 * is answered whole or says it is not, where site_log's last 200 lines
	 * stop short of the upgrade on a busy site. Behind the owner's log-access
	 * switch, like site_log.
	 *
	 * @param int $since unix seconds, the window's start; its end is now
	 */
	public static function build_site_log_count($node, $since) {
		if (!self::has_primitive($node, 'site_log_count')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot count its log lines. "
				. AgentVocabulary::needs_newer_agent_text($node, ['site_log_count']));
		}
		self::assert_log_access($node);
		return self::build_site_log_count_primitive($node, $since);
	}

	public static function build_site_log_count_primitive($node, $since) {
		$since = (int)$since;
		if ($since <= 0 || $since > time()) {
			throw new Exception('Give a start time in the past.');
		}
		return ['primitive' => 'site_log_count', 'params' => ['since' => $since]];
	}

	/**
	 * The newest rows of one of the site's own log tables, from a compiled
	 * column list on the node, redacted there, refused there when the switch
	 * is off (specs/agent_log_access.md §2.2). Primitive only.
	 *
	 * @param string      $table one of LOG_TABLES' keys
	 * @param int         $rows  1..LOG_MAX_COUNT, or 1..LOG_EVENT_MAX_COUNT with an event
	 * @param string|null $event one of LOG_EVENTS' keys, table events only
	 * @param int|null    $hours 1..LOG_MAX_HOURS: only the last hours
	 * @param string|null $kind  one of LOG_ERROR_KINDS' keys, table errors only
	 * @param int|null    $older_than_hours 1..LOG_MAX_HOURS-1: only rows older than that many
	 *                    hours (the window then runs from hours, or LOG_MAX_HOURS, ago)
	 */
	public static function build_log_table_tail($node, $table, $rows = 50, $event = null, $hours = null, $kind = null, $older_than_hours = null) {
		if (!self::has_primitive($node, 'log_table_tail')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot read its log tables. "
				. AgentVocabulary::needs_newer_agent_text($node, ['log_table_tail']));
		}
		self::assert_log_access($node);
		if (($event !== null || $hours !== null)
				&& version_compare(AgentVocabulary::version($node) ?: '0', self::LOG_FILTER_AGENT, '<')) {
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot read its logs by event or time: that needs agent "
				. self::LOG_FILTER_AGENT . ' or newer. ' . AgentVocabulary::needs_newer_agent_text($node, []));
		}
		if (((string)$table === 'errors' || $kind !== null)
				&& version_compare(AgentVocabulary::version($node) ?: '0', self::LOG_ERRORS_AGENT, '<')) {
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot read its error table: that needs agent "
				. self::LOG_ERRORS_AGENT . ' or newer. ' . AgentVocabulary::needs_newer_agent_text($node, []));
		}
		if (((string)$table === 'outbox' || $older_than_hours !== null)
				&& version_compare(AgentVocabulary::version($node) ?: '0', self::LOG_WINDOW_AGENT, '<')) {
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot read its outbox or older log rows: that needs agent "
				. self::LOG_WINDOW_AGENT . ' or newer. ' . AgentVocabulary::needs_newer_agent_text($node, []));
		}
		if (in_array((string)$table, self::LOG_MAILBOX_TABLES, true)
				&& version_compare(AgentVocabulary::version($node) ?: '0', self::LOG_MAILBOX_AGENT, '<')) {
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot read its mailbox log: that needs agent "
				. self::LOG_MAILBOX_AGENT . ' or newer. ' . AgentVocabulary::needs_newer_agent_text($node, []));
		}
		if ((string)$table === 'installs'
				&& version_compare(AgentVocabulary::version($node) ?: '0', self::LOG_INSTALLS_AGENT, '<')) {
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot read its install history: that needs agent "
				. self::LOG_INSTALLS_AGENT . ' or newer. ' . AgentVocabulary::needs_newer_agent_text($node, []));
		}
		return self::build_log_table_tail_primitive($node, $table, $rows, $event, $hours, $kind, $older_than_hours);
	}

	public static function build_log_table_tail_primitive($node, $table, $rows = 50, $event = null, $hours = null, $kind = null, $older_than_hours = null) {
		$table = (string)$table;
		if (!array_key_exists($table, self::LOG_TABLES)) {
			throw new Exception("'" . $table . "' is not a log table the node offers. Choose one of: "
				. implode(', ', array_keys(self::LOG_TABLES)) . '.');
		}
		$params = ['table' => $table];
		if ($event !== null) {
			$event = (string)$event;
			if ($table !== 'events' || !array_key_exists($event, self::LOG_EVENTS)) {
				throw new Exception("'" . $event . "' is not an event the node can narrow its event log to. Choose one of: "
					. implode(', ', array_keys(self::LOG_EVENTS)) . ', on the event log.');
			}
			if (!is_numeric($rows) || (int)$rows < 1 || (int)$rows > self::LOG_EVENT_MAX_COUNT) {
				throw new Exception('Rows must be between 1 and ' . self::LOG_EVENT_MAX_COUNT . '.');
			}
			$params['rows'] = (int)$rows;
			$params['event'] = $event;
		} else {
			$params['rows'] = self::bounded_log_count($rows, 'rows');
		}
		if ($hours !== null) {
			if (!is_numeric($hours) || (int)$hours < 1 || (int)$hours > self::LOG_MAX_HOURS) {
				throw new Exception('Hours must be between 1 and ' . self::LOG_MAX_HOURS . '.');
			}
			$params['hours'] = (int)$hours;
		}
		if ($kind !== null) {
			$kind = (string)$kind;
			if ($table !== 'errors' || !array_key_exists($kind, self::LOG_ERROR_KINDS)) {
				throw new Exception("'" . $kind . "' is not a kind of error the node can narrow its error table to. Choose one of: "
					. implode(', ', array_keys(self::LOG_ERROR_KINDS)) . ', on the error table.');
			}
			$params['kind'] = $kind;
		}
		if ($older_than_hours !== null) {
			if (!is_numeric($older_than_hours) || (int)$older_than_hours != $older_than_hours
					|| (int)$older_than_hours < 1 || (int)$older_than_hours > self::LOG_MAX_HOURS - 1) {
				throw new Exception('Older than hours must be between 1 and ' . (self::LOG_MAX_HOURS - 1) . '.');
			}
			if (isset($params['hours']) && $params['hours'] <= (int)$older_than_hours) {
				throw new Exception('Hours must be greater than older than hours: the window runs from hours ago to older than hours ago.');
			}
			$params['older_than_hours'] = (int)$older_than_hours;
		}
		return ['primitive' => 'log_table_tail', 'params' => $params];
	}

	/**
	 * Why one unit is in the state it is in: its state, the result systemd
	 * recorded, its exit status and the last lines of its journal, read on the
	 * node and redacted there (specs/disk_headroom_and_unit_diagnosis.md § 8).
	 * PRIMITIVE ONLY, like host_report and the two log words.
	 *
	 * Behind the same owner switch as site_log, because it reads a log.
	 *
	 * With a window the node answers the first lines of it and how many lines
	 * the whole window holds: any part of the last week, at most an hour and
	 * 200 lines an answer. With a marker it answers one number over a window of
	 * up to a week, and no line.
	 *
	 * @param string      $unit           one of UNIT_JOURNAL_UNITS' keys
	 * @param int         $lines          1..LOG_MAX_COUNT
	 * @param int|null    $ago_minutes    where the window ends, minutes back from now (0..10080)
	 * @param int|null    $window_minutes how long it is (1..60, or 1..10080 with $count)
	 * @param string|null $count          one of UNIT_JOURNAL_COUNT_MARKERS' keys
	 */
	public static function build_unit_journal($node, $unit, $lines = 100, $ago_minutes = null, $window_minutes = null, $count = null) {
		if (!self::has_primitive($node, 'unit_journal')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot read a unit's journal. "
				. AgentVocabulary::needs_newer_agent_text($node, ['unit_journal']));
		}
		self::assert_log_access($node);
		if ((string)$unit === 'joinery-mail-gateway' && self::machine_has_no_site($node)) {
			throw new Exception("Node '{$node->get('mgn_slug')}' has no site, and the mail apps gateway's journal there "
				. "names the members of the sites it serves, so the node does not read it.");
		}
		return self::build_unit_journal_primitive($node, $unit, $lines, $ago_minutes, $window_minutes, $count);
	}

	public static function build_unit_journal_primitive($node, $unit, $lines = 100, $ago_minutes = null, $window_minutes = null, $count = null) {
		$unit = (string)$unit;
		// A unit name arrives from a card that renders whatever the node
		// reported failed, so it is checked against the list rather than
		// trusted for being on screen.
		$too_new = self::unit_too_new_for_agent($node, $unit);
		if ($too_new !== null) {
			throw new Exception($too_new);
		}
		if (!array_key_exists($unit, self::UNIT_JOURNAL_UNITS)) {
			throw new Exception("'" . $unit . "' is not a unit the node will read a journal for. Choose one of: "
				. implode(', ', array_keys(self::UNIT_JOURNAL_UNITS)) . '.');
		}
		$params = [
			'unit'  => $unit,
			'lines' => self::bounded_log_count($lines, 'lines'),
		];
		// The window and the count: integers in their ranges and a word from
		// the list, or the job is not built. No string moves the window.
		$windowed = ($ago_minutes !== null || $window_minutes !== null || $count !== null);
		if ($windowed) {
			$agent = (string)AgentVocabulary::version($node);
			if ($agent === '' || version_compare($agent, self::UNIT_JOURNAL_WINDOW_MIN_AGENT_VERSION, '<')) {
				throw new Exception("Node '{$node->get('mgn_slug')}' reads only the newest lines of a journal: a window or a count needs agent "
					. self::UNIT_JOURNAL_WINDOW_MIN_AGENT_VERSION . ' or newer.');
			}
			if ($count !== null) {
				if (!is_string($count) || !array_key_exists($count, self::UNIT_JOURNAL_COUNT_MARKERS)) {
					throw new Exception('That is not something a journal can be counted for. Choose one of: '
						. implode(', ', array_keys(self::UNIT_JOURNAL_COUNT_MARKERS)) . '.');
				}
				$params['count'] = $count;
			}
			if ($ago_minutes !== null) {
				if (!is_int($ago_minutes) || $ago_minutes < 0 || $ago_minutes > self::UNIT_JOURNAL_MAX_AGO_MINUTES) {
					throw new Exception('A window ends between 0 and ' . self::UNIT_JOURNAL_MAX_AGO_MINUTES . ' minutes ago.');
				}
				$params['ago_minutes'] = $ago_minutes;
			}
			if ($window_minutes !== null) {
				$longest = ($count !== null) ? self::UNIT_JOURNAL_MAX_AGO_MINUTES : self::UNIT_JOURNAL_MAX_WINDOW_MINUTES;
				if (!is_int($window_minutes) || $window_minutes < 1 || $window_minutes > $longest) {
					throw new Exception('A window is between 1 and ' . $longest . ' minutes long'
						. ($count !== null ? '.' : '; a longer one is for a count.'));
				}
				$params['window_minutes'] = $window_minutes;
			}
		}
		return ['primitive' => 'unit_journal', 'params' => $params];
	}

	/**
	 * Whether one site container's host converger is running, read by the
	 * machine it runs on: its last run and outcome, its stamp, the code check,
	 * its cron entry and cron, and the last lines of its log, redacted there
	 * (agent 1.98.0). PRIMITIVE ONLY. It reads one site, so that site's own
	 * log-access switch decides, and the machine asks the site itself (agent
	 * 1.102.0). The machine's own switch is not that site's owner's, so it is
	 * not checked here.
	 *
	 * @param string $site  the site container's name; the machine refuses one
	 *                      that is not a site container on it
	 * @param int    $lines 1..LOG_MAX_COUNT
	 */
	public static function build_site_converger($node, $site, $lines = 100) {
		if (!self::has_primitive($node, 'site_converger')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot read a site container's converger. "
				. AgentVocabulary::needs_newer_agent_text($node, ['site_converger']));
		}
		return self::build_site_converger_primitive($node, $site, $lines);
	}

	public static function build_site_converger_primitive($node, $site, $lines = 100) {
		$site = (string)$site;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $site)) {
			throw new Exception("'" . mb_substr($site, 0, 60) . "' is not a site container name.");
		}
		return ['primitive' => 'site_converger', 'params' => [
			'site'  => $site,
			'lines' => self::bounded_log_count($lines, 'lines'),
		]];
	}

	/**
	 * The units restart_unit may restart, and how the plane labels them. A
	 * mirror of restartUnitUnits in the agent (primitives/operate_restart_unit.go)
	 * and UNITS in restart_unit.sh: host_report's expected units, then the mail
	 * apps gateway (host_report's mail_gateway). The agent is never among them (it restarts only through restart_agent), nor sshd.
	 */
	const RESTART_UNIT_UNITS = [
		'fail2ban'   => 'fail2ban',
		'apache2'    => 'Apache',
		'php-fpm'    => 'PHP-FPM',
		'cron'       => 'cron',
		'postgresql' => 'PostgreSQL',
		'joinery-mail-gateway' => 'Mail apps gateway',
	];

	/**
	 * Restart one of the host's expected units, reporting its state before and
	 * after (specs/agent_recipes_and_vocabulary.md, First words). PRIMITIVE
	 * ONLY; the node's service_health recipe runs the same word on its own.
	 */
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
			throw new Exception("'" . $unit . "' is not a service the node will restart. Choose one of: "
				. implode(', ', array_keys(self::RESTART_UNIT_UNITS)) . '.');
		}
		return ['primitive' => 'restart_unit', 'params' => ['unit' => $unit]];
	}

	/**
	 * Restart one of a Docker host's site containers (a container whose name
	 * is its SITENAME; the node refuses any other). PRIMITIVE ONLY, to the
	 * host's own machine-posture agent.
	 */
	/**
	 * Ask another management node to adopt this node's machine (move_to_plane,
	 * agent 1.67.0). The machine stages a key for that management node, files
	 * the join there under this node's slug (so an approval there gives it the
	 * same name and its backups keep their folder), and answers the fingerprint
	 * to compare before approving. It stays with this management node until the
	 * other one approves; then it says goodbye here and restarts onto the new
	 * one. For a machine with no site this is the only way to move it without a
	 * shell; a site can also move from its own Management Node page.
	 */
	public static function build_move_to_plane($node, $url) {
		if (!self::has_primitive($node, 'move_to_plane')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be moved to another management node from here. "
				. AgentVocabulary::needs_newer_agent_text($node, ['move_to_plane']));
		}
		return self::build_move_to_plane_primitive($node, $url);
	}

	public static function build_move_to_plane_primitive($node, $url) {
		$url = rtrim(trim((string)$url), '/');
		if (!preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?$#', $url)) {
			throw new Exception('Give the other management node\'s address: https, a host name and an optional port, nothing after it (https://manage.example.com).');
		}
		if (strcasecmp(parse_url($url, PHP_URL_HOST) ?: '', parse_url(ProvisioningSetup::selfApiUrl(), PHP_URL_HOST) ?: '') === 0) {
			throw new Exception('That is this management node. Give the address of the one the machine is moving to.');
		}
		return ['primitive' => 'move_to_plane', 'params' => [
			'management_node' => $url,
			'name'            => (string)$node->get('mgn_slug'),
		]];
	}

	public static function build_restart_container($node, $name) {
		if (!self::has_primitive($node, 'restart_container')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot restart a container. "
				. AgentVocabulary::needs_newer_agent_text($node, ['restart_container']));
		}
		return self::build_restart_container_primitive($node, $name);
	}

	public static function build_restart_container_primitive($node, $name) {
		$name = (string)$name;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a container name the node will accept.");
		}
		return ['primitive' => 'restart_container', 'params' => ['name' => $name]];
	}

	/**
	 * Replace one site's container on its host with a new one on the host's
	 * current base image, building first, keeping its volumes, run spec,
	 * environment and signed manifest; rolled back onto the previous image
	 * when the new one does not come up (specs/multi_tenant_host_hardening.md
	 * D9). Addressed to the HOST's own agent: the site's agent lives inside
	 * the container being replaced.
	 */
	public static function build_recreate_site($host_node, $name) {
		if (!self::has_primitive($host_node, 'recreate_site')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot replace a site's container. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['recreate_site']));
		}
		return self::build_recreate_site_primitive($name);
	}

	public static function build_recreate_site_primitive($name) {
		$name = (string)$name;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a site name the host will accept.");
		}
		return ['primitive' => 'recreate_site', 'params' => ['name' => $name]];
	}

	/**
	 * Stop a switch-over's old container on its host and keep it stopped, or
	 * start it again (site_copy.md WP14). Addressed to the HOST's own agent:
	 * the container's agent lives inside what is being stopped.
	 */
	public static function build_hold_container($host_node, $name, $action) {
		if (!self::has_primitive($host_node, 'hold_container')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot stop a container and keep it stopped. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['hold_container']));
		}
		return self::build_hold_container_primitive($name, $action);
	}

	public static function build_hold_container_primitive($name, $action) {
		$name = (string)$name;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a container name the host will accept.");
		}
		if (!in_array($action, ['stop', 'start'], true)) {
			throw new Exception("A container is held with stop or start, not '" . $action . "'.");
		}
		return ['primitive' => 'hold_container', 'params' => ['action' => $action, 'name' => $name]];
	}

	/**
	 * Install a dormant copy of a site as a container on a host
	 * (specs/site_container_engine.md D9). Addressed to the HOST's own agent,
	 * which fetches the source's release from this management node, verifies
	 * it before anything in it runs, and installs the copy quiet from its
	 * first process. The new site joins the host's own management node: no
	 * address is sent. $p: name, domain, port, release, copy_of, copy_of_key,
	 * and memory ('' for none).
	 */
	public static function build_site_install($host_node, array $p) {
		if (!self::has_primitive($host_node, 'site_install')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot install a copy of a site. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['site_install']));
		}
		return self::build_site_install_primitive($p);
	}

	public static function build_site_install_primitive(array $p) {
		$name = (string)($p['name'] ?? '');
		$domain = strtolower((string)($p['domain'] ?? ''));
		$port = (int)($p['port'] ?? 0);
		$release = (string)($p['release'] ?? '');
		$copy_of = (int)($p['copy_of'] ?? 0);
		$copy_key = (string)($p['copy_of_key'] ?? '');
		$memory = (string)($p['memory'] ?? '');
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a site name the host will install.");
		}
		if (!preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
			throw new Exception("'" . $domain . "' is not a domain a copy can be installed for.");
		}
		if ($port < 1024 || $port > 65000) {
			throw new Exception('A copy\'s container needs a port on its host (1024 to 65000), not ' . $port . '.');
		}
		if (!preg_match('/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,6}$/', $release)) {
			throw new Exception('A copy is installed at its source\'s exact release (X.Y.Z), not \'' . $release . '\'.');
		}
		if ($copy_of <= 0) {
			throw new Exception('A copy needs the node id of the site it copies.');
		}
		if (!preg_match('#^[A-Za-z0-9+/]{43}=$#', $copy_key)) {
			throw new Exception('A copy needs its source\'s agent public key, which its install records to check every vouch by.');
		}
		if ($memory !== '' && !preg_match('/^[1-9][0-9]{0,5}[mg]$/', $memory)) {
			throw new Exception("'" . $memory . "' is not a memory limit the host will set (a number and m or g).");
		}
		$params = ['name' => $name, 'domain' => $domain, 'port' => $port, 'release' => $release,
			'copy_of' => $copy_of, 'copy_of_key' => $copy_key];
		if ($memory !== '') { $params['memory'] = $memory; }
		return ['primitive' => 'site_install', 'params' => $params];
	}

	/**
	 * Install a new, live site as a container on a host: a sold Starter site
	 * (specs/starter_tier.md, Launch scope step 3). Addressed to the HOST's own
	 * agent, which fetches the release from this management node, verifies it
	 * before anything in it runs, and installs the site with the buyer's admin
	 * account. The job carries no password: its admin_password is the slot
	 * __SM_ADMIN_PASSWORD_<provision>__, which AgentChannelEndpoint opens from
	 * the provision's sealed column into the signed hand-out alone; the agent
	 * gives it to install.sh on stdin. $p: name, domain, port, release,
	 * admin_email, provision_id, memory, cpus, disk (all required: a starter
	 * site always has its limits).
	 */
	public static function build_site_create($host_node, array $p) {
		if (!self::has_primitive($host_node, 'site_create')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot install a new site. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['site_create']));
		}
		return self::build_site_create_primitive($p);
	}

	public static function build_site_create_primitive(array $p) {
		$name = (string)($p['name'] ?? '');
		$domain = strtolower((string)($p['domain'] ?? ''));
		$port = (int)($p['port'] ?? 0);
		$release = (string)($p['release'] ?? '');
		$email = (string)($p['admin_email'] ?? '');
		$provision_id = (int)($p['provision_id'] ?? 0);
		$memory = (string)($p['memory'] ?? '');
		$cpus = (string)($p['cpus'] ?? '');
		$disk = (string)($p['disk'] ?? '');
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a site name the host will install.");
		}
		if (!preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
			throw new Exception("'" . $domain . "' is not a domain a site can be installed for.");
		}
		if ($port < 1024 || $port > 65000) {
			throw new Exception('A site\'s container needs a port on its host (1024 to 65000), not ' . $port . '.');
		}
		if (!preg_match('/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,6}$/', $release)) {
			throw new Exception('A site is installed at an exact release (X.Y.Z), not \'' . $release . '\'.');
		}
		if (!preg_match('/^[A-Za-z0-9._+-]+@([A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/', $email)) {
			throw new Exception("'" . $email . "' is not an admin address the host will accept.");
		}
		if ($provision_id <= 0) {
			throw new Exception('A new site names the provision whose sealed first password it is handed.');
		}
		if (!preg_match('/^[1-9][0-9]{0,5}[mg]$/', $memory)) {
			throw new Exception("'" . $memory . "' is not a memory limit the host will set (a number and m or g).");
		}
		if (!preg_match('/^[0-9]{1,2}(\.[0-9]{1,2})?$/', $cpus)) {
			throw new Exception("'" . $cpus . "' is not a processor ceiling the host will set (1, 0.5).");
		}
		if (!preg_match('/^[1-9][0-9]{0,5}[MG]$/', $disk)) {
			throw new Exception("'" . $disk . "' is not a disk allowance the host will set (5G, 512M).");
		}
		return ['primitive' => 'site_create', 'params' => ['name' => $name, 'domain' => $domain, 'port' => $port,
			'release' => $release, 'admin_email' => $email,
			'admin_password' => '__SM_ADMIN_PASSWORD_' . $provision_id . '__',
			'memory' => $memory, 'cpus' => $cpus, 'disk' => $disk]];
	}

	/**
	 * The host's half of one of its site containers' quiet state
	 * (specs/site_container_engine.md D9): on, for a switch-over, holds every
	 * account but the site's root off the network from outside; off lifts it,
	 * a dormant copy's included, and the host refuses while the site still
	 * says it is quiet. A copy's own record is its install's, never this
	 * word's. Addressed to the HOST's own agent.
	 */
	public static function build_site_quiet_host($host_node, $name, $action, $reason = '') {
		if (!self::has_primitive($host_node, 'site_quiet_host')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot hold a site container quiet. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['site_quiet_host']));
		}
		return self::build_site_quiet_host_primitive($name, $action, $reason);
	}

	/**
	 * A container site's own certificate, staged inside its container for its
	 * copy's export, or taken back out (specs/site_copy_anything_to_anything.md
	 * D4). The certificate lives on the host, which ends TLS for the site; the
	 * export, made inside the container, carries what is staged there, sealed
	 * to the copy. The host stages only a lineage naming the domain it serves
	 * that container at, and never its ACME account. Addressed to the HOST's own
	 * agent.
	 */
	public static function build_site_certificate_stage($host_node, $name, $action, $domain = '') {
		if (!self::has_primitive($host_node, 'site_certificate_stage')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot hand a site its certificate for a copy. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['site_certificate_stage']));
		}
		return self::build_site_certificate_stage_primitive($name, $action, $domain);
	}

	public static function build_site_certificate_stage_primitive($name, $action, $domain = '') {
		$name = (string)$name;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a site container's name.");
		}
		if ($action === 'clear') {
			return ['primitive' => 'site_certificate_stage', 'params' => ['action' => 'clear', 'name' => $name]];
		}
		if ($action !== 'stage') {
			throw new Exception("site_certificate_stage: unknown action '{$action}'.");
		}
		$domain = strtolower(trim((string)$domain));
		if (!preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
			throw new Exception("'{$domain}' is not a domain a certificate is staged for.");
		}
		return ['primitive' => 'site_certificate_stage', 'params' => ['action' => 'stage', 'name' => $name, 'domain' => $domain]];
	}

	/**
	 * Remove a dormant copy from its host (specs/site_container_engine.md D9):
	 * the host refuses unless it records the site as a copy, which only the
	 * copy's install writes. Addressed to the HOST's own agent.
	 */
	public static function build_discard_copy($host_node, $name) {
		if (!self::has_primitive($host_node, 'discard_copy')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot remove a dormant copy. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['discard_copy']));
		}
		return self::build_discard_copy_primitive($name);
	}

	public static function build_discard_copy_primitive($name) {
		$name = (string)$name;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a site name the host will discard.");
		}
		return ['primitive' => 'discard_copy', 'params' => ['name' => $name]];
	}

	public static function build_site_quiet_host_primitive($name, $action, $reason = '') {
		$name = (string)$name;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a container name the host will accept.");
		}
		if ($action === 'on') {
			if ($reason !== 'switchover') {
				throw new Exception('A site is held quiet by its host for a switch-over, not \'' . $reason . '\'; a copy is quiet from its install.');
			}
			return ['primitive' => 'site_quiet_host', 'params' => ['action' => 'on', 'name' => $name, 'reason' => $reason]];
		}
		if ($action !== 'off' || $reason !== '') {
			throw new Exception('A site\'s quiet is held with on and a reason, or lifted with off alone.');
		}
		return ['primitive' => 'site_quiet_host', 'params' => ['action' => 'off', 'name' => $name]];
	}

	/**
	 * Change one of a host's sites' limits without rebuilding it
	 * (multi_tenant_docker_hosts WP6): its memory, its CPU ceiling and its disk
	 * allowance, each a value, none to lift it, or keep (an empty field) to
	 * leave it. Addressed to the HOST's own agent, which runs site_limits.sh;
	 * the host checks each value again, and refuses what install.sh site
	 * would.
	 */
	public static function build_site_limits($host_node, $name, $memory, $cpus, $disk) {
		if (!self::has_primitive($host_node, 'site_limits')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot change a site's limits. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['site_limits']));
		}
		return self::build_site_limits_primitive($name, $memory, $cpus, $disk);
	}

	public static function build_site_limits_primitive($name, $memory, $cpus, $disk) {
		$name = (string)$name;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a site name the host will accept.");
		}
		$values = array();
		foreach (array(
				'memory' => array($memory, '/^[0-9]{1,6}[bkmg]?$/', 'a memory size (512m, 1g)'),
				'cpus'   => array($cpus, '/^([0-9]{1,3}(\.[0-9]{1,3})?|\.[0-9]{1,3})$/', 'a CPU ceiling in cores (0.5, 1.0)'),
				'disk'   => array($disk, '/^[0-9]{1,6}[mgt]$/', 'a disk size (500m, 4g)'),
			) as $key => $spec) {
			$v = strtolower(trim((string)$spec[0]));
			if ($v === '' || $v === 'keep') {
				$values[$key] = 'keep';
			} elseif ($v === 'none' || preg_match($spec[1], $v)) {
				$values[$key] = $v;
			} else {
				throw new Exception("'" . mb_substr((string)$spec[0], 0, 32) . "' is not " . $spec[2] . ", none, or empty to keep it.");
			}
		}
		if ($values === array('memory' => 'keep', 'cpus' => 'keep', 'disk' => 'keep')) {
			throw new Exception('Give at least one limit to change.');
		}
		return ['primitive' => 'site_limits', 'params' => ['name' => $name] + $values];
	}

	/**
	 * Show the plain suspended page for one of a host's sites in place of the
	 * site, or take it down again (multi_tenant_docker_hosts WP8). Addressed to
	 * the HOST's own agent: the proxy in front of the site is the host's.
	 */
	public static function build_suspended_page($host_node, $name, $action) {
		if (!self::has_primitive($host_node, 'suspended_page')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot show a site's suspended page. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['suspended_page']));
		}
		return self::build_suspended_page_primitive($name, $action);
	}

	public static function build_suspended_page_primitive($name, $action) {
		$name = (string)$name;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a site name the host will accept.");
		}
		if (!in_array($action, ['show', 'clear'], true)) {
			throw new Exception("A suspended page is shown or cleared, not '" . $action . "'.");
		}
		return ['primitive' => 'suspended_page', 'params' => ['action' => $action, 'name' => $name]];
	}

	/**
	 * The outbound limits' figures a machine this plane creates is installed
	 * with (node_outbound_and_transfer WP5): install.sh docker and server
	 * flags from the plane's provisioning settings, each left out when empty
	 * or not a figure (install.sh's own default then holds), and always
	 * --outbound-set-by=plane: the figures are this plane's, so each site's
	 * settings page sends its admin here rather than to a shell on a machine
	 * they cannot reach. A leading space per flag.
	 */
	public static function outbound_install_flags() {
		$settings = Globalvars::get_instance();
		$flags = '';
		foreach ([
			'server_manager_outbound_ceiling_mbit' => ['--outbound-ceiling=', '/^([1-9][0-9]{0,5}|off)$/'],
			'server_manager_outbound_conn_rate'    => ['--outbound-conn-rate=', '/^[1-9][0-9]{0,6}$/'],
			'server_manager_outbound_conn_burst'   => ['--outbound-conn-burst=', '/^[1-9][0-9]{0,6}$/'],
			'server_manager_outbound_open_conns'   => ['--outbound-open-conns=', '/^[1-9][0-9]{0,6}$/'],
		] as $name => list($flag, $pattern)) {
			$v = trim((string)$settings->get_setting($name, true, true));
			if (preg_match($pattern, $v)) {
				$flags .= ' ' . $flag . $v;
			}
		}
		return $flags . ' --outbound-set-by=plane';
	}

	/**
	 * Turn a machine's outbound limits on or off, or set their figures
	 * (node_outbound_and_transfer WP5): the machine's own, or one container
	 * site's. Addressed to the agent of the machine that holds the limits: a
	 * Docker host's own agent, or a bare-metal site's, which is the machine's.
	 *
	 * $params: action (on|off|set); for set, any of ceiling (Mbit/s, off or
	 * default), conn_rate, conn_burst, open_conns (a whole number or default),
	 * and site (a container site on this host). Empty figures are left out.
	 */
	public static function build_outbound_limits($node, array $params) {
		if (!self::has_primitive($node, 'outbound_limits')) {
			throw new Exception(
				"The agent on '{$node->get('mgn_slug')}' cannot change its outbound limits. "
				. AgentVocabulary::needs_newer_agent_text($node, ['outbound_limits']));
		}
		return self::build_outbound_limits_primitive($params);
	}

	public static function build_outbound_limits_primitive(array $params) {
		$action = (string)($params['action'] ?? '');
		if (!in_array($action, ['on', 'off', 'set'], true)) {
			throw new Exception("Outbound limits are turned on, off, or set; not '" . $action . "'.");
		}
		$out = ['action' => $action];
		if ($action !== 'set') {
			return ['primitive' => 'outbound_limits', 'params' => $out];
		}
		$words = [
			'ceiling'    => ['/^([1-9][0-9]{0,5}|off|default)$/', 'a speed ceiling: a whole number of Mbit/s, off, or default'],
			'conn_rate'  => ['/^([1-9][0-9]{0,6}|default)$/', 'new connections a second: a whole number, or default'],
			'conn_burst' => ['/^([1-9][0-9]{0,6}|default)$/', 'the burst above the rate: a whole number, or default'],
			'open_conns' => ['/^([1-9][0-9]{0,6}|default)$/', 'connections open at once: a whole number, or default'],
		];
		foreach ($words as $name => list($pattern, $what)) {
			$v = trim((string)($params[$name] ?? ''));
			if ($v === '') { continue; }
			if (!preg_match($pattern, $v)) {
				throw new Exception("'" . $v . "' is not " . $what . '.');
			}
			$out[$name] = $v;
		}
		if (count($out) === 1) {
			throw new Exception('Give at least one figure to set: the speed ceiling, the connection rate, the burst, or the connections open at once.');
		}
		$site = trim((string)($params['site'] ?? ''));
		if ($site !== '') {
			if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $site)) {
				throw new Exception("'" . $site . "' is not a site name the host will accept.");
			}
			$out['site'] = $site;
		}
		return ['primitive' => 'outbound_limits', 'params' => $out];
	}

	/**
	 * The core installers run_installer may name: a mirror of the runner's
	 * CORE_INSTALLERS and the agent's runInstallerCore. A plugin's
	 * host_installer is named plugin:NAME, and the node's runner runs it only
	 * when that plugin is active there and declares one.
	 */
	const RUN_INSTALLER_CORE = [
		'install_agent.sh'          => 'Agent',
		'install_parser_jail.sh'    => 'Parser jail',
		'install_unseal_daemon.sh'  => 'Unseal daemon',
		'install_host_converger.sh' => 'Host timer',
		'render_vhost.sh'           => 'Site vhost',
		'host_housekeeping.sh'      => 'Host housekeeping (fail2ban, Apache, PHP, journald)',
		'host_swap.sh'              => 'Swap (compressed memory)',
		'site_housekeeping.sh'      => 'Site housekeeping (log rotation, scheduled tasks)',
	];

	/**
	 * Lift one fail2ban ban on the node: one address, in one of the machine's
	 * own jails. PRIMITIVE ONLY. The address is sent in its canonical
	 * spelling; the node takes the jail only if its fail2ban lists it.
	 */
	public static function build_unban_address($node, $jail, $address) {
		if (!self::has_primitive($node, 'unban_address')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot lift a ban. "
				. AgentVocabulary::needs_newer_agent_text($node, ['unban_address']));
		}
		return self::build_unban_address_primitive($node, $jail, $address);
	}

	public static function build_unban_address_primitive($node, $jail, $address) {
		// Read as given, not trimmed: a name with a line break or a space around
		// it is not a jail name, and is refused rather than tidied.
		$jail = (string)$jail;
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/D', $jail)) {
			throw new Exception("'" . substr($jail, 0, 64) . "' is not a jail name.");
		}
		$packed = @inet_pton(trim((string)$address));
		if ($packed === false) {
			throw new Exception("'" . substr((string)$address, 0, 64) . "' is not an IPv4 or IPv6 address.");
		}
		return ['primitive' => 'unban_address', 'params' => ['jail' => $jail, 'address' => inet_ntop($packed)]];
	}

	/**
	 * The files reclaim_managed_file may put back, each with the installer
	 * that owns it. A mirror of reclaimFiles in the agent and the case table
	 * in reclaim_managed_file.sh; every one is also on FILE_HEAD_FILES.
	 * apache2.conf is never here (owner, 2026-09-23): nothing on the machine
	 * can rebuild it once it is moved aside.
	 */
	const RECLAIM_FILES = [
		'fail2ban_jail_local'     => 'host_housekeeping.sh',
		'fail2ban_joinery_sshd'   => 'host_housekeeping.sh',
		'fail2ban_joinery_apache' => 'host_housekeeping.sh',
		'apache_remoteip'         => 'host_housekeeping.sh',
		'apache_mpm_event'        => 'host_housekeeping.sh',
		'journald_size_limit'     => 'host_housekeeping.sh',
		'php_fpm_ini'             => 'host_housekeeping.sh',
		'apache_site'             => 'render_vhost.sh',
		'cron_agent'              => 'install_agent.sh',
		'logrotate_site'          => 'site_housekeeping.sh',
		'cron_site'               => 'site_housekeeping.sh',
	];

	/**
	 * Put one host file back to the platform's definition: the node moves it
	 * aside to a dated copy and runs the installer that owns it. PRIMITIVE
	 * ONLY. The driver reads the file with file_head first.
	 */
	public static function build_reclaim_managed_file($node, $file) {
		if (!self::has_primitive($node, 'reclaim_managed_file')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot reset a host file. "
				. AgentVocabulary::needs_newer_agent_text($node, ['reclaim_managed_file']));
		}
		return self::build_reclaim_managed_file_primitive($node, $file);
	}

	public static function build_reclaim_managed_file_primitive($node, $file) {
		$file = (string)$file;
		if (!array_key_exists($file, self::RECLAIM_FILES)) {
			throw new Exception("'" . $file . "' is not a file the node will reset. Choose one of: "
				. implode(', ', array_keys(self::RECLAIM_FILES)) . '.');
		}
		return ['primitive' => 'reclaim_managed_file', 'params' => ['file' => $file]];
	}

	/**
	 * Run one installer by name through the host runner, and return the
	 * transcript. PRIMITIVE ONLY.
	 *
	 * @param string $name a key of RUN_INSTALLER_CORE, or plugin:NAME
	 */
	public static function build_run_installer($node, $name) {
		if (!self::has_primitive($node, 'run_installer')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot run a single installer. "
				. AgentVocabulary::needs_newer_agent_text($node, ['run_installer']));
		}
		return self::build_run_installer_primitive($node, $name);
	}

	public static function build_run_installer_primitive($node, $name) {
		$name = (string)$name;
		if (!array_key_exists($name, self::RUN_INSTALLER_CORE)
				&& !preg_match('/^plugin:[a-z][a-z0-9_]{1,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not an installer the node will run. Choose one of: "
				. implode(', ', array_keys(self::RUN_INSTALLER_CORE)) . ', or plugin:NAME.');
		}
		return ['primitive' => 'run_installer', 'params' => ['name' => $name]];
	}

	/**
	 * The host configuration files file_head may read, and how the plane
	 * labels them. A mirror of fileHeadFiles in the agent
	 * (primitives/observe_file_head.go), which IS the readable table of
	 * specs/agent_recipes_and_vocabulary.md, Host files. The node refuses
	 * anything outside its own list whatever this says.
	 */
	const FILE_HEAD_FILES = [
		'fail2ban_jail_local'     => 'fail2ban jail.local',
		'fail2ban_joinery_sshd'   => 'fail2ban joinery-sshd.local',
		'fail2ban_joinery_apache' => 'fail2ban joinery-apache.local',
		'apache_site'             => 'Apache site vhost',
		'apache_site_ssl'         => 'Apache site vhost (certbot, -le-ssl)',
		'apache2_conf'            => 'apache2.conf',
		'apache_mpm_event'        => 'Apache mpm_event.conf',
		'apache_remoteip'         => 'Apache joinery-remoteip.conf',
		'apache_http2'            => 'Apache joinery-http2.conf (HTTP/2 settings)',
		'apache_uploads'          => 'Apache joinery-uploads.conf (how an upload is received)',
		'php_fpm_ini'             => 'PHP-FPM php.ini (settings only)',
		'journald_size_limit'     => 'journald size-limit.conf',
		'logrotate_site'          => 'logrotate for the site',
		'cron_site'               => 'cron for the site',
		'cron_agent'              => 'cron for the agent',
		'cron_certbot'            => 'cron for certbot',
		'apt_auto_upgrades'       => 'apt 20auto-upgrades',
		'apt_unattended_upgrades' => 'apt 50unattended-upgrades',
		'docker_daemon'           => 'docker daemon.json',
		'sysctl_security'         => 'sysctl 99-security.conf',
		'postfix_main'            => 'Postfix main.cf',
		'postfix_master'          => 'Postfix master.cf',
		'rspamd_actions'          => 'rspamd actions.conf',
		'rspamd_classifier_bayes' => 'rspamd classifier-bayes.conf (Bayes switched off; learning is in the app)',
		'rspamd_dkim_signing'     => 'rspamd dkim_signing.conf (signing of outgoing mail)',
		'rspamd_milter_headers'   => 'rspamd milter_headers.conf',
		'rspamd_options'          => 'rspamd override.d options.inc',
		'rspamd_rbl'              => 'rspamd rbl.conf (Spamhaus lookups)',
		'rspamd_worker_proxy'     => 'rspamd worker-proxy.inc',
	];

	/** The agent's cap on file_head lines. */
	const FILE_HEAD_MAX_LINES = 400;

	/**
	 * The first lines of one host configuration file, redacted on the node.
	 * Behind the owner's log-access switch, like site_log.
	 *
	 * @param string      $file  a key of FILE_HEAD_FILES
	 * @param int         $lines 1..FILE_HEAD_MAX_LINES
	 * @param string|null $site  for a per-site file on a machine with no site
	 *                           of its own (a Docker host's proxy vhosts)
	 */
	public static function build_file_head($node, $file, $lines = 200, $site = null) {
		if (!self::has_primitive($node, 'file_head')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot read a configuration file. "
				. AgentVocabulary::needs_newer_agent_text($node, ['file_head']));
		}
		self::assert_log_access($node);
		return self::build_file_head_primitive($node, $file, $lines, $site);
	}

	public static function build_file_head_primitive($node, $file, $lines = 200, $site = null) {
		$file = (string)$file;
		if (!array_key_exists($file, self::FILE_HEAD_FILES)) {
			throw new Exception("'" . $file . "' is not a file the node will read. Choose one of: "
				. implode(', ', array_keys(self::FILE_HEAD_FILES)) . '.');
		}
		$lines = (int)$lines;
		if ($lines < 1 || $lines > self::FILE_HEAD_MAX_LINES) {
			throw new Exception('lines must be between 1 and ' . self::FILE_HEAD_MAX_LINES . '.');
		}
		$params = ['file' => $file, 'lines' => $lines];
		if ($site !== null && $site !== '') {
			if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', (string)$site)) {
				throw new Exception("'" . $site . "' is not a site name.");
			}
			$params['site'] = (string)$site;
		}
		return ['primitive' => 'file_head', 'params' => $params];
	}

	/**
	 * One table of the node's own database, described by the database: whether
	 * it exists, its columns, its indexes and its row count. No SQL travels.
	 */
	public static function build_schema_probe($node, $table) {
		if (!self::has_primitive($node, 'schema_probe')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot describe a table. "
				. AgentVocabulary::needs_newer_agent_text($node, ['schema_probe']));
		}
		return self::build_schema_probe_primitive($node, $table);
	}

	public static function build_schema_probe_primitive($node, $table) {
		$table = (string)$table;
		if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/', $table)) {
			throw new Exception("'" . $table . "' is not a table name.");
		}
		return ['primitive' => 'schema_probe', 'params' => ['table' => $table]];
	}

	/** The viewers page_probe renders as. */
	const PAGE_PROBE_VIEWERS = ['anonymous' => 'Anonymous visitor', 'member' => 'Member', 'admin' => 'Administrator'];

	/**
	 * Render one of the node's own pages as a throwaway viewer and report
	 * facts about the render (specs/agent_recipes_and_vocabulary.md,
	 * page_probe). The node refuses a page not on its own list or one that
	 * acts on arrival; this refuses anything not shaped like a page first.
	 */
	public static function build_page_probe($node, $page, $viewer) {
		if (!self::has_primitive($node, 'page_probe')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot probe a page. "
				. AgentVocabulary::needs_newer_agent_text($node, ['page_probe']));
		}
		return self::build_page_probe_primitive($node, $page, $viewer);
	}

	public static function build_page_probe_primitive($node, $page, $viewer) {
		$page = '/' . ltrim(trim((string)$page), '/');
		if (!preg_match('#^/([a-z0-9_-]{1,80}(/[a-z0-9_-]{1,80}){0,5})?$#', $page)) {
			throw new Exception("'" . $page . "' is not a page path (no query string, lowercase, at most six segments).");
		}
		if (!array_key_exists((string)$viewer, self::PAGE_PROBE_VIEWERS)) {
			throw new Exception("'" . $viewer . "' is not a viewer. Choose one of: " . implode(', ', array_keys(self::PAGE_PROBE_VIEWERS)) . '.');
		}
		return ['primitive' => 'page_probe', 'params' => ['page' => $page, 'viewer' => (string)$viewer]];
	}

	/**
	 * Clear systemd's failed record for one unit, and report its state before
	 * and after (specs/disk_headroom_and_unit_diagnosis.md § 9). PRIMITIVE
	 * ONLY. The unit list is UNIT_JOURNAL_UNITS (a unit the plane can ask why
	 * about is one it can clear once the answer is known) and CLEAR_ONLY_UNITS.
	 *
	 * No log-access check: it reads nothing, and prints only the unit's states.
	 * It is an operate word, so a node whose policy accepts only observe words
	 * refuses it there.
	 *
	 * @param string $unit one of UNIT_JOURNAL_UNITS' or CLEAR_ONLY_UNITS' keys
	 */
	public static function build_reset_failed_unit($node, $unit) {
		if (!self::has_primitive($node, 'reset_failed_unit')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot clear a failed unit. "
				. AgentVocabulary::needs_newer_agent_text($node, ['reset_failed_unit']));
		}
		return self::build_reset_failed_unit_primitive($node, $unit);
	}

	public static function build_reset_failed_unit_primitive($node, $unit) {
		$unit = (string)$unit;
		$too_new = self::unit_too_new_for_agent($node, $unit);
		if ($too_new !== null) {
			throw new Exception($too_new);
		}
		if (array_key_exists($unit, self::CLEAR_ONLY_UNITS) && !array_key_exists($unit, self::clearable_units_for($node))) {
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot clear the unit '{$unit}': its agent is "
				. ((string)AgentVocabulary::version($node) ?: 'of an unknown version') . ', and this needs '
				. self::CLEAR_ONLY_MIN_AGENT_VERSION . ' or newer.');
		}
		if (!array_key_exists($unit, self::UNIT_JOURNAL_UNITS + self::CLEAR_ONLY_UNITS)) {
			throw new Exception("'" . $unit . "' is not a unit the node will clear. Choose one of: "
				. implode(', ', array_keys(self::UNIT_JOURNAL_UNITS + self::CLEAR_ONLY_UNITS)) . '.');
		}
		return ['primitive' => 'reset_failed_unit', 'params' => ['unit' => $unit]];
	}

	/**
	 * Drop every open vault window on the node and hold its unseal daemon, so
	 * no Private vault opens there until root lifts the hold
	 * (specs/unseal_daemon.md § The sentinel's hold). No parameters, and no
	 * lift: lifting is root's alone, on the node.
	 */
	public static function build_unseal_hold($node) {
		if (!self::has_primitive($node, 'unseal_hold')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot hold its unseal daemon. "
				. AgentVocabulary::needs_newer_agent_text($node, ['unseal_hold']));
		}
		return self::build_unseal_hold_primitive($node);
	}

	public static function build_unseal_hold_primitive($node) {
		return ['primitive' => 'unseal_hold', 'params' => []];
	}

	/**
	 * Freeze this node's site for a switch-over (on), or let it run again
	 * (off). The node decides everything else: on never sets a copy's state,
	 * and off over a dormant copy refuses until the copy holds its source's
	 * node id (specs/site_copy.md WP5).
	 *
	 * @param string $action 'on' or 'off'
	 */
	public static function build_site_quiet($node, $action) {
		if (!self::has_primitive($node, 'site_quiet')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be quieted. "
				. AgentVocabulary::needs_newer_agent_text($node, ['site_quiet']));
		}
		if ($action === 'on') {
			self::assert_quiet_transfer_agent($node, 'be frozen, because the backup taken of it while frozen would not upload');
		}
		return self::build_site_quiet_primitive($node, $action);
	}

	/**
	 * A frozen site forwards every visitor to its copy at $to while its
	 * address moves by DNS (specs/site_copy_anything_to_anything.md D1). The
	 * machine forwards over https only, to a server holding the site's own
	 * certificate.
	 */
	public static function build_site_quiet_forward($node, string $to) {
		self::require_forward_agent($node, 'forward its visitors');
		return ['primitive' => 'site_quiet', 'params' => ['action' => 'forward', 'to' => self::public_address($to)]];
	}

	/** The host's half of a forward: the frozen container's table reaches $to on 80 and 443. */
	public static function build_site_quiet_host_forward($host_node, $name, string $to) {
		self::require_forward_agent($host_node, 'let a frozen site forward to its copy');
		$name = (string)$name;
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $name)) {
			throw new Exception("'" . $name . "' is not a container name the host will accept.");
		}
		return ['primitive' => 'site_quiet_host', 'params' => ['action' => 'forward', 'name' => $name, 'to' => self::public_address($to)]];
	}

	/**
	 * Believe X-Forwarded-For from $address for $hours (trust), or stop
	 * (untrust), on the machine whose Apache answers a copy.
	 */
	public static function build_trust_forwarder($node, string $action, string $address, int $hours = 0) {
		self::require_forward_agent($node, 'believe a forwarding server');
		return self::build_trust_forwarder_primitive($action, $address, $hours);
	}

	public static function build_trust_forwarder_primitive(string $action = 'untrust', string $address = '', int $hours = 0) {
		$params = ['action' => $action, 'address' => self::public_address($address)];
		if ($action === 'trust') {
			if ($hours < 1 || $hours > 168) {
				throw new Exception('A forwarding server is believed for 1 to 168 hours.');
			}
			$params['hours'] = $hours;
		} elseif ($action !== 'untrust') {
			throw new Exception("trust_forwarder takes trust or untrust, not '" . $action . "'.");
		}
		return ['primitive' => 'trust_forwarder', 'params' => $params];
	}

	/**
	 * Probe a site's walls by acting as it, on the machine that holds it: the
	 * rows of a copy's security check that the host report cannot carry
	 * (specs/site_copy_final_test.md, the rig). $node is the machine whose
	 * agent runs it (the site's own server, or the host of its container);
	 * $neighbour another site on that host, $old_address the site's old
	 * server. Its output is one PASS, FAIL or SKIP line per row, then RESULT:.
	 * A container site's own node is refused: its agent runs inside the
	 * container, which has no engine to ask what it publishes.
	 */
	public static function build_copy_probes($node, string $site, string $neighbour = '', string $old_address = '') {
		if (trim((string)$node->get('mgn_container_name')) !== '') {
			$host = '';
			try {
				$host = (string)self::decommission_host_node_for($node)->get('mgn_name');
			} catch (Exception $e) {
				// The host only names where to run it.
			}
			throw new Exception("'{$node->get('mgn_name')}' runs in a container: probe it from its host"
				. ($host !== '' ? ", {$host}" : '') . ', the machine that holds it.');
		}
		$agent = (string)AgentVocabulary::version($node);
		if ($agent === '' || version_compare($agent, self::COPY_PROBES_MIN_AGENT_VERSION, '<')) {
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot probe a site's walls: its agent is " . ($agent !== '' ? $agent : 'of an unknown version')
				. ', and this needs ' . self::COPY_PROBES_MIN_AGENT_VERSION . ' or newer. Update its agent.');
		}
		return self::build_copy_probes_primitive($site, $neighbour, $old_address);
	}

	public static function build_copy_probes_primitive(string $site = '', string $neighbour = '', string $old_address = '') {
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $site)) {
			throw new Exception("'" . $site . "' is not a site name.");
		}
		$params = ['site' => $site];
		if ($neighbour !== '') {
			if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $neighbour) || $neighbour === $site) {
				throw new Exception("'" . $neighbour . "' is not another site's name.");
			}
			$params['neighbour'] = $neighbour;
		}
		if ($old_address !== '') {
			$params['old_address'] = self::public_address($old_address);
		}
		return ['primitive' => 'copy_probes', 'params' => $params];
	}

	private static function require_forward_agent($node, string $what): void {
		$agent = (string)AgentVocabulary::version($node);
		if ($agent === '' || version_compare($agent, self::FORWARD_MIN_AGENT_VERSION, '<')) {
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot {$what}: its agent is " . ($agent !== '' ? $agent : 'of an unknown version')
				. ', and this needs ' . self::FORWARD_MIN_AGENT_VERSION . ' or newer. Update its agent.');
		}
	}

	/** A public address, as the agent takes it, or an exception. */
	private static function public_address(string $address): string {
		$address = trim($address);
		if (filter_var($address, FILTER_VALIDATE_IP) === false || !IpAddress::isPublic($address)) {
			throw new Exception("'" . $address . "' is not a public address.");
		}
		return inet_ntop(inet_pton($address));
	}

	public static function build_site_quiet_primitive($node, $action = 'on') {
		$action = (string)$action;
		if ($action !== 'on' && $action !== 'off') {
			throw new Exception("site_quiet takes on or off, not '" . $action . "'.");
		}
		return ['primitive' => 'site_quiet', 'params' => ['action' => $action]];
	}

	/**
	 * Apply a staged chain of the site this node is a dormant copy of
	 * (specs/site_copy.md WP2). The node decides the rest: it runs only under
	 * `quiet copy`, only for a manifest its source vouched for, and always
	 * takes the source's secret key and arms no certificate retry. No approval:
	 * the owner approved at the source, where the secrets leave.
	 *
	 * $params:
	 *   chain_id  - e.g. chain-20260807_231507 (required)
	 *   seq       - apply as at this run; default the newest in the manifest
	 */
	public static function build_copy_restore($node, $params) {
		if (!self::has_primitive($node, 'copy_restore')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot apply a copy. "
				. AgentVocabulary::needs_newer_agent_text($node, ['copy_restore']));
		}
		return self::build_copy_restore_primitive($node, $params);
	}

	public static function build_copy_restore_primitive($node, $params) {
		$chain_id = trim((string)($params['chain_id'] ?? ''));
		if ($chain_id === '' || strlen($chain_id) > 64 || !preg_match('/^chain-[0-9_]+$/', $chain_id)) {
			throw new Exception('A copy restore needs the chain id (for example chain-20260807_231507).');
		}
		$primitive_params = [
			'project'  => self::restore_project_name($node),
			'chain_id' => $chain_id,
		];
		if (isset($params['seq']) && $params['seq'] !== '') {
			$seq = (int)$params['seq'];
			if ($seq < 0 || $seq > 100000) {
				throw new Exception('A chain run number must be between 0 and 100000.');
			}
			$primitive_params['seq'] = $seq;
		}
		return ['primitive' => 'copy_restore', 'params' => $primitive_params];
	}

	/**
	 * Hand a dormant copy what its source holds and it cannot make: the
	 * chain's data key, the certificate and its account, the DKIM keys
	 * (specs/site_copy.md WP4). Run on the SOURCE. Its agent seals all of it to
	 * the copy's agent key and signs it; this plane carries the bundle and can
	 * read none of it.
	 *
	 * Destructive on the node, for what that class means there: never
	 * unattended. The source's own operator approves each export on the
	 * source's own Backups page, against a statement that names the copy by
	 * its key fingerprint. The key sent here is the one this plane recorded
	 * when the copy joined; the owner checks it against the copy's own page.
	 *
	 * $copy is the copy's row: in state `copy`, recorded as a copy of $node.
	 *
	 * $params:
	 *   chain_id  - the chain the copy will apply (required)
	 *   profile   - whose backups it is among: manager (default) or site
	 */
	public static function build_copy_export($node, $copy, $params) {
		if (!self::has_primitive($node, 'copy_export')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot hand its site to a copy. "
				. AgentVocabulary::needs_newer_agent_text($node, ['copy_export']));
		}
		// The source seals to the copy's X-Wing key, which an agent before
		// 1.99.0 cannot: it would refuse the key's parameters as unknown.
		$v = AgentVocabulary::version($node);
		if ($v === '' || version_compare($v, self::COPY_EXPORT_KEM_MIN_AGENT_VERSION, '<')) {
			throw new Exception("Node '{$node->get('mgn_slug')}' runs agent " . ($v ?: 'of an unknown version')
				. ', which cannot seal its site to a copy\'s post-quantum key. Update its agent to '
				. self::COPY_EXPORT_KEM_MIN_AGENT_VERSION . ' or newer.');
		}
		$built = self::build_copy_export_primitive($node, $copy, $params);
		// The site's backup history goes with it, so its backups from before a
		// switch restore on the copy, when both agents read it.
		if (self::copy_takes_history($node, $copy)) {
			$built['params']['history'] = true;
		}
		return $built;
	}

	/** Whether a source and its copy both hand over and take the site's backup history. */
	public static function copy_takes_history($source, $copy): bool {
		foreach (array($source, $copy) as $n) {
			$v = $n ? (string)AgentVocabulary::version($n) : '';
			if ($v === '' || version_compare($v, self::COPY_HISTORY_MIN_AGENT_VERSION, '<')) {
				return false;
			}
		}
		return true;
	}

	public static function build_copy_export_primitive($node, $copy = null, $params = []) {
		$export = self::copy_target_params($node, $copy, $params);
		// Sealed to the copy's X-Wing key, signed by its agent key (the source
		// checks the signature before sealing; specs/post_quantum_sealing.md R6).
		$kem = AgentChannelEndpoint::verified_kem_key($copy, (string)$copy->get('mgn_agent_kem_public_key'),
			(string)$copy->get('mgn_agent_kem_signature'));
		if ($kem === null) {
			throw new Exception("The copy '{$copy->get('mgn_slug')}' has not reported its post-quantum key yet, so there is "
				. 'nothing to seal the export to. Its agent reports one from ' . self::COPY_EXPORT_KEM_MIN_AGENT_VERSION
				. ' on, at its next poll: update the copy\'s agent.');
		}
		$export['params']['target_kem_public_key'] = $kem[0];
		$export['params']['target_kem_signature'] = $kem[1];
		return $export;
	}

	/** The checks and params an export and a vouch share: the copy, its agent key, the chain, the profile. */
	private static function copy_target_params($node, $copy, $params) {
		if (!$copy || trim((string)$copy->get('mgn_install_state')) !== 'copy'
				|| (int)$copy->get('mgn_copy_of_node_id') !== (int)$node->key) {
			throw new Exception("An export goes only to a dormant copy of '{$node->get('mgn_slug')}', recorded as one.");
		}
		$target_key = trim((string)$copy->get('mgn_agent_public_key'));
		$raw = base64_decode($target_key, true);
		if ($raw === false || strlen($raw) !== 32) {
			throw new Exception("The copy '{$copy->get('mgn_slug')}' has no agent key on record, so there is nothing "
				. 'to seal the export to. It is recorded when the copy joins.');
		}
		$chain_id = trim((string)($params['chain_id'] ?? ''));
		if ($chain_id === '' || strlen($chain_id) > 64 || !preg_match('/^chain-[0-9_]+$/', $chain_id)) {
			throw new Exception('An export needs the chain id (for example chain-20260807_231507).');
		}
		$profile = trim((string)($params['profile'] ?? '')) ?: 'manager';
		if (!in_array($profile, ['site', 'manager'], true)) {
			throw new Exception("An export's chain is among the site's or the manager's backups, not '{$profile}'.");
		}
		return ['primitive' => 'copy_export', 'params' => [
			'profile'           => $profile,
			'chain_id'          => $chain_id,
			'target_public_key' => base64_encode($raw),
		]];
	}

	/**
	 * Give a dormant copy the bundle its source's copy_export returned
	 * (specs/site_copy.md WP4). The copy checks the source's signature by the
	 * key its install recorded, that the bundle is sealed to its own key, that
	 * it has not expired and is newer than the last it took, and only then
	 * writes the chain keys, the vouched runs and the certificates. This plane
	 * passes the bundle on as it came: it cannot open it, and any change to it
	 * is refused.
	 *
	 * @param string $bundle what JobResultProcessor::bundle_of() kept
	 */
	public static function build_copy_import($node, $bundle) {
		if (!self::has_primitive($node, 'copy_import')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot take a copy's export. "
				. AgentVocabulary::needs_newer_agent_text($node, ['copy_import']));
		}
		return self::build_copy_import_primitive($node, $bundle);
	}

	/** The largest bundle a copy takes: the agent's copyExportMaxBundle. */
	const COPY_EXPORT_MAX_BUNDLE = 204800;

	public static function build_copy_import_primitive($node, $bundle = '') {
		$bundle = (string)$bundle;
		if ($bundle === '' || strlen($bundle) > self::COPY_EXPORT_MAX_BUNDLE) {
			throw new Exception('An import needs the bundle the source exported, as it was returned.');
		}
		return ['primitive' => 'copy_import', 'params' => ['bundle' => $bundle]];
	}

	/**
	 * The switch-over's final copy, on the frozen source (specs/site_copy.md
	 * B44): sign the newest manifest of the chain its copy already holds the
	 * key for, for the copy's agent key. A vouch carries no secret, so the
	 * source asks its owner nothing; it runs only under quiet switchover.
	 *
	 * $params: chain_id (required), profile (manager by default).
	 */
	public static function build_copy_vouch($node, $copy, $params) {
		if (!self::has_primitive($node, 'copy_vouch')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot vouch for its final backup to a copy. "
				. AgentVocabulary::needs_newer_agent_text($node, ['copy_vouch']));
		}
		return self::build_copy_vouch_primitive($node, $copy, $params);
	}

	public static function build_copy_vouch_primitive($node, $copy = null, $params = []) {
		// The same target and chain an export names: the checks are the export's.
		// A vouch seals nothing, so it needs no X-Wing key.
		$export = self::copy_target_params($node, $copy, $params);
		return ['primitive' => 'copy_vouch', 'params' => $export['params']];
	}

	/**
	 * Give a dormant copy the vouch its frozen source's copy_vouch returned.
	 * The copy checks the source's signature by the key its install recorded,
	 * that the vouch is for its own key, newer than anything it took, and for
	 * a chain whose key an approved export already gave it.
	 */
	public static function build_copy_take_vouch($node, $vouch) {
		if (!self::has_primitive($node, 'copy_take_vouch')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot take its source's final vouch. "
				. AgentVocabulary::needs_newer_agent_text($node, ['copy_take_vouch']));
		}
		return self::build_copy_take_vouch_primitive($node, $vouch);
	}

	/** The largest vouch a copy takes: the agent's copyVouchMaxWire. */
	const COPY_VOUCH_MAX = 4096;

	public static function build_copy_take_vouch_primitive($node, $vouch = '') {
		$vouch = (string)$vouch;
		if ($vouch === '' || strlen($vouch) > self::COPY_VOUCH_MAX) {
			throw new Exception('Taking a vouch needs the vouch the source returned, as it was returned.');
		}
		return ['primitive' => 'copy_take_vouch', 'params' => ['vouch' => $vouch]];
	}

	/**
	 * Ask a dormant copy for its look path (specs/site_copy.md WP10): the link
	 * that lets its owner past the quiet state to the copy's own page, where a
	 * copy from backups asks for the recovery key. A copy made from its live
	 * source learns it from copy_import's result instead.
	 */
	public static function build_copy_look($node) {
		if (!self::has_primitive($node, 'copy_look')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its look path. "
				. AgentVocabulary::needs_newer_agent_text($node, ['copy_look']));
		}
		return self::build_copy_look_primitive($node);
	}

	public static function build_copy_look_primitive($node) {
		return ['primitive' => 'copy_look', 'params' => []];
	}

	/**
	 * A dormant copy made from backups takes its chain's key (specs/site_copy.md
	 * WP10). The copy shows its owner the backup on its own page, the owner
	 * types the recovery key there, and the copy opens the chain's data key
	 * with what their browser works out from it. Everything here is ciphertext
	 * or a fact the owner checks: the chain, its manifest's hash, its newest
	 * run, the recovery key's fingerprint, and the data key as sealed to the
	 * recovery key in the chain's envelope. And a link to the chain's
	 * manifest: the copy reads the backup at its provider and holds all of the
	 * above to it, so none of it rests on this plane's word.
	 *
	 * $request: SiteCopyRunner::key_request()'s shape.
	 */
	public static function build_copy_take_key($node, array $request) {
		if (!self::has_primitive($node, 'copy_take_key')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot take a chain's key from its backups. "
				. AgentVocabulary::needs_newer_agent_text($node, ['copy_take_key']));
		}
		$v = AgentVocabulary::version($node);
		if ($v === '' || version_compare($v, self::COPY_TAKE_KEY_MIN_AGENT_VERSION, '<')) {
			throw new Exception("Node '{$node->get('mgn_slug')}' runs agent " . ($v ?: 'of an unknown version')
				. ', which cannot read the backup at its storage provider itself. Update its agent to '
				. self::COPY_TAKE_KEY_MIN_AGENT_VERSION . ' or newer.');
		}
		return self::build_copy_take_key_primitive($node, $request);
	}

	public static function build_copy_take_key_primitive($node, array $request = []) {
		if (trim((string)$node->get('mgn_install_state')) !== 'copy') {
			throw new Exception("Node '{$node->get('mgn_slug')}' is not a dormant copy.");
		}
		$params = [
			'chain_id'             => (string)($request['chain_id'] ?? ''),
			'manifest_sha256'      => (string)($request['manifest_sha256'] ?? ''),
			'run_time'             => (string)($request['run_time'] ?? ''),
			'recovery_fingerprint' => (string)($request['recovery_fingerprint'] ?? ''),
			'recovery_sealed'      => (string)($request['recovery_sealed'] ?? ''),
			'site'                 => (string)($request['site'] ?? ''),
			'manifest_url'         => (string)($request['manifest_url'] ?? ''),
		];
		if (!preg_match('#^https://[^\s]+$#', $params['manifest_url']) || strlen($params['manifest_url']) > 2048) {
			throw new Exception('Taking a key from backups needs a link to the chain\'s manifest, for the copy to read it itself.');
		}
		if (!preg_match('/^chain-[0-9_]+$/', $params['chain_id']) || !preg_match('/^[0-9a-f]{64}$/', $params['manifest_sha256'])
				|| !preg_match('/^[0-9a-f]{64}$/', $params['recovery_fingerprint'])
				|| strlen((string)base64_decode($params['recovery_sealed'], true)) <= 48 || strlen($params['recovery_sealed']) > 2048) {
			throw new Exception('Taking a key from backups needs the chain, its manifest hash, and the key sealed to the recovery key.');
		}
		return ['primitive' => 'copy_take_key', 'params' => $params];
	}

	/**
	 * Download, onto a dormant copy, the chain it will apply
	 * (specs/site_copy.md WP4, G7). The links are signed under the SOURCE's
	 * slug on the source's backup target, because the chain is the source's
	 * (sign_chain_links asks ManagedNode::backup_node_of). The copy keeps the
	 * manifest only when its hash is one the source vouched for, and checks
	 * every artifact against it; it writes no key.
	 *
	 * $params:
	 *   chain_id  - the chain (required)
	 *   profile   - whose backups the source's chain is among: manager (default) or site
	 *   seq       - stage as at this run; default the newest
	 *   vouched_seq - the run whose manifest the copy holds the vouch for: that run's own manifest is sent,
	 *               and the copy stages as at it (sign_chain_links)
	 */
	public static function build_copy_stage($node, $params = []) {
		if (!self::has_primitive($node, 'copy_stage')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot stage a copy's chain. "
				. AgentVocabulary::needs_newer_agent_text($node, ['copy_stage']));
		}
		$built = self::build_copy_stage_primitive($node, $params);
		self::assert_quiet_transfer_agent($node, 'download its backup while it is a quiet copy');
		return $built;
	}

	/**
	 * Refuses a node whose agent cannot move backup data on a quiet site
	 * (QUIET_TRANSFER_MIN_AGENT_VERSION), saying what it was about to do.
	 */
	private static function assert_quiet_transfer_agent($node, $doing) {
		$agent = trim((string)$node->get('mgn_agent_version'));
		if (!self::quiet_transfer_agent_ok($agent)) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot " . $doing . ': its agent is '
				. ($agent === '' ? 'of no known version' : $agent) . ', and agents from '
				. self::QUIET_TRANSFER_BROKEN_FROM_AGENT_VERSION . ' up to ' . self::QUIET_TRANSFER_MIN_AGENT_VERSION
				. ' cannot move a quiet site\'s backup data. An agent comes with its site\'s release: release '
				. self::QUIET_TRANSFER_FIXED_RELEASE . ' or newer carries one that can.');
		}
	}

	public static function build_copy_stage_primitive($node, $params = []) {
		if (trim((string)$node->get('mgn_install_state')) !== 'copy') {
			throw new Exception("Node '{$node->get('mgn_slug')}' is not a dormant copy. A site's own chains are "
				. 'staged with stage_chain.');
		}
		$signed = self::sign_chain_links($node, $params, 'copy_stage');
		// No shelf on the copy: it checks the chain against its source's vouch,
		// not a ledger of its own.
		$primitive_params = $signed['params'];
		unset($primitive_params['profile']);
		self::assert_chain_job_fits('copy_stage', $primitive_params);
		return ['primitive' => 'copy_stage', 'params' => $primitive_params];
	}

	/**
	 * Tell a dormant copy to take over its source's node id, keeping its own
	 * key (specs/site_copy.md D4, step 10). The copy stages the new identity
	 * and takes it only once this plane's answer to the result confirms the
	 * two rows were swapped (JobResultProcessor::process_take_node_id). The
	 * node accepts only the id its dormant install recorded.
	 *
	 * $copy is the copy's row, in state `copy`, recorded as a copy of $source.
	 */
	public static function build_take_node_id($copy, $source) {
		if (!self::has_primitive($copy, 'take_node_id')) {
			throw new Exception(
				"Node '{$copy->get('mgn_slug')}' cannot take over its source's node id. "
				. AgentVocabulary::needs_newer_agent_text($copy, ['take_node_id']));
		}
		return self::build_take_node_id_primitive($copy, $source);
	}

	public static function build_take_node_id_primitive($copy, $source = null) {
		if (!$source || !$source->key || trim((string)$copy->get('mgn_install_state')) !== 'copy'
				|| (int)$copy->get('mgn_copy_of_node_id') !== (int)$source->key) {
			throw new Exception("Node '{$copy->get('mgn_slug')}' takes over only the node id of the site it is "
				. 'recorded as a dormant copy of.');
		}
		return ['primitive' => 'take_node_id', 'params' => [
			'node_id'   => (int)$source->key,
			'node_slug' => (string)$source->get('mgn_slug'),
		]];
	}

	/**
	 * Where the disk went: the filesystem's figures, the site tree's biggest
	 * directories to depth two, and the usual machine directories
	 * (specs/disk_headroom_and_unit_diagnosis.md § 11). PRIMITIVE ONLY, and it
	 * takes nothing — the tree comes from the node's own layout and the
	 * machine list is compiled into the script.
	 *
	 * No log-access check: it reads no log and no content. Sizes are not
	 * secrets in the way a log line is, and gating a size report behind the
	 * log switch would make it look like one.
	 */
	public static function build_disk_usage($node) {
		if (!self::has_primitive($node, 'disk_usage')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its disk usage. "
				. AgentVocabulary::needs_newer_agent_text($node, ['disk_usage']));
		}
		return self::build_disk_usage_primitive($node);
	}

	public static function build_disk_usage_primitive($node) {
		return ['primitive' => 'disk_usage', 'params' => []];
	}

	/**
	 * This site's biggest files: the twenty-five of a megabyte or more in the
	 * site tree and its data-root folder, with sizes and days, config/
	 * excluded (agent 1.100.0). The question disk_usage leaves open: which
	 * files fill the directory it named. PRIMITIVE ONLY, and it takes nothing.
	 *
	 * Behind the owner's log switch, unlike disk_usage: a file name can say
	 * what somebody stored, and the node redacts the names before they leave.
	 */
	public static function build_largest_files($node) {
		if (!self::has_primitive($node, 'largest_files')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot list its biggest files. "
				. AgentVocabulary::needs_newer_agent_text($node, ['largest_files']));
		}
		self::assert_log_access($node);
		return self::build_largest_files_primitive($node);
	}

	public static function build_largest_files_primitive($node) {
		return ['primitive' => 'largest_files', 'params' => []];
	}

	/**
	 * The addresses and ports the machine listens on, with the program and
	 * unit holding each (agent 1.76.0, specs/agent_recipes_and_vocabulary.md,
	 * the running list). PRIMITIVE ONLY, and it takes nothing. No log-access
	 * check: listeners are configuration, not content.
	 */
	public static function build_listening_sockets($node) {
		if (!self::has_primitive($node, 'listening_sockets')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot list what it listens on. "
				. AgentVocabulary::needs_newer_agent_text($node, ['listening_sockets']));
		}
		return self::build_listening_sockets_primitive($node);
	}

	public static function build_listening_sockets_primitive($node) {
		return ['primitive' => 'listening_sockets', 'params' => []];
	}

	/**
	 * The never-do list (agent 1.106.0, specs/node_unexplained_root.md § 5.1):
	 * what has no legitimate source on the machine, and the lists this plane
	 * compares (NeverDoCheck). PRIMITIVE ONLY, and it takes nothing. Asked
	 * every five minutes by the uptime pass; no log-access check: it carries
	 * fingerprints, paths and sizes, never content.
	 */
	public static function build_never_do_check($node) {
		if (!self::has_primitive($node, 'never_do_check')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot run the never-do check. "
				. AgentVocabulary::needs_newer_agent_text($node, ['never_do_check']));
		}
		return self::build_never_do_check_primitive($node);
	}

	public static function build_never_do_check_primitive($node) {
		return ['primitive' => 'never_do_check', 'params' => []];
	}

	/**
	 * Whether the machine is dropping packets or connections (agent 1.93.0,
	 * specs/slow_request_diagnosis_words.md WP2): kernel counters read twice
	 * ten seconds apart, the connection table, the web ports' connections by
	 * state and their listeners' queues. Counts only, no log-access check.
	 * HOST ONLY: a container site's own node is refused here and told to ask
	 * its host, as the node itself would refuse inside the container.
	 */
	public static function build_net_health($node) {
		if (trim((string)$node->get('mgn_container_name')) !== '') {
			$host = '';
			try {
				$host = (string)self::decommission_host_node_for($node)->get('mgn_name');
			} catch (Exception $e) {
				// The host only names where to ask.
			}
			throw new Exception("'{$node->get('mgn_name')}' runs in a container, whose network is not where its edge connects: ask its host"
				. ($host !== '' ? ", {$host}" : '') . '.');
		}
		if (!self::has_primitive($node, 'net_health')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its network health. "
				. AgentVocabulary::needs_newer_agent_text($node, ['net_health']));
		}
		return self::build_net_health_primitive($node);
	}

	public static function build_net_health_primitive($node) {
		return ['primitive' => 'net_health', 'params' => []];
	}

	/**
	 * Whether the web tier is out of workers (agent 1.93.0, same spec WP3):
	 * Apache's scoreboard and PHP-FPM's pool, read over loopback where the
	 * site's PHP runs, and how often the pool hit its ceiling in a day.
	 * Counts only, no log-access check, no parameters: the node passes its
	 * own domain.
	 */
	public static function build_web_workers($node) {
		if (!self::has_primitive($node, 'web_workers')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its web workers. "
				. AgentVocabulary::needs_newer_agent_text($node, ['web_workers']));
		}
		return self::build_web_workers_primitive($node);
	}

	public static function build_web_workers_primitive($node) {
		return ['primitive' => 'web_workers', 'params' => []];
	}

	/**
	 * How the site's encryption vaults are opened, as counts (agent 1.150.4):
	 * vaults by kind and by who holds the key, unlock rows by type and live or
	 * retired, accounts whose root vault a passphrase still opens while they
	 * hold a content vault, and retired passphrase rows not yet scrubbed. No
	 * parameters, no log-access check: no row, user or scope name is read.
	 */
	public static function build_vault_unlocker_counts($node) {
		if (!$node->hosts_site()) {
			throw new Exception("Node '{$node->get('mgn_slug')}' has no site of its own, so it has no vaults to count.");
		}
		if (!self::has_primitive($node, 'vault_unlocker_counts')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot count its vaults. "
				. AgentVocabulary::needs_newer_agent_text($node, ['vault_unlocker_counts']));
		}
		return self::build_vault_unlocker_counts_primitive($node);
	}

	public static function build_vault_unlocker_counts_primitive($node) {
		return ['primitive' => 'vault_unlocker_counts', 'params' => []];
	}

	/**
	 * What the site's own signature check says of its code (agent 1.150.11):
	 * one verdict word for core and one for each plugin and theme folder. The
	 * node's package_signatures.php names a folder only when the site knows it
	 * as a package, and counts every other; it never sends a key, a path or a
	 * file name. No parameters, no log-access check: the site's code is not
	 * member data.
	 */
	public static function build_package_signatures($node) {
		if (!$node->hosts_site()) {
			throw new Exception("Node '{$node->get('mgn_slug')}' has no site of its own, so it has no packages to check.");
		}
		if (!self::has_primitive($node, 'package_signatures')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its package signatures. "
				. AgentVocabulary::needs_newer_agent_text($node, ['package_signatures']));
		}
		return self::build_package_signatures_primitive($node);
	}

	public static function build_package_signatures_primitive($node) {
		return ['primitive' => 'package_signatures', 'params' => []];
	}

	/**
	 * Whether anyone is busy on the machine right now: logins, signed-in
	 * sessions and browser writes in the last 15 minutes, package runs,
	 * installers, backups and task runs, long queries, mail a person sent
	 * (quiet_check.sh). Counts only, no parameters: the node passes its own
	 * site root. The Reboot When Quiet task asks it before a reboot.
	 */
	public static function build_quiet_check($node) {
		if (!self::has_primitive($node, 'quiet_check')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot say whether it is quiet. "
				. AgentVocabulary::needs_newer_agent_text($node, ['quiet_check']));
		}
		return self::build_quiet_check_primitive($node);
	}

	public static function build_quiet_check_primitive($node) {
		return ['primitive' => 'quiet_check', 'params' => []];
	}

	/**
	 * What every site state directory on the machine holds (agent 1.86.0):
	 * the quiet state, a copy's records, a host's run specs, by name, size,
	 * mode and time, with the values of the plain records only (the state
	 * line, copy_of, forward, a host's quiet record and id block). A kept copy
	 * whose clearing left a copy_of behind shows here. PRIMITIVE ONLY, no
	 * parameters: the directory is compiled into the word.
	 */
	public static function build_site_state_report($node) {
		if (!self::has_primitive($node, 'site_state_report')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its site state records. "
				. AgentVocabulary::needs_newer_agent_text($node, ['site_state_report']));
		}
		return self::build_site_state_report_primitive($node);
	}

	public static function build_site_state_report_primitive($node) {
		return ['primitive' => 'site_state_report', 'params' => []];
	}

	/**
	 * Install now the updates the machine's own unattended-upgrades policy
	 * allows (agent 1.87.0): the packages its nightly run would take, never a
	 * general upgrade and never a reboot. PRIMITIVE ONLY, no parameters: what
	 * is installed is the machine's policy, not this plane's choice.
	 */
	public static function build_install_security_updates($node) {
		if (!self::has_primitive($node, 'install_security_updates')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be asked to install its security updates. "
				. AgentVocabulary::needs_newer_agent_text($node, ['install_security_updates']));
		}
		return self::build_install_security_updates_primitive($node);
	}

	public static function build_install_security_updates_primitive($node) {
		return ['primitive' => 'install_security_updates', 'params' => []];
	}

	/**
	 * Start a container host's nightly replacement of its site containers now
	 * (agent 1.88.0): the base checked, built fresh when Ubuntu has a fix for
	 * it, then each due site replaced one at a time. PRIMITIVE ONLY, no
	 * parameters: which sites are due is the host's own reading. The job ends
	 * once the run has started; the host report says what it did.
	 */
	public static function build_refresh_site_containers($node) {
		if (!self::has_primitive($node, 'refresh_site_containers')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be asked to refresh its site containers. "
				. AgentVocabulary::needs_newer_agent_text($node, ['refresh_site_containers']));
		}
		return self::build_refresh_site_containers_primitive($node);
	}

	public static function build_refresh_site_containers_primitive($node) {
		return ['primitive' => 'refresh_site_containers', 'params' => []];
	}

	/**
	 * Every container on a host: whether install.sh made it, its image, state,
	 * mounts and run spec (agent 1.76.0). PRIMITIVE ONLY, and it takes nothing.
	 */
	public static function build_container_inventory($node) {
		if (!self::has_primitive($node, 'container_inventory')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot list its containers. "
				. AgentVocabulary::needs_newer_agent_text($node, ['container_inventory']));
		}
		return self::build_container_inventory_primitive($node);
	}

	public static function build_container_inventory_primitive($node) {
		return ['primitive' => 'container_inventory', 'params' => []];
	}

	/** The shape a mailbox_status domain must have; the node checks it again, and that it is hosted. */
	const MAILBOX_STATUS_DOMAIN_PATTERN = '/^[a-z0-9.-]+\.[a-z]{2,}$/';

	/**
	 * This site's mailbox, read without changing anything. With no domain: the
	 * spam-learning counts and the site's own mail domains. With one of those
	 * domains: its Setup rows, send-protection flags, its DNS read on the node
	 * beside the zone's own nameservers, and how its mail left. PRIMITIVE ONLY;
	 * a site word. A node whose agent still reports spam_learning_status (the
	 * word this one widened) is asked that for the no-domain answer, the same
	 * counts without the domain list.
	 */
	public static function build_mailbox_status($node, $domain = null) {
		$domain = strtolower(trim((string)$domain));
		if ($domain !== '' && (strlen($domain) > 253 || !preg_match(self::MAILBOX_STATUS_DOMAIN_PATTERN, $domain))) {
			throw new Exception("'" . mb_substr($domain, 0, 60) . "' is not a domain name.");
		}
		if (self::has_primitive($node, 'mailbox_status')) {
			return self::build_mailbox_status_primitive($node, $domain);
		}
		// Not has_primitive(): the plane no longer builds the old word as one of
		// its own (no build_spam_learning_status_primitive, so the transport
		// parity check holds); it only answers an agent that still reports it.
		if ($domain === '' && self::has_agent_channel($node) && !AgentVocabulary::below_floor($node)
				&& in_array('spam_learning_status', AgentVocabulary::reported_words($node), true)) {
			return ['primitive' => 'spam_learning_status', 'params' => []];
		}
		throw new Exception(
			"Node '{$node->get('mgn_slug')}' cannot report its mailbox" . ($domain !== '' ? ' for one domain' : '') . '. '
			. AgentVocabulary::needs_newer_agent_text($node, ['mailbox_status']));
	}

	/**
	 * Whether ONE named kernel module is loaded on the machine, whether its
	 * kernel has it built in or could load it, how many things hold it and
	 * which loaded modules among them, and whether the machine's never-load
	 * file refuses it (agent 1.152.0). One name, a kernel module's: never a
	 * list of what is loaded. PRIMITIVE ONLY, a machine word. It asks
	 * no leave of the owner's log-access switch: a module's name holds no
	 * personal information.
	 */
	public static function build_kernel_module($node, $module) {
		if (!self::has_primitive($node, 'kernel_module')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot say whether a kernel module is loaded. "
				. AgentVocabulary::needs_newer_agent_text($node, ['kernel_module']));
		}
		return self::build_kernel_module_primitive($node, $module);
	}

	public static function build_kernel_module_primitive($node, $module) {
		if (!is_string($module) || !preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $module)) {
			throw new Exception('A kernel module is named with letters, digits, _ and -, at most 64 (tls, xfrm_user).');
		}
		return ['primitive' => 'kernel_module', 'params' => ['module' => $module]];
	}

	/**
	 * What is using the machine's processor and memory right now, and what
	 * its kernel killed for memory in the last week (agent 1.153.0): where the
	 * processor's time went over three seconds, the ten processes that used
	 * the most and the ten holding the most memory, the five busiest systemd
	 * units. A process is named by its program's short name, never its command
	 * line. PRIMITIVE ONLY, a machine word that takes nothing. It asks no
	 * leave of the owner's log-access switch: a program's short name holds no
	 * personal information.
	 */
	public static function build_top_processes($node) {
		if (!self::has_primitive($node, 'top_processes')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot say what is using its processor and memory. "
				. AgentVocabulary::needs_newer_agent_text($node, ['top_processes']));
		}
		return self::build_top_processes_primitive($node);
	}

	public static function build_top_processes_primitive($node) {
		return ['primitive' => 'top_processes', 'params' => []];
	}

	/**
	 * The state of a machine's PHP fence and start-up binding (agent
	 * 1.155.0): fenced or the reason why not, a failed proof's release and
	 * reason, the sites that have not proved themselves, and per site a count
	 * of the writes the fence refused since PHP last started. PRIMITIVE ONLY,
	 * a machine word that takes nothing; counts and reasons, never a log line.
	 */
	public static function build_php_sandbox_status($node) {
		if (!self::has_primitive($node, 'php_sandbox_status')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot say more about its PHP fence than its host report does. "
				. AgentVocabulary::needs_newer_agent_text($node, ['php_sandbox_status']));
		}
		return self::build_php_sandbox_status_primitive($node);
	}

	public static function build_php_sandbox_status_primitive($node) {
		return ['primitive' => 'php_sandbox_status', 'params' => []];
	}

	/** The hours a mail_log_summary may cover; the node checks the same range. */
	const MAIL_LOG_SUMMARY_MAX_HOURS = 168;

	/**
	 * What this machine's own Postfix did with the mail sent to the site over
	 * the last $hours (1 to 168): connections, deliveries, deferrals, the
	 * handler's refusals and Postfix's by compiled reason, and the newest 20
	 * outcomes with their domains. Compiled counts only, never an address, IP
	 * or remote text. PRIMITIVE ONLY, a site word, behind the owner's
	 * log-access switch.
	 */
	public static function build_mail_log_summary($node, $hours = 24) {
		if (!self::has_primitive($node, 'mail_log_summary')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot summarise its mail log. "
				. AgentVocabulary::needs_newer_agent_text($node, ['mail_log_summary']));
		}
		self::assert_log_access($node);
		return self::build_mail_log_summary_primitive($node, $hours);
	}

	public static function build_mail_log_summary_primitive($node, $hours = 24) {
		if (!is_numeric($hours) || (int)$hours != $hours || (int)$hours < 1 || (int)$hours > self::MAIL_LOG_SUMMARY_MAX_HOURS) {
			throw new Exception('Hours must be between 1 and ' . self::MAIL_LOG_SUMMARY_MAX_HOURS . '.');
		}
		return ['primitive' => 'mail_log_summary', 'params' => ['hours' => (int)$hours]];
	}

	public static function build_mailbox_status_primitive($node, $domain = '') {
		$domain = strtolower(trim((string)$domain));
		return ['primitive' => 'mailbox_status', 'params' => $domain !== '' ? ['domain' => $domain] : []];
	}

	/**
	 * One fixed test message from one of the site's own ordinary mail domains
	 * to the one probe mailbox, so a receiver's SPF, DKIM and DMARC verdicts
	 * can be read. PRIMITIVE ONLY; an operate word. The node refuses a domain
	 * it does not host, a protected one, test mode and a second send within
	 * ten minutes.
	 */
	public static function build_mail_test_send($node, $domain) {
		$domain = strtolower(trim((string)$domain));
		if ($domain === '' || strlen($domain) > 253 || !preg_match(self::MAILBOX_STATUS_DOMAIN_PATTERN, $domain)) {
			throw new Exception("'" . mb_substr($domain, 0, 60) . "' is not a domain name.");
		}
		if (!self::has_primitive($node, 'mail_test_send')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot send a test message. "
				. AgentVocabulary::needs_newer_agent_text($node, ['mail_test_send']));
		}
		return self::build_mail_test_send_primitive($node, $domain);
	}

	public static function build_mail_test_send_primitive($node, $domain) {
		return ['primitive' => 'mail_test_send', 'params' => ['domain' => strtolower(trim((string)$domain))]];
	}

	/**
	 * This site's view of its mail relay: versions, health, map push, pickup,
	 * the transport key's kind, mail arriving (agent 1.101.0). PRIMITIVE ONLY,
	 * and it takes nothing; a site word. The relay itself has no agent.
	 */
	public static function build_relay_status($node) {
		if (!self::has_primitive($node, 'relay_status')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its mail relay. "
				. AgentVocabulary::needs_newer_agent_text($node, ['relay_status']));
		}
		return self::build_relay_status_primitive($node);
	}

	public static function build_relay_status_primitive($node) {
		return ['primitive' => 'relay_status', 'params' => []];
	}

	/**
	 * Why this plane will not ask the machine to reboot, or null. The node
	 * refuses each of these itself (reboot_machine.sh); asking here names the
	 * reason before a job is queued, from what the plane already knows: a
	 * container site is not a machine, and a machine whose encrypted data root
	 * would wait at boot for its recovery key is not rebooted from here.
	 */
	public static function reboot_refusal($node): ?string {
		if (trim((string)$node->get('mgn_container_name')) !== '') {
			return 'This site runs in a container; reboot its server from the server\'s own node.';
		}
		if (DataRootEscrowSync::run_under_way($node)) {
			return 'Its data root is being encrypted, decrypted or re-keyed, and a boot mid-run opens only with the recovery key. Reboot when the run has finished.';
		}
		if (!IpSwapMove::opens_by_itself($node)) {
			return 'Its data root is encrypted and has no escrow holder, so it would wait at boot for someone to type its recovery key.';
		}
		return null;
	}

	/**
	 * Reboot the machine twenty seconds after the job reports (agent 1.76.0).
	 * PRIMITIVE ONLY, and it takes nothing. The node refuses where the reboot
	 * cannot be proved safe, and so does this plane where it already knows
	 * (reboot_refusal). The job's result keeps the boot id before; the next
	 * host report's boot id says the machine came back
	 * (JobResultProcessor::reboot_seen).
	 */
	public static function build_reboot_machine($node) {
		if (!self::has_primitive($node, 'reboot_machine')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be rebooted from here. "
				. AgentVocabulary::needs_newer_agent_text($node, ['reboot_machine']));
		}
		$why = self::reboot_refusal($node);
		if ($why !== null) {
			throw new Exception($why);
		}
		return self::build_reboot_machine_primitive($node);
	}

	public static function build_reboot_machine_primitive($node) {
		return ['primitive' => 'reboot_machine', 'params' => []];
	}

	/**
	 * Is this node a site in a container, rather than a machine? Returns
	 * ['host_node' => its host's node or null] when it is, null when it is the
	 * machine. A container has its container name; a Docker host's own node
	 * carries its placement record (mgn_mgh_managed_host_id) too, and is the
	 * machine when that record names it as the host.
	 */
	public static function container_node_host($node): ?array {
		$host_id = (int)$node->get('mgn_mgh_managed_host_id');
		$host = $host_id ? new ManagedHost($host_id, TRUE) : null;
		$host_node = ($host && $host->key) ? $host->host_node() : null;
		if (trim((string)$node->get('mgn_container_name')) !== '') {
			return array('host_node' => $host_node);
		}
		if ($host_id && $host_node && (int)$host_node->key !== (int)$node->key) {
			return array('host_node' => $host_node);
		}
		return null;
	}

	/**
	 * Has the node's owner left log access on, as the node last reported? The
	 * node enforces this itself; asking here only saves queuing a job whose
	 * answer is already known. An agent that has never reported (no log words)
	 * passes: has_primitive already turned it away.
	 */
	public static function log_access_refusal($node): ?string {
		if ((string)$node->get('mgn_agent_log_access') === 'off' && self::machine_has_no_site($node)) {
			// An agent before 1.102.0 on a machine with no site: there is no
			// switch to turn on; a newer agent reads the host's logs.
			return "This machine has no site, and its agent ("
				. ((string)$node->get('mgn_agent_version') ?: 'version unknown')
				. ") reads its host's logs only from agent 1.102.0 on.";
		}
		if ((string)$node->get('mgn_agent_log_access') === 'off') {
			return "The owner of '{$node->get('mgn_slug')}' has not allowed log access: the "
				. "agent_log_access switch on that site's Management Node page is off, and the node "
				. "refuses log requests while it is.";
		}
		return null;
	}

	private static function assert_log_access($node) {
		$refusal = self::log_access_refusal($node);
		if ($refusal !== null) {
			throw new Exception($refusal);
		}
	}

	private static function bounded_log_count($n, $what) {
		if (!is_numeric($n) || (int)$n < 1 || (int)$n > self::LOG_MAX_COUNT) {
			throw new Exception(ucfirst($what) . ' must be between 1 and ' . self::LOG_MAX_COUNT . '.');
		}
		return (int)$n;
	}

	/**
	 * Run fail2ban housekeeping on the machine now: host_housekeeping.sh (the
	 * jails and their drop-ins, the trusted-proxy list, the rest of the host's
	 * daily housekeeping) through the same root runner the host timer uses, in
	 * its single-installer mode, under the runner lock. Idempotent: it is what
	 * the timer already runs daily, and running it now leaves the host in the
	 * state the release defines. The transcript is the record; the runner's
	 * exit code is fail-safe zero, so JobResultProcessor::process_host_converge
	 * reads the transcript for "host_housekeeping.sh: ok" and marks the job
	 * from that, then queues one host_report so the Host card shows the
	 * machine after the run.
	 *
	 * Nothing crosses the wire but the request. WHICH installer runs is a
	 * constant compiled into the agent (--only=host_housekeeping.sh), not a
	 * parameter, and the runner refuses any name outside its own core list
	 * anyway. So there is no field through which this plane, or a compromised
	 * one, could choose an installer, a path or a tree.
	 *
	 * PRIMITIVE ONLY. There is no build_host_converge_ssh and no API route, and
	 * there never will be: the SSH way to converge a host is a command, which
	 * is the shape this vocabulary exists to end. A node whose reported
	 * vocabulary lacks the word is refused here with the fix in the message.
	 * The repair step recipe fail2ban calls (agent_tier1_recipes.md, slice 5),
	 * proven here on its own under the job model first.
	 */
	public static function build_host_converge($node) {
		if (!self::has_primitive($node, 'host_converge')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot run host housekeeping. "
				. AgentVocabulary::needs_newer_agent_text($node, ['host_converge']));
		}
		return self::build_host_converge_primitive($node);
	}

	public static function build_host_converge_primitive($node) {
		return ['primitive' => 'host_converge', 'params' => []];
	}

	/**
	 * Move a host's data onto its data root, /srv/joinery (one_data_root WP4,
	 * D5): the data_root_migrate word, which runs joinery_data_root.sh migrate.
	 * The node's sites, database and mail stop for as long as one copy of the
	 * data takes; a move that does not finish puts everything back, and the
	 * originals stay on the node until its data root has passed a reboot.
	 *
	 * Nothing crosses the wire but the request: what moves, and how large a
	 * data root to make, the node works out from what it holds. Never a site
	 * container: its data is its volumes, which move with its host.
	 */
	public static function build_data_root_migrate($node) {
		if ((string)$node->get('mgn_container_name') !== '') {
			throw new Exception("'{$node->get('mgn_slug')}' is a site container; its data is its volumes, which move when its host's data does.");
		}
		if (!self::has_primitive($node, 'data_root_migrate')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot move its data onto a data root. "
				. AgentVocabulary::needs_newer_agent_text($node, ['data_root_migrate']));
		}
		return self::build_data_root_migrate_primitive($node);
	}

	public static function build_data_root_migrate_primitive($node) {
		return ['primitive' => 'data_root_migrate', 'params' => []];
	}

	/**
	 * Enrol a node's encrypted data root with this management node as its
	 * escrow holder (specs/hosted_data_promise_disk_encryption.md D3, WP2): the
	 * data_root_enrol word. Nothing crosses in the job: the node signs its
	 * enrolment with its unlock identity and its node key, and the secret is
	 * handed to it in answer (EscrowEndpoint), never written to this job.
	 */
	public static function build_data_root_enrol($node) {
		if (!self::has_primitive($node, 'data_root_enrol')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot enrol an encrypted data root. "
				. AgentVocabulary::needs_newer_agent_text($node, ['data_root_enrol']));
		}
		return self::build_data_root_enrol_primitive($node);
	}

	public static function build_data_root_enrol_primitive($node) {
		return ['primitive' => 'data_root_enrol', 'params' => []];
	}

	/**
	 * Encrypt a node's data root where it stands (D5): the data_root_encrypt
	 * word. keep_provider_layer is the D-L exception (the five machines that
	 * predate the one-layer rule keep the provider's disk encryption too);
	 * the caller decides it from what the provider reports (D1a).
	 */
	public static function build_data_root_encrypt($node, bool $keep_provider_layer = false) {
		if ((string)$node->get('mgn_container_name') !== '') {
			throw new Exception("'{$node->get('mgn_slug')}' is a site container; its data is its volumes, encrypted when its host's data root is.");
		}
		if (!self::has_primitive($node, 'data_root_encrypt')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot encrypt its data root. "
				. AgentVocabulary::needs_newer_agent_text($node, ['data_root_encrypt']));
		}
		return self::build_data_root_encrypt_primitive($node, $keep_provider_layer);
	}

	public static function build_data_root_encrypt_primitive($node, bool $keep_provider_layer = false) {
		return ['primitive' => 'data_root_encrypt', 'params' => $keep_provider_layer ? ['keep_provider_layer' => true] : []];
	}

	/** Undo it, online (D5 step 7): the data_root_decrypt word. */
	public static function build_data_root_decrypt($node) {
		if (!self::has_primitive($node, 'data_root_decrypt')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot decrypt its data root. "
				. AgentVocabulary::needs_newer_agent_text($node, ['data_root_decrypt']));
		}
		return self::build_data_root_decrypt_primitive($node);
	}

	public static function build_data_root_decrypt_primitive($node) {
		return ['primitive' => 'data_root_decrypt', 'params' => []];
	}

	/**
	 * Re-encrypt it under a new volume key, online (D8): the data_root_rekey
	 * word, after a recovery key that may have been seen.
	 */
	public static function build_data_root_rekey($node) {
		if (!self::has_primitive($node, 'data_root_rekey')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot re-encrypt its data root under a new key. "
				. AgentVocabulary::needs_newer_agent_text($node, ['data_root_rekey']));
		}
		return self::build_data_root_rekey_primitive($node);
	}

	public static function build_data_root_rekey_primitive($node) {
		return ['primitive' => 'data_root_rekey', 'params' => []];
	}

	/** The first agent whose data_root_recipient takes an X-Wing key. */
	const DATA_ROOT_RECIPIENT_XWING_MIN_AGENT_VERSION = '1.149.4';

	/**
	 * The recovery public key a node's encrypted data root is sealed to (D2):
	 * the data_root_recipient word. Public; the node checks its shape.
	 */
	public static function build_data_root_recipient($node, string $public_key) {
		// An X-Wing key (specs/post_quantum_sealing.md R3): the agent seals the
		// break-glass copy to nothing else.
		if (!preg_match('#^[A-Za-z0-9+/]{1622}==$#', $public_key) || strlen((string)base64_decode($public_key, true)) !== XWing::PUBLIC_KEY_BYTES) {
			throw new Exception('That is not a recovery public key (a 1216-byte X-Wing key).');
		}
		if (!self::has_primitive($node, 'data_root_recipient')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot take a recovery recipient. "
				. AgentVocabulary::needs_newer_agent_text($node, ['data_root_recipient']));
		}
		// An older agent has the word and refuses the key: its check is for a
		// shorter one.
		$agent = (string)AgentVocabulary::version($node);
		if ($agent === '' || version_compare($agent, self::DATA_ROOT_RECIPIENT_XWING_MIN_AGENT_VERSION, '<')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot take this recovery key: its agent is older than "
				. self::DATA_ROOT_RECIPIENT_XWING_MIN_AGENT_VERSION . '. Update the agent, then try again.');
		}
		return self::build_data_root_recipient_primitive($node, $public_key);
	}

	public static function build_data_root_recipient_primitive($node, string $public_key = '') {
		return ['primitive' => 'data_root_recipient', 'params' => ['public_key' => $public_key]];
	}

	/**
	 * The provider's own disk encryption under a machine, as this management
	 * node knows it (E2, B114): the data_root_provider_layer word. Its
	 * joinery_data_root.sh then refuses to encrypt the data root in place
	 * while it is enabled, unless this side keeps both layers on a management
	 * node, and its site's Backups page says why. DataRootLayers::push_provider_layer
	 * sends it.
	 */
	public static function build_data_root_provider_layer($node, string $layer) {
		if (!in_array($layer, array('enabled', 'disabled'), true)) {
			throw new Exception("The provider's disk encryption is told as enabled or disabled, not '{$layer}'.");
		}
		if (self::container_node_host($node) !== null) {
			throw new Exception("Node '{$node->get('mgn_slug')}' is a site in a container: its host's machine is told the provider's layer.");
		}
		if (!self::has_primitive($node, 'data_root_provider_layer')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be told the provider's disk encryption under it. "
				. AgentVocabulary::needs_newer_agent_text($node, ['data_root_provider_layer']));
		}
		return self::build_data_root_provider_layer_primitive($node, $layer);
	}

	public static function build_data_root_provider_layer_primitive($node, string $layer = '') {
		return ['primitive' => 'data_root_provider_layer', 'params' => ['layer' => $layer]];
	}

	/**
	 * What would restart this agent if it stopped: the agent_report observe
	 * word of recipe agent_supervision (agent_tier1_recipes.md). The node
	 * reads the same four files restart_agent reads before it will exit —
	 * whether systemd supervises this very process with a restarting unit,
	 * and whether the cron keepalive is installed, executable and on. No
	 * process runs, no parameters, no file content travels. The recipe loop
	 * asks this on its own schedule; the plane asks it here when a person
	 * wants the answer now.
	 */
	public static function build_agent_report($node) {
		if (!self::has_primitive($node, 'agent_report')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot report its supervision. "
				. AgentVocabulary::needs_newer_agent_text($node, ['agent_report']));
		}
		return self::build_agent_report_primitive($node);
	}

	public static function build_agent_report_primitive($node) {
		return ['primitive' => 'agent_report', 'params' => []];
	}

	/**
	 * Would an upgrade stop before it started: the upgrade_preflight observe
	 * word. The node checks its signed manifest, its five deployment files, its
	 * VERSION, the upgrade lock, room to stage a release and its active theme,
	 * and answers pass or fail per check with a short reason. No parameters, no
	 * content. A staged rollout asks this of a node before it queues its apply
	 * (specs/release_file_repair.md).
	 */
	public static function build_upgrade_preflight($node) {
		if (!self::has_primitive($node, 'upgrade_preflight')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot check an upgrade first. "
				. AgentVocabulary::needs_newer_agent_text($node, ['upgrade_preflight']));
		}
		return self::build_upgrade_preflight_primitive($node);
	}

	public static function build_upgrade_preflight_primitive($node) {
		return ['primitive' => 'upgrade_preflight', 'params' => []];
	}

	/**
	 * Put one deployment file back to the bytes the node's installed release
	 * signed: the restore_release_file operate word. `file` is one of the five
	 * files an upgrade replaces first (ReleaseManifestSource::SELF_UPDATE_FILES,
	 * mirrored from the agent's own compiled list); the node refuses anything
	 * else, and refuses bytes that are not the signed ones whoever offers them.
	 */
	public static function build_restore_release_file($node, $file) {
		if (!self::has_primitive($node, 'restore_release_file')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot restore a release file. "
				. AgentVocabulary::needs_newer_agent_text($node, ['restore_release_file']));
		}
		return self::build_restore_release_file_primitive($node, $file);
	}

	public static function build_restore_release_file_primitive($node, $file = null) {
		$file = (string)$file;
		if (!in_array($file, ReleaseManifestSource::SELF_UPDATE_FILES, true)) {
			throw new Exception('restore_release_file names one of the five deployment files an upgrade replaces first.');
		}
		return ['primitive' => 'restore_release_file', 'params' => ['file' => $file]];
	}

	/**
	 * Put every deployment file that differs from the node's signed release
	 * back at once: the repair_release_files operate word (agent 1.79.0,
	 * specs/release_file_repair_by_hash.md). No parameters: the node decides
	 * which of the five differ, takes each from its kept copy or asks this
	 * management node for it by the hash its manifest lists, and refuses bytes
	 * that are not the signed ones whoever offers them. The same word recipe
	 * release_files runs on the node's own clock; this is it on demand.
	 */
	public static function build_repair_release_files($node) {
		if (!self::has_primitive($node, 'repair_release_files')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot repair its release files in one step. "
				. AgentVocabulary::needs_newer_agent_text($node, ['repair_release_files']));
		}
		return self::build_repair_release_files_primitive($node);
	}

	public static function build_repair_release_files_primitive($node) {
		return ['primitive' => 'repair_release_files', 'params' => []];
	}

	/**
	 * Write the agent's own supervision — the unit file, the cron keepalive,
	 * the enabled switch — by running install_agent.sh through the host
	 * runner in its single-installer mode, under the runner lock: the
	 * agent_converge operate word of recipe agent_supervision. Which
	 * installer runs is a constant compiled into the agent
	 * (--only=install_agent.sh), never a parameter. Under the job marker the
	 * installer writes supervision and restarts nothing; the running agent
	 * swaps itself only through its own signed self-update. Refused by the
	 * node on a machine with no site, since the support bundle carries no
	 * install_agent.sh.
	 *
	 * PRIMITIVE ONLY, for the same reason as host_converge: the SSH way to
	 * do this is a command, which is the shape this vocabulary ends.
	 */
	public static function build_agent_converge($node) {
		if (!self::has_primitive($node, 'agent_converge')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot converge its agent's supervision. "
				. AgentVocabulary::needs_newer_agent_text($node, ['agent_converge']));
		}
		return self::build_agent_converge_primitive($node);
	}

	public static function build_agent_converge_primitive($node) {
		return ['primitive' => 'agent_converge', 'params' => []];
	}

	/**
	 * Restart a node's agent.
	 *
	 * PRIMITIVE ONLY, and that is the interesting part: there is no
	 * build_restart_agent_ssh below, and there never will be. The SSH way to
	 * restart an agent is `pkill -x joinery-agent` — a command, which is the one
	 * thing A1 says this plane may not send. So the operation exists on exactly
	 * one transport, and a node that has not paired simply cannot be asked
	 * (can_run() reports why). An operation whose only implementation is the
	 * safe one cannot be performed the unsafe way by accident.
	 *
	 * It exists because of a real morning: three container nodes inherited an
	 * flock on the site's .upgrade.lock across a fork and refused every later
	 * upgrade with 'Another upgrade is already running', held by the agent
	 * itself. The agents were healthy enough to poll and take work. Clearing it
	 * needed a human with an SSH key on each machine, which is the errand this
	 * whole migration exists to end.
	 *
	 * The node may refuse, and a refusal here is the primitive working. It
	 * restarts only when it can prove something will start it again — systemd
	 * supervising this process, or the cron keepalive installed.
	 * An agent that exits under no supervisor does not come back, and after the
	 * Phase 3 cutover there is no SSH key left to go and start it with. That
	 * decision is the node's because the node is the only party that can see the
	 * answer: this plane cannot read the node's supervision files, and a plane
	 * that guessed would be guessing about whether it is about to lose the node.
	 */
	public static function build_restart_agent($node) {
		if (!self::has_primitive($node, 'restart_agent')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be asked to restart its agent: "
				. "no agent has paired with this plane. Restarting is an agent primitive and has "
				. "deliberately no SSH equivalent — the SSH version would be an arbitrary command."
			);
		}
		return self::build_restart_agent_primitive($node);
	}

	/**
	 * Primitive path: a NAME and nothing else. There is nothing to configure
	 * about becoming new again, and a parameter would only be a way for this
	 * plane to influence how the node comes back.
	 *
	 * The agent posts this job's result BEFORE it exits. A job that ended when
	 * the process did would sit claimed until the plane's claim timeout returned
	 * it to pending, and the restarted agent would run it again — a restart that
	 * reads as a hang, and then repeats.
	 */
	public static function build_restart_agent_primitive($node) {
		return ['primitive' => 'restart_agent', 'params' => []];
	}

	/**
	 * Point a site's upgrade source at the management node its agent is
	 * enrolled with (agent 1.143.0). A NAME and nothing else: the agent reads
	 * the address from its own enrollment, so this plane cannot name another,
	 * and writes it only if that address serves releases.
	 */
	public static function build_follow_plane_upgrade_source($node) {
		if (!self::has_primitive($node, 'follow_plane_upgrade_source')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be asked to take its releases from here: "
				. AgentVocabulary::needs_newer_agent_text($node, ['follow_plane_upgrade_source']));
		}
		return self::build_follow_plane_upgrade_source_primitive($node);
	}

	public static function build_follow_plane_upgrade_source_primitive($node) {
		return ['primitive' => 'follow_plane_upgrade_source', 'params' => []];
	}


	/**
	 * Publish a new upgrade from the management node (runs locally).
	 * If major/minor/patch are in $params, passes them as an explicit version arg;
	 * otherwise the CLI auto-detects the next version.
	 */
	/**
	 * Build and sign a release from this management node's own tree, as a job
	 * of this management node's OWN agent.
	 *
	 * $node is the plane's record of itself (ManagedNode::self_node()). There
	 * is no other transport: the publisher reads the fleet trust root at
	 * config/agent_signing_key, which is 600 root:root on a publishing box, so
	 * the only process that can run it is the root agent — and the only way to
	 * ask that agent is the same signed, vocabulary-bound channel every other
	 * node is asked through. A plane with no record of itself, or whose own
	 * agent predates the primitive, cannot publish from the dashboard and is
	 * told so here rather than handed a job that fails later.
	 */
	public static function build_publish_upgrade($node, $params) {
		// A management node upgrades another node; what that node serves is
		// published there, from its own Upgrades page.
		if (!$node->is_self()) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' publishes its own releases, from its own Upgrades page "
				. '(/admin/server_manager/publish_upgrade there). This management node upgrades it but does not publish for it.');
		}
		if (!self::has_primitive($node, 'publish_upgrade')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot publish: that needs this management node's own "
				. 'agent, paired to this site and offering publish_upgrade. '
				. AgentVocabulary::needs_newer_agent_text($node, ['publish_upgrade']));
		}
		if (!$node->is_management_node()) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot publish: it is not a management node. A release is "
				. 'published from a site with the Server Manager plugin active, which is what serves it; '
				. 'this node has not reported that it is one (server_manager at poll, or check_status server_manager_active).');
		}
		// This site's own release: only where it publishes.
		if (!SmPublishing::enabled()) {
			throw new Exception(SmPublishing::off_text());
		}
		return self::build_publish_upgrade_primitive($node, $params);
	}

	/**
	 * Whether the Publish Release action is offered for a node: its agent
	 * carries the primitive AND the node itself says it is a management node.
	 * The vocabulary alone is not enough — every agent compiles the primitive
	 * in, and a plain site republishing itself is work for a release nothing
	 * reads (specs/publish_as_node_action.md: "A plain node. Never publishes.").
	 */
	public static function can_publish_release($node): bool {
		return self::has_primitive($node, 'publish_upgrade') && $node->is_management_node()
			&& (!$node->is_self() || SmPublishing::enabled());
	}

	/**
	 * Have this site's own agent build itself from the agent's source and
	 * restart into it (the agent's build_own_agent). No release is made.
	 *
	 * The agent is the only way to reach a publishing box, and a new agent
	 * otherwise arrives there only as a side effect of a publish that got far
	 * enough. This is the road a fix in the agent takes when a publish is what
	 * is broken, and a publish queues it ahead of itself
	 * (ApplyAndPublish::createPublishJob()), so it runs under the newest agent.
	 *
	 * Only for the site that writes new release numbers. Every agent has the
	 * word compiled in and SmPublishing::enabled() is also true on a site
	 * that passes on the release it received, so neither is the test: a site
	 * that republishes takes its agent from the release, like any node.
	 */
	public static function build_build_own_agent($node) {
		if (!$node->is_self()) {
			throw new Exception("Node '{$node->get('mgn_slug')}' takes its agent from the releases it receives. "
				. 'Only the site that publishes new releases builds its own agent, from its own Upgrades page.');
		}
		if (!DeploymentHelper::mayMintReleaseVersion()) {
			throw new Exception('This site passes on the release it received and takes its agent from that release. '
				. 'Only the site that writes new release numbers builds its own agent.');
		}
		if (!self::has_primitive($node, 'build_own_agent')) {
			throw new Exception("This site's agent cannot build itself yet. "
				. AgentVocabulary::needs_newer_agent_text($node, ['build_own_agent']));
		}
		return self::build_build_own_agent_primitive($node);
	}

	/**
	 * Primitive path: a NAME and nothing else. Where the source is, which
	 * branch, which compiler and which keys go into the binary are all the
	 * agent's to read on its own machine, so this plane cannot name another
	 * source or another key. The agent posts the job's result before it
	 * restarts, as restart_agent does.
	 */
	public static function build_build_own_agent_primitive($node) {
		return ['primitive' => 'build_own_agent', 'params' => []];
	}

	/** Whether the Update agent button, and the agent job ahead of a publish, are offered for a node. */
	public static function can_build_own_agent($node): bool {
		return $node->is_self() && DeploymentHelper::mayMintReleaseVersion() && self::has_primitive($node, 'build_own_agent');
	}

	/**
	 * Primitive path: the version and the notes, exactly as the operator typed
	 * them. The version is required on the wire — the publisher reads its first
	 * argument as a number only when it looks like one, and a job should say
	 * what it publishes rather than have the node guess. The publisher keeps
	 * every rule about the number (may this box mint it, is it a duplicate, is
	 * it lower than VERSION); this only bounds the shape.
	 */
	public static function build_publish_upgrade_primitive($node, $params = []) {
		if (!isset($params['major'], $params['minor'], $params['patch'])) {
			throw new Exception('A publish names its version: major, minor and patch are all required.');
		}
		$notes = trim((string)($params['release_notes'] ?? ''));
		if ($notes === '') {
			throw new Exception('A publish carries release notes.');
		}
		self::assert_publish_notes_fit($notes);
		return ['primitive' => 'publish_upgrade', 'params' => [
			'version' => intval($params['major']) . '.' . intval($params['minor']) . '.' . intval($params['patch']),
			'notes'   => $notes,
		]];
	}

	/**
	 * The most release notes a publish carries, in bytes: the agent's bound on
	 * publish_upgrade's notes (publishNotesMaxLen). Bytes, not characters: a
	 * dash or a curly quote is three.
	 */
	const PUBLISH_NOTES_MAX_BYTES = 4000;

	/** Refuses notes the node would refuse, before any job is made, saying by how much. */
	public static function assert_publish_notes_fit($notes) {
		$bytes = strlen((string)$notes);
		if ($bytes > self::PUBLISH_NOTES_MAX_BYTES) {
			throw new Exception('The release notes are ' . $bytes . ' bytes and a publish carries '
				. self::PUBLISH_NOTES_MAX_BYTES . ' at most. Shorten them by ' . ($bytes - self::PUBLISH_NOTES_MAX_BYTES)
				. ' or more (a dash or a curly quote counts as three). Nothing was started.');
		}
	}

	/** $notes cut to what a publish carries, at the last whole line that fits. */
	public static function fit_publish_notes($notes) {
		$notes = (string)$notes;
		if (strlen($notes) <= self::PUBLISH_NOTES_MAX_BYTES) {
			return $notes;
		}
		$cut = mb_strcut($notes, 0, self::PUBLISH_NOTES_MAX_BYTES, 'UTF-8');
		$line = strrpos($cut, "\n");
		return rtrim($line !== false && $line > self::PUBLISH_NOTES_MAX_BYTES / 2 ? substr($cut, 0, $line) : $cut);
	}

	// ── Backup target helpers ──

	/**
	 * There is deliberately no way to write a node's recovery key from here, and
	 * no way to hand one to a job.
	 *
	 * That key decides who can open every backup the node makes — the ones the
	 * node takes for itself and the ones this management node takes of it, which
	 * are the same key now. Its custodian is whoever administers the node, and
	 * possession is proven there, against a challenge that node issued. A management
	 * node that could write it, or could pass one with a run, would be a management
	 * node that could quietly become the only party able to read the fleet.
	 *
	 * `set_recovery_key.php --report` is still asked during check_status, because
	 * whether a node holds a proven key decides whether it can be backed up at
	 * all — see assert_node_can_be_backed_up(). It reports and only reports.
	 */

	/**
	 * Refuse to build a backup job for a node that cannot encrypt one.
	 *
	 * The node refuses these runs itself — that is the guard, and it holds
	 * whatever a management node believes. This is the second thing: failing at
	 * BUILD time puts the reason in front of the operator immediately, and keeps
	 * the fleet schedule from filling the job log with runs that were never going
	 * to work. Never silently downgrade: the alternative to a refusal here is an
	 * unencrypted copy of a whole site in somebody else's backup storage.
	 */
	private static function assert_node_can_be_backed_up($node) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/RecoveryKeyFleet.php'));

		$state = RecoveryKeyFleet::node_state($node);
		if ($state['state'] === 'n/a' || RecoveryKeyFleet::has_own_key($state)) {
			return;
		}
		throw new Exception(
			"Node '" . $node->get('mgn_slug') . "' cannot be backed up. "
			. RecoveryKeyFleet::blocker_summary($state));
	}

	/**
	 * One of a node's storage spaces (specs/storage_targets.md §3): the one
	 * $space_id names when it is this node's, else, for 0, its active space.
	 * Null when the node has none, or the id is not one of its own. Nothing is
	 * inferred: a node with no space backs up on its own disk only (R6).
	 */
	public static function node_space($node, $space_id = 0) {
		if (!$node || !$node->key) {
			return null;
		}
		return StorageSpace::owned(StorageSpace::OWNER_NODE, (int)$node->key, (int)$space_id);
	}

	/** A node's space to read a backup from, or an exception naming why there is none. */
	private static function read_space($node, $space_id) {
		$space = self::node_space($node, $space_id);
		if (!$space) {
			throw new Exception((int)$space_id > 0
				? "That backup storage is not node '{$node->get('mgn_slug')}''s."
				: "Node '{$node->get('mgn_slug')}' has no backup storage to read from.");
		}
		if (!$space->target()) {
			throw new Exception('The backup target holding ' . $space->describe() . ' has been deleted.');
		}
		return $space;
	}

	/**
	 * The target of a node's active space, switched on or off, or null. What a
	 * read with no space named uses: a target that is switched off takes no
	 * new backups but still holds the ones it has.
	 */
	public static function get_target($node) {
		$space = self::node_space($node);
		return $space ? $space->target() : null;
	}

	/**
	 * The space a node's new backups go to: its active space while that
	 * space's target is switched on, else null — never somewhere the operator
	 * did not choose.
	 */
	public static function write_space($node) {
		$space = self::node_space($node);
		$target = $space ? $space->target() : null;
		return ($target && $target->get('bkt_enabled')) ? $space : null;
	}

	/** The target of write_space(), or null. */
	public static function write_target($node) {
		$space = self::write_space($node);
		return $space ? $space->target() : null;
	}

	/** Why write_space() gave nothing, as a clause for a refusal. */
	private static function write_target_refusal($node) {
		$space = self::node_space($node);
		if (!$space) {
			return 'it has no backup storage; move it to a backup target on its page';
		}
		$target = $space->target();
		if (!$target) {
			return 'the backup target it backs up to has been deleted; move it to another on its page';
		}
		return 'the backup target "' . $target->get('bkt_name') . '" it backs up to is switched off; '
			. 'switch it on or move the node to another target';
	}

	/**
	 * Upload one already-existing backup file from the node to its cloud target —
	 * the Backups tab's per-file action, for a backup that is sitting local-only
	 * because its original upload hit a transient provider failure.
	 *
	 * The file lives on the node, so the transfer runs there. Routing it through
	 * the management node instead would drag the whole archive down and push it back
	 * up again for no reason.
	 *
	 * Never deletes the local copy, whatever the node's delete-after-upload setting
	 * says: an operator asking for an offsite copy of a file they are looking at
	 * did not ask for that file to disappear. Deleting stays an explicit action.
	 */
	public static function build_upload_backup($node, $params = []) {
		$filename = basename(trim((string)($params['filename'] ?? '')));
		if ($filename === '' || $filename === '.' || $filename === '..') {
			throw new Exception('No backup filename given.');
		}
		if (!self::has_primitive($node, 'upload_backup')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot push a backup to backup storage: that needs a "
				. 'paired agent. There is no SSH equivalent — the old one heredoc-fed the node an '
				. 'uploader with the bucket credentials inside it. Pair the node.');
		}
		return self::build_upload_backup_primitive($node, $params);
	}

	/**
	 * Primitive path: the node uploads one of its own backups.
	 *
	 * THE PLANE CANNOT NAME A PATH. It sends a bare filename; the node resolves
	 * it inside its own compiled-in backup directory and refuses anything that
	 * is not a recognised backup artifact. Under the SSH path UPLOAD_FILE was a
	 * full path composed here, so a compromised plane could have named any file
	 * on any node and had it uploaded to a bucket it controls — read-anything-
	 * from-every-node, wearing a backup's clothes. That is not narrowed by this
	 * change, it is unsayable: there is no parameter of the shape.
	 *
	 * The object key is composed on the node from prefix/slug/profile/filename,
	 * beside the backup run's own archives for that profile, so retention prunes
	 * a re-upload and the stored-bytes figure counts it.
	 *
	 * provider and target_name are deliberately NOT sent. backup_run declares
	 * them because the backup engine writes history rows keyed on them; an
	 * upload writes none, so they are out of the vocabulary rather than sent and
	 * ignored — an ignored parameter is a lie the sender believes.
	 */
	public static function build_upload_backup_primitive($node, $params = []) {
		self::assert_node_takes_broker($node, 'upload a backup');
		$space = self::write_space($node);
		if (!$space) {
			throw new Exception("Node '{$node->get('mgn_slug')}' cannot upload: " . self::write_target_refusal($node) . '.');
		}
		self::assert_node_takes_lock($node, $space, 'upload a backup');
		$target = $space->target();
		$primitive_params = [
			'filename'        => basename(trim((string)($params['filename'] ?? ''))),
			// WHOSE backup, not where it is. This plane takes manager-profile
			// backups, so that is the default; the node maps the name to a
			// directory from its own configured backup base.
			'profile'         => in_array(($params['profile'] ?? ''), ['site', 'manager'], true)
				? $params['profile'] : 'manager',
			'bucket'          => $target->get('bkt_bucket'),
			'path_prefix'     => $space->prefix_part(),
			'slug'            => $space->folder(),
			// The placeholder, not the secret: a broker run of kind upload,
			// opened when the job is handed out (AgentChannelEndpoint), so its
			// token never rests in the job row.
			'credentials_b64' => self::broker_slot($space, 'upload'),
		];

		// Send the flag only when it is true — never as false.
		//
		// The node's script refuses an unrecognised key, so a config that always
		// carried the field would fail outright on a node whose core predates it.
		// A node that has not upgraded keeps doing exactly what it always did.
		//
		// It is a BOOLEAN, not a sidecar filename, and that is the whole reason
		// the fence holds: the plane names an archive and asks for its key to
		// travel too; the NODE derives <archive>.keys.json. Letting the plane
		// name the sidecar directly would have reopened "the plane can express a
		// path", which is the one property this primitive exists to remove.
		if (!empty($params['include_envelope'])) {
			$primitive_params['include_envelope'] = true;
		}

		return ['primitive' => 'upload_backup', 'params' => $primitive_params];
	}

	/**
	 * Bring one of a node's own backups back from backup storage, onto the node.
	 *
	 * THE OPERATION THAT MADE RESTORE POSSIBLE AGAIN. Every node in the fleet
	 * deletes its local archive once it is safely uploaded — right for a small
	 * disk, and it means the normal state of a machine is "my backups are all
	 * offsite". The restore primitives take the NAME of a file they expect to
	 * find in their own backup directory, and that file is never there. Opening
	 * the destructive gate on its own would have produced a restore that was
	 * permitted and still restored nothing.
	 *
	 * NO CREDENTIAL IS SENT, and that is the whole design of this builder. A node
	 * holds a WRITE-ONLY bucket credential on purpose: it may add to backup storage
	 * and may not read from it, because a node that could read backup storage is a
	 * node whose compromise reaches every other node's backups. So this plane
	 * signs ONE object key here, with the credential it already holds, for a
	 * window no longer than the job's own claim budget, and sends the SIGNATURE.
	 * A signature is not a key: it names one object, the object name is inside
	 * it, and it expires. There is deliberately no parameter in the primitive
	 * through which access_key, secret_key or a credentials blob could arrive.
	 *
	 * THE NODE CHECKS WHAT ARRIVES. This plane chooses the bucket, the signature
	 * and the name the file lands under, so the node verifies what it fetches
	 * against its own upload ledger — written by its own backup run, at upload
	 * time, before the bytes were anywhere this plane could reach — and refuses
	 * anything it has no record of making. See BackupLedger; the point of it is
	 * REPLAY, which sealing does not touch: this plane could otherwise serve a
	 * node its own genuine month-old archive under a fresh-looking name.
	 *
	 * PRIMITIVE ONLY, and there is no SSH twin to fall back to. The SSH path
	 * heredoc'd a downloader program with credentials baked into it, which is
	 * the exact capability being deleted; a node that cannot take a primitive
	 * cannot be given this, and says so.
	 *
	 * @param array $params filename, cloud_path (the object key from the
	 *   listing), profile, include_envelope
	 */
	public static function build_download_backup($node, $params = []) {
		if (!self::has_primitive($node, 'download_backup')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot fetch its own backups back. "
				. AgentVocabulary::needs_newer_agent_text($node, ['download_backup']) . ' '
				. 'There is no SSH equivalent — the old one shipped a downloader with the bucket '
				. 'credentials inside it.');
		}
		return self::build_download_backup_primitive($node, $params);
	}

	public static function build_download_backup_primitive($node, $params = []) {
		require_once(PathHelper::getIncludePath('includes/S3Signer.php'));
		require_once(PathHelper::getIncludePath('includes/BackupEnvelope.php'));

		$filename = basename(trim((string)($params['filename'] ?? '')));
		if ($filename === '' || $filename === '.' || $filename === '..') {
			throw new Exception('No backup filename given.');
		}

		$space = self::read_space($node, (int)($params['space_id'] ?? 0));
		$target = $space->target();

		$profile = in_array(($params['profile'] ?? ''), ['site', 'manager'], true)
			? $params['profile'] : 'manager';
		$key = self::node_object_key($node, $space, $params['cloud_path'] ?? '', $profile);

		$creds = $target->get_credentials();
		if (empty($creds)) {
			throw new Exception('The backup target has no stored credentials, so no download can be signed.');
		}

		$expires = self::signed_link_seconds('download_backup');
		$primitive_params = [
			'filename' => $filename,
			// WHOSE shelf, so the node knows which ledger to check the bytes
			// against. This plane's own backups of a node are manager-profile,
			// which is why that is the default here as it is on every other
			// backup primitive. node_object_key() has already checked it agrees
			// with backup storage the object is actually on.
			'profile'  => $profile,
			'url'      => S3Signer::presign_get($creds, $target->get('bkt_bucket'), '/' . ltrim($key, '/'), $expires),
		];

		// The envelope, when it is wanted. Its object key is DERIVED here from
		// the archive's, and its landing name is derived again on the node from
		// the archive it was given — so neither side is naming a .keys.json file
		// the other did not expect. An encrypted archive without its envelope is
		// a restore point nobody can open, which is why this is normally on.
		if (!empty($params['include_envelope'])) {
			$envelope_key = self::sidecar_object_key($key);
			$primitive_params['envelope_url'] = S3Signer::presign_get(
				$creds, $target->get('bkt_bucket'), '/' . ltrim($envelope_key, '/'), $expires);
		}

		return ['primitive' => 'download_backup', 'params' => $primitive_params];
	}

	/**
	 * Put a whole incremental chain back on a node, ready to restore.
	 *
	 * Chains are what this fleet actually produces, so this is the staging the
	 * common restore needs. It replaces the six SSH steps that used to surround
	 * restore_chain.sh — workspace, manifest fetch through a heredoc'd
	 * downloader, envelope open, a PYTHON PROGRAM COMPOSED ON THIS PLANE to work
	 * out which artifacts a run needs, artifact downloads, pre-restore dump.
	 *
	 * The Python program is the part worth naming. It made the chain layout
	 * something two implementations computed, with the authoritative one running
	 * on the machine that did not write the chain. Here this plane signs every
	 * object it can see under the chain's prefix and hands the links over keyed
	 * by bare name; the NODE reads its own manifest and decides which of them it
	 * needs. This plane has no say in that and cannot express one.
	 *
	 * ClassOperate on the node: staging destroys nothing, so it needs no
	 * approval and can run while the operator is still deciding.
	 */
	public static function build_stage_chain($node, $params = []) {
		if (!self::has_primitive($node, 'stage_chain')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot stage a backup chain. "
				. AgentVocabulary::needs_newer_agent_text($node, ['stage_chain']));
		}
		return self::build_stage_chain_primitive($node, $params);
	}

	public static function build_stage_chain_primitive($node, $params = []) {
		$signed = self::sign_chain_links($node, $params, 'stage_chain');
		self::assert_chain_job_fits('stage_chain', $signed['params']);
		return ['primitive' => 'stage_chain', 'params' => $signed['params']];
	}

	/**
	 * Refuse, where the operator is standing, a chain job no agent would take:
	 * more links than a chain word takes, or more bytes. An agent from before
	 * 1.45.0 takes fewer; that is refused at dispatch, where the claim says
	 * what the agent reads (AgentChannelEndpoint::dispatch_refusal).
	 */
	private static function assert_chain_job_fits($word, array $primitive_params) {
		$max      = ManagementJob::CHAIN_LINKS_MAX;
		$ceiling  = ManagementJob::params_ceiling($word);
		$links    = count($primitive_params['artifact_urls'] ?? []);
		$size     = strlen((string)json_encode($primitive_params));
		$name     = (string)($primitive_params['chain_id'] ?? $primitive_params['filename'] ?? '');
		if ($links <= $max && $size <= $ceiling) {
			return;
		}
		$what = ($links > $max)
			? "{$links} objects, over the {$max} links"
			: "{$size} bytes of signed links, over the {$ceiling}-byte limit";
		throw new Exception("{$name} holds {$what} a single job can carry. "
			. (isset($primitive_params['filename']) ? 'Restore it from a shell.' : 'Start a fresh chain, or restore it from a shell.'));
	}

	/**
	 * Prove one of a node's backups recoverable, without restoring it.
	 *
	 * Which backup is named one of two ways, never both: chain_id for a chain,
	 * filename for a standalone backup, by its archive's name.
	 *
	 * A chain gets the same links stage_chain signs — every object under its
	 * prefix, keyed by bare name, the node deciding which it needs; a
	 * standalone backup gets its archive's, its key file's and its index's.
	 *
	 * Level 2 opens and reads every artifact to the end; 3 rehearses a restore
	 * into a scratch tree and a throwaway database on the node. Nothing on the live
	 * site is touched at either level, which is what lets the fleet pass
	 * dispatch a level 2 on a schedule with no approval. Level 3 is only ever
	 * asked for by a person, and there is no schedule that can select it.
	 *
	 * ClassOperate on the node. The result comes back as VERIFY_* lines, read
	 * by JobResultProcessor::process_verify_backup().
	 */
	public static function build_verify_backup($node, $params = []) {
		if (!self::has_primitive($node, 'verify_backup')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot verify a backup. "
				. AgentVocabulary::needs_newer_agent_text($node, ['verify_backup']));
		}
		return self::build_verify_backup_primitive($node, $params);
	}

	public static function build_verify_backup_primitive($node, $params = []) {
		require_once(PathHelper::getIncludePath('includes/BackupVerifier.php'));

		// The level is checked before anything is listed or signed: a request
		// for a level that does not exist should fail where the operator is
		// standing, not after a round of presigning.
		$level = isset($params['level']) && $params['level'] !== '' ? (int)$params['level'] : 0;
		if (!BackupVerifier::is_runnable_level($level)) {
			throw new Exception('Verifying a backup needs a level: 2 to open and read it, or 3 to rehearse a restore.');
		}
		if (trim((string)($params['filename'] ?? '')) !== '') {
			return self::build_verify_archive($node, $params, $level);
		}

		$signed = self::sign_chain_links($node, $params, 'verify_backup');
		$primitive_params = $signed['params'];
		$primitive_params['level'] = $level;
		self::assert_chain_job_fits('verify_backup', $primitive_params);

		// The run's offloaded files (every agent at the floor accepts the links): the
		// run's index is read here (one small GET), a link is signed per epoch
		// envelope it names, and a rehearsal also gets the sample. The node
		// opens the envelopes with its own key and never lists backup storage.
		$index = self::shelf_run_index($signed, $primitive_params['seq'] ?? null);
		if ($index !== null) {
			require_once(PathHelper::getIncludePath('includes/BackupVerifyLauncher.php'));
			$base = dirname($signed['chain_key']) . '/';
			$expires = self::signed_link_seconds('verify_backup');
			$links = BackupVerifyLauncher::object_links($index, $level, self::shelf_object_signer($node, $signed['target'], $base, $expires));
			$primitive_params = array_merge($primitive_params, $links);
			self::assert_chain_job_fits('verify_backup', $primitive_params);
		}
		return ['primitive' => 'verify_backup', 'params' => $primitive_params];
	}

	/**
	 * build_verify_backup() for a standalone backup. The build also names the
	 * space the archive was found in (space_id, beside the params and never
	 * sent to the node): what the job proved is filed under that space
	 * (FleetBackupRetention::verified_chains()), so the job record needs it.
	 */
	private static function build_verify_archive($node, array $params, int $level): array {
		if (trim((string)($params['chain_id'] ?? '')) !== '') {
			throw new Exception('A verify names one backup: a chain or an archive, not both.');
		}
		if (isset($params['seq']) && $params['seq'] !== '') {
			throw new Exception('A standalone backup has no runs to choose from.');
		}
		self::assert_node_verifies_archive($node);
		$signed = self::sign_archive_links($node, $params, 'verify_backup');
		$primitive_params = $signed['params'] + ['level' => $level];

		$index_name = BackupChainListHelper::archive_files($primitive_params['filename'])['index'] ?? '';
		$index = isset($primitive_params['artifact_urls'][$index_name])
			? self::read_shelf_index($signed['target'], $signed['base'] . $index_name) : null;
		if ($index !== null) {
			require_once(PathHelper::getIncludePath('includes/BackupVerifyLauncher.php'));
			$primitive_params = array_merge($primitive_params, BackupVerifyLauncher::object_links($index, $level,
				self::shelf_object_signer($node, $signed['target'], $signed['base'], self::signed_link_seconds('verify_backup'))));
		}
		self::assert_chain_job_fits('verify_backup', $primitive_params);
		return ['primitive' => 'verify_backup', 'params' => $primitive_params, 'space_id' => $signed['space_id']];
	}

	/** Refuse a standalone verify the node's agent, or its site's release, would answer with a refusal of its own. */
	public static function assert_node_verifies_archive($node) {
		$agent = AgentVocabulary::version($node);
		if ($agent === '' || version_compare($agent, self::VERIFY_FILENAME_MIN_AGENT_VERSION, '<')) {
			throw new StandaloneVerifyRefused("Node '{$node->get('mgn_slug')}' runs agent " . ($agent ?: 'of an unknown version')
				. ', which cannot verify a standalone backup. Update its agent to '
				. self::VERIFY_FILENAME_MIN_AGENT_VERSION . ' or newer.');
		}
		$core = trim((string)$node->get('mgn_joinery_version'));
		if ($core === '' || version_compare($core, self::VERIFY_FILENAME_MIN_CORE_VERSION, '<')) {
			throw new StandaloneVerifyRefused("Node '{$node->get('mgn_slug')}' runs release " . ($core === '' ? '(unknown)' : $core)
				. ', which cannot verify a standalone backup. Upgrade it to release '
				. self::VERIFY_FILENAME_MIN_CORE_VERSION . ' or newer.');
		}
	}

	/**
	 * The objects index of the run a verify names, read off the chain's backup storage
	 * listing: objects-NNNN for the run asked for, or the newest run's when
	 * the node is to verify the newest. The newest run is the highest run
	 * number any artifact in backup storage carries, not the highest-numbered
	 * index: a run made before the agent could carry offloaded files wrote
	 * no index, and an older run's index sent for it would be refused on the
	 * node as a request that does not match the run. Null when the run
	 * carries none, or the index could not be read — the node then answers
	 * for the missing links by name, which is the honest answer.
	 */
	private static function shelf_run_index(array $signed, $seq) {
		require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
		$names = [];
		foreach (array_keys($signed['params']['artifact_urls']) as $name) {
			if (preg_match('/^objects-(\d{4})\./', (string)$name, $m)) {
				$names[(int)$m[1]] = (string)$name;
			}
		}
		if (!$names) { return null; }
		$name = $names[($seq !== null) ? (int)$seq : self::shelf_newest_run($signed['params']['artifact_urls'])] ?? null;
		if ($name === null) { return null; }
		return self::read_shelf_index($signed['target'], $signed['chain_key'] . '/' . $name);
	}

	/** One objects index read from backup storage, or null when it could not be (logged). */
	private static function read_shelf_index($target, string $key) {
		$name = basename($key);
		try {
			if (self::$shelf_listing_for_tests !== null) {
				$body = self::$shelf_bodies_for_tests[$key] ?? null;
				if ($body === null) { return null; }
				return is_array($body) ? $body : BackupObjects::decode_index((string)$body, $name);
			}
			$resp = S3Signer::get($target->get_credentials(), $target->get('bkt_bucket'), '/' . ltrim($key, '/'));
			if ((int)($resp['status'] ?? 0) !== 200) { return null; }
			return BackupObjects::decode_index((string)($resp['body'] ?? ''), $name);
		} catch (Throwable $e) {
			error_log('JobCommandBuilder: could not read ' . $key . ' for the verify request: ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * The newest run in a chain's backup storage: the highest run number any artifact
	 * carries, whatever kind it is. Null when nothing there is a run artifact.
	 */
	private static function shelf_newest_run(array $artifact_urls) {
		$newest = null;
		foreach (array_keys($artifact_urls) as $name) {
			if (preg_match('/^(' . implode('|', BackupChain::KINDS) . ')-(\d{4})\./', (string)$name, $m)) {
				$newest = max((int)$newest, (int)$m[2]);
			}
		}
		return $newest;
	}

	/**
	 * The signer a verify or an offloaded-files restore links its objects
	 * with: fn(name under the profile's base, objects/...) => signed GET.
	 *
	 * An epoch's envelope is signed as the CURRENT one its folder holds, the
	 * one a backup run is linked (FleetBackupRetention::object_store()),
	 * whatever the run's index names: the one re-sealed to the node's recovery
	 * key on record, else the newest written. Every envelope of an epoch wraps
	 * the same data key, and an index written before a key was replaced cannot
	 * know which of them today's keys open. One short listing per epoch, of
	 * that folder's envelopes only. A listing that fails, or that a storage
	 * space did not answer, is logged: the index's own name is signed then,
	 * and it may be one the node can no longer open.
	 */
	private static function shelf_object_signer($node, $target, $base, $expires) {
		$current = [];
		$fpr = (string)$node->get('mgn_backup_recovery_fpr');
		return function ($relname) use ($target, $base, $expires, $fpr, &$current) {
			$relname = (string)$relname;
			$at = (strpos($relname, BackupObjects::DIR . '/') === 0)
				? BackupObjects::location_of(substr($relname, strlen(BackupObjects::DIR) + 1)) : null;
			if ($at !== null && $at['envelope']) {
				$epoch = (string)$at['epoch'];
				if (!array_key_exists($epoch, $current)) {
					$current[$epoch] = self::shelf_current_envelope($target, $base, $epoch, $fpr);
				}
				if ($current[$epoch] !== '') {
					return self::sign_shelf_key($target, $current[$epoch], $expires);
				}
			}
			return self::sign_shelf_key($target, $base . $relname, $expires);
		};
	}

	/** The key of the current envelope backup storage holds for one epoch, or '' when it shows none. */
	private static function shelf_current_envelope($target, $base, $epoch, $recovery_fpr) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetBackupRetention.php'));
		try {
			if (self::$shelf_listing_for_tests !== null) {
				$listing = self::$shelf_listing_for_tests;
			} else {
				$creds = $target->get_credentials();
				$listing = S3Signer::list($creds, $target->get('bkt_bucket'), $base . BackupObjects::envelope_relname($epoch, 'envelope'));
				if (is_object($creds) && method_exists($creds, 'listing_complete') && !$creds->listing_complete()) {
					error_log('JobCommandBuilder: a storage space did not answer the listing of ' . $epoch
						. '\'s envelopes under ' . $base . '; the one linked may not be its current one.');
				}
			}
		} catch (Throwable $e) {
			error_log('JobCommandBuilder: could not list the envelopes of ' . $epoch . ' under ' . $base
				. ', so the one the run\'s index names is linked: ' . $e->getMessage());
			return '';
		}
		$store = FleetBackupRetention::object_store(is_array($listing) ? $listing : [], $base, $recovery_fpr);
		return (string)($store['envelopes'][$epoch] ?? '');
	}

	/** One signed GET for a key in a node's backup storage — or the test stand-in while a fixture listing is set. */
	private static function sign_shelf_key($target, $key, $expires) {
		return (self::$shelf_listing_for_tests !== null)
			? 'https://shelf.invalid/' . ltrim($key, '/') . '?X-Amz-Expires=' . $expires . '&X-Amz-Signature=test'
			: S3Signer::presign_get($target->get_credentials(), $target->get('bkt_bucket'), '/' . ltrim($key, '/'), $expires);
	}

	/**
	 * Bring a run's offloaded files home from the node's backup storage, one page at a
	 * time (specs/implemented/backup_offloaded_files.md § Restore).
	 *
	 * The node never lists backup storage and never holds a read credential: it
	 * gets the run's index by signed link and, on a page job, a signed link
	 * per object with the envelope of each epoch those objects are sealed
	 * under, and opens the envelopes with its own key. A job with no object
	 * links is a SURVEY — it carries every epoch's envelope, and the node
	 * answers with the names it would bring home, the ones it has no key for
	 * last — and FleetObjectRestore drives the pages from that answer, one job per
	 * page, each issued when the one before it reports.
	 *
	 * ClassOperate on the node: nothing is overwritten and nothing in any
	 * bucket is deleted, so no page needs an approval.
	 *
	 * $params:
	 *   chain_id  - required
	 *   profile   - site | manager; default manager
	 *   seq       - the run; default the newest in backup storage
	 *   mode      - missing (default) | all
	 *   names     - the objects to bring home, in order; absent for a survey.
	 *               As many as fit the job's byte ceiling are taken from the
	 *               front; 'count' in the return says how many.
	 *
	 * @return array ['primitive' => 'restore_objects', 'params' => …, 'count' => n taken from names]
	 */
	public static function build_restore_objects($node, $params = []) {
		if (!self::has_primitive($node, 'restore_objects')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot bring offloaded files home from its backup storage. "
				. AgentVocabulary::needs_newer_agent_text($node, ['restore_objects']));
		}
		return self::build_restore_objects_primitive($node, $params);
	}

	public static function build_restore_objects_primitive($node, $params = []) {
		require_once(PathHelper::getIncludePath('includes/BackupObjectRestore.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetObjectRestore.php'));

		$mode = (string)($params['mode'] ?? BackupObjectRestore::MODE_MISSING);
		if (!BackupObjectRestore::is_mode($mode)) {
			throw new Exception('Bringing offloaded files home needs a mode: missing (only what the file store cannot serve) or all.');
		}

		// The same listing and links a Prepare signs; the index is one of them.
		$signed = self::sign_chain_links($node, $params, 'restore_objects');
		$urls   = $signed['params']['artifact_urls'];
		$seq    = isset($signed['params']['seq']) ? (int)$signed['params']['seq'] : self::shelf_newest_run($urls);
		if ($seq === null) {
			throw new Exception("Nothing under {$signed['params']['chain_id']} in backup storage is a run.");
		}
		$index_name = BackupChain::artifact_name('objects', $seq);
		if (!isset($urls[$index_name])) {
			throw new Exception("Run {$seq} of {$signed['params']['chain_id']} carries no offloaded-files index in backup storage, "
				. 'so there is nothing to bring home from it.');
		}

		$primitive_params = [
			'chain_id'  => $signed['params']['chain_id'],
			'profile'   => $signed['params']['profile'],
			'seq'       => $seq,
			'mode'      => $mode,
			'index_url' => $urls[$index_name],
		];
		$count = 0;

		$names = array_values(array_map('strval', (array)($params['names'] ?? [])));
		$index = self::shelf_run_index($signed, $seq);
		$sign  = self::shelf_object_signer($node, $signed['target'], dirname($signed['chain_key']) . '/', self::signed_link_seconds('restore_objects'));
		if ($names) {
			if ($index === null) {
				throw new Exception("The offloaded-files index of run {$seq} of {$signed['params']['chain_id']} could not be read "
					. 'from backup storage, so no page of links can be signed from it.');
			}
			$page = FleetObjectRestore::page($index, $names, $primitive_params, $sign);
			$primitive_params = $page['params'];
			$count = (int)$page['count'];
		} elseif ($index !== null) {
			$primitive_params = FleetObjectRestore::survey_envelopes($index, $primitive_params, $sign);
		}
		return ['primitive' => 'restore_objects', 'params' => $primitive_params, 'count' => $count];
	}

	/**
	 * Sign every object under one chain in a node's backup storage, keyed by bare name.
	 *
	 * This is the whole of what the plane contributes to staging and to
	 * verifying: it signs what is THERE, and the node picks from what its own
	 * manifest names. A name in the manifest with no link here is a missing
	 * object, and the node says so by name. The plane has no say in the chain's
	 * layout and cannot express one — which is why the two primitives share
	 * this body rather than each computing a link set of its own.
	 *
	 * The links expire with the claim budget of the primitive that carries
	 * them ($operation), so a link never outlives its job.
	 *
	 * @return array ['params' => [chain_id, profile, manifest_url, artifact_urls, seq?],
	 *                'chain_key' => the chain's key in backup storage, 'target' => the BackupTarget]
	 */
	/**
	 * A shelf listing to use in place of the bucket's, for tests of the two
	 * builders that sign links. Null in production. While set, links are
	 * minted as https://shelf.invalid/… rather than presigned, so a test needs
	 * no bucket credential and no network.
	 */
	private static $shelf_listing_for_tests = null;

	/** Tests only: key => decoded objects index (or gzipped bytes) the fixture shelf answers a read with. */
	private static $shelf_bodies_for_tests = [];

	public static function set_shelf_listing_for_tests(?array $listing, array $bodies = []) {
		self::$shelf_listing_for_tests = $listing;
		self::$shelf_bodies_for_tests  = $bodies;
	}

	/**
	 * Signed links for a standalone backup: its archive, its key file, and its
	 * offloaded-files index when there is one. The owner, the space and the
	 * expiry follow sign_chain_links().
	 *
	 * The listing is of names backup storage holds, not of names this
	 * management node chose, and another archive may begin the same: a link is
	 * signed only for a key that equals one of its own. Only an encrypted
	 * archive is taken, and only with its key file: nobody can open one without.
	 *
	 * @return array ['params' => [filename, profile, artifact_urls], 'base' => the profile folder's key, ending in '/',
	 *                'space_id' => the space it is in, 'target' => the BackupTarget]
	 */
	private static function sign_archive_links($node, array $params, $operation) {
		$archive = trim((string)($params['filename'] ?? ''));
		if (!BackupChainListHelper::is_archive_name($archive) || !BackupNaming::is_encrypted($archive)) {
			throw new Exception('Verifying a standalone backup needs the name of an encrypted archive '
				. '(for example mysite-20260807_231507.tar.gz.enc).');
		}
		$owner = ManagedNode::backup_node_of($node);
		$profile = BackupProfile::normalize(trim((string)($params['profile'] ?? '')) ?: BackupProfile::MANAGER);
		$space_id = (int)($params['space_id'] ?? 0);
		$spaces = $space_id > 0 ? [self::read_space($owner, $space_id)]
			: StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$owner->key);
		if (!$spaces) {
			throw new Exception("Node '{$owner->get('mgn_slug')}' has no backup storage to read from.");
		}

		$files = BackupChainListHelper::archive_files($archive);
		foreach ($spaces as $space) {
			$target = $space->target();
			if (!$target) {
				continue;
			}
			$creds = $target->get_credentials();
			if (empty($creds)) {
				throw new Exception('The backup target "' . $target->get('bkt_name') . '" has no stored credentials, so no download can be signed.');
			}
			$base = $space->base() . BackupProfile::path_segment($profile) . '/';
			$listing = (self::$shelf_listing_for_tests !== null)
				? self::$shelf_listing_for_tests
				: S3Signer::list($creds, $target->get('bkt_bucket'), $base . BackupChainListHelper::archive_stem($archive) . '.');
			$there = [];
			foreach ((array)$listing as $object) {
				$there[(string)($object['key'] ?? $object['Key'] ?? '')] = true;
			}
			if (!isset($there[$base . $files['archive']])) {
				continue;
			}
			if (!isset($there[$base . $files['key']])) {
				throw new Exception("The backup {$archive} has no key file in backup storage, so nobody can open it.");
			}
			$expires = self::signed_link_seconds($operation);
			$urls = [];
			foreach ($files as $name) {
				if (isset($there[$base . $name])) {
					$urls[$name] = self::sign_shelf_key($target, $base . $name, $expires);
				}
			}
			return [
				'params'   => ['filename' => $archive, 'profile' => BackupProfile::path_segment($profile), 'artifact_urls' => $urls],
				'base'     => $base,
				'space_id' => (int)$space->key,
				'target'   => $target,
			];
		}
		throw new Exception("{$archive} is not in this node's backup storage, so there is nothing to verify.");
	}

	private static function sign_chain_links($node, array $params, $operation) {
		require_once(PathHelper::getIncludePath('includes/S3Signer.php'));
		require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/BackupChainListHelper.php'));

		$chain_id = trim((string)($params['chain_id'] ?? ''));
		if ($chain_id === '' || strlen($chain_id) > 64 || !preg_match('/^chain-[0-9_]+$/', $chain_id)) {
			throw new Exception('Staging a chain needs the chain id (for example chain-20260807_231507).');
		}

		// A dormant copy's chain is its source's: in the source's spaces. Every
		// other row is its own backup node.
		$owner = ManagedNode::backup_node_of($node);
		// normalize('') means the SITE profile, a different backup storage — so an unset
		// parameter defaults to manager rather than falling through to it, the
		// same rule the restore builders follow.
		$profile = BackupProfile::normalize(trim((string)($params['profile'] ?? '')) ?: BackupProfile::MANAGER);

		// The space named, or else the one that holds the chain: the active
		// space first, then any the node was moved away from. A chain is in
		// exactly one space; its id is when it started.
		$space_id = (int)($params['space_id'] ?? 0);
		$spaces = $space_id > 0 ? [self::read_space($owner, $space_id)]
			: StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$owner->key);
		if (!$spaces) {
			throw new Exception("Node '{$owner->get('mgn_slug')}' has no backup storage to read from.");
		}
		$listing = [];
		$chain_key = '';
		foreach ($spaces as $space) {
			$target = $space->target();
			if (!$target) {
				continue;
			}
			$creds = $target->get_credentials();
			if (empty($creds)) {
				throw new Exception('The backup target "' . $target->get('bkt_name') . '" has no stored credentials, so no download can be signed.');
			}
			$chain_key = BackupChainListHelper::chain_path($space, $profile, $chain_id);
			$listing = (self::$shelf_listing_for_tests !== null)
				? self::$shelf_listing_for_tests
				: S3Signer::list($creds, $target->get('bkt_bucket'), $chain_key . '/');
			if (!empty($listing) && is_array($listing)) {
				break;
			}
		}
		if (empty($listing) || !is_array($listing)) {
			throw new Exception("Nothing is stored under {$chain_id} in this node's backup storage, so there is "
				. 'nothing to stage.');
		}

		$expires  = self::signed_link_seconds($operation);
		$names = [];
		foreach ($listing as $object) {
			$key  = (string)($object['key'] ?? $object['Key'] ?? '');
			if ($key === '' || strpos($key, $chain_key . '/') !== 0) {
				continue;
			}
			// Directly under the chain, not nested. A stray object further down
			// would take a bare name here and could shadow the link of the real
			// artifact of that name; the manifest never names anything nested.
			$name = substr($key, strlen($chain_key) + 1);
			if ($name !== '' && strpos($name, '/') === false) {
				$names[$name] = $key;
			}
		}
		// The newest manifest names every run before it, so it is the one sent,
		// whatever run is asked for; the node lands it as manifest.json. The
		// other manifests of a version-3 chain travel nowhere.
		$manifest_name = ShelfObject::preferredManifestName((int)$space->key, $chain_key . '/', array_keys($names));
		// But a copy that holds the vouch for one run is sent that run's own
		// manifest, the bytes it holds the hash of, and stages as at that run.
		// The newest names the runs its source has made since, which nobody has
		// vouched for to the copy; the switch's final copy brings those, vouched
		// then (B20). A chain older than per-run manifests keeps only the one.
		if (isset($params['vouched_seq']) && $params['vouched_seq'] !== '') {
			$vouched_seq = (int)$params['vouched_seq'];
			if ($vouched_seq < 0 || $vouched_seq > 100000) {
				throw new Exception('A chain run number must be between 0 and 100000.');
			}
			if (isset($names[BackupChain::manifest_name($vouched_seq)])) {
				$manifest_name = BackupChain::manifest_name($vouched_seq);
			}
			$params['seq'] = $vouched_seq;
		}
		$manifest_url = '';
		$artifact_urls = [];
		foreach ($names as $name => $key) {
			if (BackupChain::is_manifest_name($name) && $name !== $manifest_name) {
				continue;
			}
			$url  = (self::$shelf_listing_for_tests !== null)
				? 'https://shelf.invalid/' . ltrim($key, '/') . '?X-Amz-Expires=' . $expires . '&X-Amz-Signature=test'
				: S3Signer::presign_get($creds, $target->get('bkt_bucket'), '/' . ltrim($key, '/'), $expires);
			if ($name === $manifest_name) {
				$manifest_url = $url;
				continue;
			}
			// Bare names only, and the node bounds them again. A key with
			// anything else in it is not something this chain's manifest can
			// name, so signing it would only widen what travels.
			if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
				$artifact_urls[$name] = $url;
			}
		}

		if ($manifest_url === '') {
			throw new Exception("The chain {$chain_id} has no manifest in backup storage, so its artifacts "
				. 'cannot be identified. A chain without its manifest is not a restore point.');
		}
		if (!$artifact_urls) {
			throw new Exception("The chain {$chain_id} has a manifest but no artifacts in backup storage.");
		}

		$primitive_params = [
			'chain_id'      => $chain_id,
			'profile'       => BackupProfile::path_segment($profile),
			'manifest_url'  => $manifest_url,
			'artifact_urls' => $artifact_urls,
		];
		if (isset($params['seq']) && $params['seq'] !== '') {
			$seq = (int)$params['seq'];
			if ($seq < 0 || $seq > 100000) {
				throw new Exception('A chain run number must be between 0 and 100000.');
			}
			$primitive_params['seq'] = $seq;
		}

		// Whether the links fit the job is the sending builder's question
		// (assert_chain_job_fits): restore_objects signs the same set to find
		// one index in it and sends none of them.
		return ['params' => $primitive_params, 'chain_key' => $chain_key, 'target' => $target, 'space' => $space];
	}

	/**
	 * Stop a restore that would be composed for a transport nothing runs.
	 *
	 * Every restore travels as a primitive to the node's own agent, where the
	 * node's own operator approves it. A node that cannot take one has no
	 * remaining route: there is no step executor left that could reach a node
	 * at all. This turns that into an answer an operator can act on — upgrade
	 * the agent, or pair the node — rather than a job nothing would ever claim.
	 */
	private static function refuse_dead_restore_transport($node, $operation) {
		$slug = $node->get('mgn_slug');
		if (!self::has_agent_channel($node)) {
			throw new Exception(
				"Node '{$slug}' has no paired agent, so there is no way to restore it in place. "
				. 'Restores travel to the node\'s own agent and are approved on the node itself; '
				. 'the SSH route was removed. Pair the node, or rebuild it from a backup.');
		}
		throw new Exception(
			"Node '{$slug}' cannot ask its own operator to approve a restore. "
			. AgentVocabulary::needs_newer_agent_text($node, [$operation])
			. ' There is no SSH route left to fall back to.');
	}

	/**
	 * How long a signed download link stays valid: exactly the claim budget of
	 * the job that carries it.
	 *
	 * "Expiring with the job" rather than a round number chosen for comfort. A
	 * link that outlives its job is a standing read on someone else's backup
	 * sitting in a job row; a link shorter than the transfer it authorizes is a
	 * download that dies half way through a multi-gigabyte archive.
	 */
	private static function signed_link_seconds($primitive) {
		return (int)(ManagementJob::PRIMITIVE_CLAIM_BUDGETS[$primitive] ?? ManagementJob::CLAIM_TIMEOUT_SECONDS);
	}

	/**
	 * The object key a download may name, checked to be one of THIS node's.
	 *
	 * The caller passes the key it read out of backup storage listing, which is the
	 * honest source — this plane should not be recomputing an object layout the
	 * node's own backup engine already decided. What it must not do is sign a
	 * key belonging to a different node: every node's archives live in one
	 * bucket under its own slug, so an unchecked key here would let one node be
	 * handed another's backup and, with a matching ledger entry absent, at least
	 * waste a transfer — and at worst, on a slug typo, restore the wrong site.
	 */
	private static function node_object_key($node, StorageSpace $space, $cloud_path, $profile = null) {
		$key = ltrim(trim((string)$cloud_path), '/');
		if ($key === '') {
			throw new Exception('No cloud object was named for this download.');
		}
		if (strpos($key, '..') !== false) {
			throw new Exception('That is not a usable object key.');
		}
		$slug = trim((string)$node->get('mgn_slug'));
		$node_prefix = $space->base();
		if (!$space->holds_key($key)) {
			throw new Exception("That backup is not in node '{$slug}' backup storage, so it will not be sent there.");
		}

		// The profile has to agree with backup storage the object is actually on.
		//
		// The two are chosen independently — one from the caller's parameter,
		// one from the object key it read out of a listing — and nothing made
		// them agree. A disagreement is not exploitable (the node lands the file
		// in the named profile's directory and checks it against that profile's
		// ledger, where the name will not be found, so it refuses) but it is a
		// job that was always going to fail, dispatched, and a refusal for a
		// reason that has nothing to do with what went wrong. Two values that
		// look like they should agree, and did not have to, is how a real
		// mismatch hides.
		$rest = substr($key, strlen($node_prefix));
		$segment = strtok($rest, '/');
		if ($profile !== null && in_array($segment, array('site', 'manager'), true) && $segment !== $profile) {
			throw new Exception("That backup is in the '{$segment}' backup storage but the restore names the "
				. "'{$profile}' one. The node would look for it in the wrong directory and refuse.");
		}
		return $key;
	}

	/** The envelope's object key beside an archive's. Derived, never supplied. */
	private static function sidecar_object_key($key) {
		$dir = trim((string)dirname($key), '.');
		$name = BackupEnvelope::sidecar_name(basename($key));
		return ($dir === '' || $dir === '/') ? $name : rtrim($dir, '/') . '/' . $name;
	}

	/**
	 * The placeholder a backup or re-upload job carries in its credential
	 * slot: the space and the kind of broker run to open in it when the node's
	 * agent claims the job (AgentChannelEndpoint). No node is handed a bucket
	 * key (specs/storage_targets.md R4): the token that replaces this reaches
	 * one run in one space, writes only, and expires with the job.
	 */
	private static function broker_slot(StorageSpace $space, string $kind) {
		return '__SM_BROKER_' . (int)$space->key . '_' . ($kind === 'upload' ? 'upload' : 'backup') . '__';
	}

	/** Refuse a node whose core cannot write to a space that locks what it holds. */
	private static function assert_node_takes_lock($node, StorageSpace $space, string $what) {
		$target = $space->target();
		if (!$target || $target->lock_days() <= 0) {
			return;
		}
		$core = trim((string)$node->get('mgn_joinery_version'));
		if ($core !== '' && version_compare($core, self::LOCK_MIN_CORE_VERSION, '>=')) {
			return;
		}
		throw new Exception("Node '{$node->get('mgn_slug')}' runs release " . ($core === '' ? '(unknown)' : $core)
			. ", which cannot {$what} to " . $target->get('bkt_name') . ': that target locks every backup, and this release '
			. 'does not send the lock. Upgrade it to release ' . self::LOCK_MIN_CORE_VERSION . ' or later.');
	}

	/** Refuse a node whose core predates the broker, naming the upgrade. */
	private static function assert_node_takes_broker($node, string $what) {
		$core = trim((string)$node->get('mgn_joinery_version'));
		if ($core !== '' && version_compare($core, self::BROKER_MIN_CORE_VERSION, '>=')) {
			return;
		}
		throw new Exception("Node '{$node->get('mgn_slug')}' runs release " . ($core === '' ? '(unknown)' : $core)
			. ", which cannot {$what} through this management node's backup broker. Upgrade it to release "
			. self::BROKER_MIN_CORE_VERSION . ' or later; until then it keeps its backups on its own disk.');
	}

	/**
	 * List backup files on a node. Local only — cloud listings are done
	 * web-server-side via S3Signer::list() when the Backups tab renders.
	 * Routes primitive first, then the management API.
	 */
	public static function build_list_backups($node) {
		$why = self::no_backup_word($node, 'list_backups');
		if ($why !== '') {
			throw new Exception($why);
		}
		return self::build_list_backups_primitive($node);
	}

	/**
	 * Why this server's own backup files cannot be listed ('list_backups') or
	 * deleted ('delete_backup'), in words an admin reads on the Backups tab;
	 * '' where they can. Every agent at the floor carries both words, so one at
	 * or above it that has reported its words and lacks these runs on a machine
	 * where they do not apply (one with no site of its own).
	 */
	public static function no_backup_word($node, string $operation): string {
		if (self::has_primitive($node, $operation)) {
			return '';
		}
		if (!self::has_agent_channel($node)) {
			$why = 'This server has no agent connected';
		} elseif (AgentVocabulary::has_not_said($node)) {
			$why = 'The agent on this server has not said yet what it can do (it does at its next check-in)';
		} elseif (AgentVocabulary::below_floor($node)) {
			$why = 'The agent on this server is too old for it';
		} else {
			$why = 'The agent on this server does not offer it';
		}
		return $why . ', so its own backups cannot be ' . ($operation === 'delete_backup' ? 'deleted' : 'listed') . '.';
	}

	/**
	 * Primitive path: a NAME the node looks up in its own vocabulary. The node
	 * reads its backup directory — the directory and the recognised suffixes are
	 * compiled into the agent, so this plane cannot ask it to enumerate anything
	 * else, which the SSH path's shell glob could be steered into doing.
	 *
	 * Returns the same files[] shape the management API produces, so
	 * JobResultProcessor::process_list_backups reads either without knowing
	 * which transport ran.
	 */
	public static function build_list_backups_primitive($node) {
		return ['primitive' => 'list_backups', 'params' => []];
	}

	/**
	 * The site name remove_account.sh operates on: the Docker container name for a
	 * containerized node, or the project directory name (the parent of the web root)
	 * for a bare-metal node. Both map to /var/www/html/<site>, the container, the
	 * ${site}_<name> volumes (its own fifteen, never a prefix match), the ${site}.conf vhost, and the ${site} database — the
	 * naming convention install.sh established. Derived from node fields; the
	 * container name is one an operator can edit, so build_decommission_node also
	 * refuses a container that another live site row on the same host names.
	 */
	public static function decommission_site_name($node) {
		$container = trim((string)$node->get('mgn_container_name'));
		if ($container !== '') {
			$site = $container;
		} else {
			$web_root = rtrim((string)$node->get('mgn_web_root'), '/');
			$site = $web_root !== '' ? basename(dirname($web_root)) : '';
		}
		if ($site === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $site)) {
			throw new Exception(
				"Cannot decommission node '{$node->get('mgn_slug')}': could not derive a safe site "
				. "name from its container name or web root."
			);
		}
		return $site;
	}

	/**
	 * The HOST node a container victim's decommission is addressed to.
	 *
	 * The routing chain is the placement record: victim → mgn_mgh_managed_host_id →
	 * host row → mgh_mgn_managed_node_id → the host's own paired ManagedNode.
	 * Every missing link refuses naming its fix — the operator's next step is
	 * in the message, not in a runbook.
	 */
	public static function decommission_host_node_for($node) {
		$host_id = (int)$node->get('mgn_mgh_managed_host_id');
		if (!$host_id) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' has no placement record (mgn_mgh_managed_host_id), so this plane "
				. "cannot say which host to address. Assign the node to its host first."
			);
		}
		$host = new ManagedHost($host_id, TRUE);
		if (!$host->key || $host->get('mgh_delete_time')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' names a host record that no longer exists."
			);
		}
		$host_node = $host->host_node();
		if (!$host_node) {
			throw new Exception(
				"The host '{$host->get('mgh_name')}' has no agent node of its own yet. Pair the host's "
				. "agent (siteless install, then join) and link its node on the host's edit page."
			);
		}
		return $host_node;
	}

	/**
	 * Permanently remove a container site from its shared host, with the site's
	 * own consent.
	 *
	 * Routed as ONE destructive primitive (decommission_site) to the HOST's
	 * own paired agent — the victim's agent lives inside the container being
	 * destroyed and cannot outlive the work. The host runs the bundled,
	 * self-verifying remove_account.sh; before anything is touched, the victim
	 * approves its own removal on its own admin with its own recovery key
	 * (ApprovalChallengePanel, decommission scope). This plane is not in the approval path —
	 * the primitive declares no parameter an answer could travel through.
	 *
	 * Refusals, each naming the operator's next step:
	 * - a relay: torn down through the relay flow, unchanged;
	 * - a bare-metal node: a whole machine is decommissioned at the PROVIDER
	 *   (delete the instance, then delete the node record) — the settled
	 *   answer, stated where the operator acts;
	 * - an unpaired host: pair the host's agent;
	 * - a victim below the release that carries the approval panel: upgrade it
	 *   first, or it cannot render the consent it would be asked for;
	 * - a victim with pending or running jobs: finish or cancel them first.
	 *
	 * THE OLD MACHINE OF A SWITCH-OVER (state retired) takes
	 * decommission_moved_site instead (site_copy.md WP14). Its domain points at
	 * the new server, so its own Backups page, where the approval is answered,
	 * cannot be reached. The HOST proves the domain left — a one-time token in
	 * the container that no name in the host's vhost brings back — and that
	 * proof stands in for the approval. This plane only chooses the word; it
	 * cannot make the proof pass. The victim needs the routing-probe route
	 * (ProvisionPendingSsl::PROBE_MIN_CORE_VERSION) rather than the panel.
	 * The host's proof passes for any other server answering, so this plane
	 * also requires its own fresh proof that the domain reaches the site's
	 * NEW server (MovedSiteCheck::new_server_refusal).
	 */
	public static function build_decommission_node($node, $params = []) {
		if ($node->get('mgn_is_relay')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is a relay. Decommission relays through the relay "
				. "teardown flow (remove its tenants first), not site removal."
			);
		}
		if (!trim((string)$node->get('mgn_container_name'))) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is not a container site. A dedicated machine is "
				. "decommissioned at its provider: delete the instance there, then delete this node "
				. "record from the dashboard."
			);
		}

		$site = self::decommission_site_name($node);
		// The host's own name rule (remove_account.sh, inside the agent's wire
		// pattern), applied at build time so a legacy container name the host
		// would refuse fails here, with the reason.
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $site)) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' derives the site name '{$site}', which is not in the "
				. "shape the host agent accepts (lowercase letters, digits, _ and -, starting with a "
				. "letter or digit, at most 50)."
			);
		}

		// The container name is editable on a row. A retired row whose name was
		// changed (or mistyped) to a live site's container would otherwise reach
		// it: the host's moved proof passes for any container whose domain
		// answers elsewhere, such as a copy still waiting for its switch-over.
		$db = DbConnector::get_instance()->get_db_link();
		$cq = $db->prepare(
			"SELECT mgn_name FROM mgn_managed_nodes
			 WHERE (mgn_mgh_managed_host_id = ? OR mgn_mgh_managed_host_id IS NULL)
			   AND LOWER(TRIM(mgn_container_name)) = ?
			   AND mgn_managed_node_id <> ? AND mgn_delete_time IS NULL
			 ORDER BY mgn_managed_node_id LIMIT 1");
		$cq->execute([(int)$node->get('mgn_mgh_managed_host_id'), $site, (int)$node->key]);
		$claimant = $cq->fetchColumn();
		if ($claimant !== false) {
			throw new Exception(
				"The container '{$site}' on this host belongs to the live site '{$claimant}', not only to "
				. "'{$node->get('mgn_name')}'. Correct the container name on whichever row is wrong before "
				. "removing anything."
			);
		}

		$host_node = self::decommission_host_node_for($node);
		$moved = self::decommission_is_moved($node);
		$held = !$moved && self::decommission_is_held($node);
		$word = $moved ? 'decommission_moved_site' : ($held ? 'decommission_held_site' : 'decommission_site');
		if (!self::has_primitive($host_node, $word)) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot remove "
				. ($moved ? "the old machine of a switch-over. " : ($held ? "a site held after its hosting ended. " : "a site. "))
				. AgentVocabulary::needs_newer_agent_text($host_node, [$word])
			);
		}

		$core = trim((string)$node->get('mgn_joinery_version'));
		if ($held) {
			// Stopped, so it renders no approval and runs no code: the host's
			// own hold is the gate, whatever release the site was on.
		} elseif ($moved) {
			$hv = AgentVocabulary::version($host_node);
			if ($hv === '' || version_compare($hv, self::MOVED_SITE_HELD_MIN_AGENT_VERSION, '<')) {
				throw new Exception(
					"The host agent '{$host_node->get('mgn_slug')}' runs agent " . ($hv ?: 'of an unknown version')
					. ", which cannot prove that a switch-over's old container, held stopped, has left its host. Update its agent to "
					. self::MOVED_SITE_HELD_MIN_AGENT_VERSION . " or newer."
				);
			}
			// The host's proof asks the container for a token through the
			// site's own routing-probe view.
			if ($core === '' || version_compare($core, ProvisionPendingSsl::PROBE_MIN_CORE_VERSION, '<')) {
				throw new Exception(
					"Node '{$node->get('mgn_slug')}' runs core " . ($core === '' ? '(unknown)' : $core)
					. ", which has no routing-probe page, so its host cannot prove the domain left it."
				);
			}
			// The host proves only that the domain left the container. That it
			// reaches the site's new server is this management node's own
			// fresh probe, which can refuse a removal but never allow one the
			// host's proof refuses.
			$why_not = MovedSiteCheck::new_server_refusal($node);
			if ($why_not !== null) {
				throw new Exception($why_not);
			}
		} elseif ($core === '' || version_compare($core, self::DECOMMISSION_PANEL_MIN_CORE_VERSION, '<')) {
			// The victim renders its own consent, so the release carrying the
			// approval panel must be ON the victim before the host can stage one.
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' runs core " . ($core === '' ? '(unknown)' : $core)
				. ", which cannot render the removal approval. Upgrade it to "
				. self::DECOMMISSION_PANEL_MIN_CORE_VERSION . " or later first — the site must be able "
				. "to consent to its own removal."
			);
		}

		// A victim mid-work is not demolished. Finish or cancel its jobs first,
		// so nothing dies strangely when the container goes.
		$open = self::open_job_count($node);
		if ($open > 0) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' has {$open} pending or running job"
				. ($open === 1 ? '' : 's') . ". Finish or cancel them before removing the site."
			);
		}

		// An in-flight decommission is filed against the HOST, so the victim's
		// own queue cannot see it — a second dispatch would otherwise pass
		// every refusal above and run two teardowns. One removal per host at a
		// time.
		$hq = $db->prepare(
			"SELECT COUNT(*) FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'decommission_node'
			   AND mjb_status IN ('pending', 'running')");
		$hq->execute([(int)$host_node->key]);
		if ((int)$hq->fetchColumn() > 0) {
			throw new Exception(
				"The host '{$host_node->get('mgn_slug')}' already has a site removal pending or running. "
				. "Wait for it to finish before dispatching another."
			);
		}

		if ($moved) {
			return self::build_decommission_moved_site_primitive($host_node, ['site' => $site]);
		}
		return $held
			? self::build_decommission_held_site_primitive($host_node, ['site' => $site])
			: self::build_decommission_site_primitive($host_node, ['site' => $site]);
	}

	/**
	 * Whether a removal takes the host's hold instead of the site's approval:
	 * a sold Starter site held after its hosting ended unpaid, whose backups
	 * were pruned (htr_remove_ready_time, hosting_paid_launch B1). The host
	 * refuses unless it has itself held the container stopped for 55 days.
	 */
	public static function decommission_is_held($node) {
		return self::held_removal_trial($node) !== null;
	}

	/** Days a host holds a site stopped before it removes it (the agent's HeldSiteMinAge). */
	const HELD_SITE_MIN_DAYS = 55;

	/**
	 * The day a held site's host accepts its removal: its hold, which began at
	 * the shutdown, HELD_SITE_MIN_DAYS old (UTC, Y-m-d). A row with no shutdown
	 * time counts from today, which is late, never early.
	 */
	public static function held_removal_accepted_date($trial) {
		$shut = trim((string)$trial->get('htr_shutdown_time'));
		$from = $shut === '' ? time() : strtotime($shut . ' UTC');
		return gmdate('Y-m-d', $from + self::HELD_SITE_MIN_DAYS * 86400 + 86399);
	}

	/** The hosted trial that marks a container site ready to remove, or null. */
	public static function held_removal_trial($node) {
		if (!$node || !$node->key || !trim((string)$node->get('mgn_container_name')) || !class_exists('CustomerCloudProvision')) {
			return null;
		}
		$provision = CustomerCloudProvision::latest_for_node($node->key);
		if ($provision === null || !$provision->is_container() || !$provision->is_sold()) {
			return null;
		}
		$trial = HostedTrial::for_provision($provision->key);
		if ($trial === null || (string)$trial->get('htr_state') !== HostedTrial::STATE_SHUTDOWN
				|| trim((string)$trial->get('htr_remove_ready_time')) === '') {
			return null;
		}
		// A person is bringing it back: its host is starting it.
		if (class_exists('HostedLateReturn') && HostedLateReturn::open_start_job($provision) !== null) {
			return null;
		}
		return $trial;
	}

	/**
	 * Whether a removal takes the host's proof instead of the site's approval:
	 * only the old machine of a switch-over, whose domain has gone to the new
	 * server (site_copy.md WP14). Every other site approves its own removal.
	 */
	public static function decommission_is_moved($node) {
		return (string)$node->get('mgn_install_state') === 'retired';
	}

	/**
	 * Ask the host whether the old machine of a switch-over still holds its
	 * domain: decommission_moved_site's proof, run on its own and removing
	 * nothing (moved_site_check). Addressed to the HOST node, like the
	 * removal; the answer is folded onto the victim's mgn_moved_check_*.
	 *
	 * Refuses what the removal would refuse about the victim, and refuses
	 * while a removal is open on the host: both write the same probe file in
	 * the container, and two at once would read each other's token.
	 */
	public static function build_moved_site_check($node) {
		if (!trim((string)$node->get('mgn_container_name')) || !self::decommission_is_moved($node)) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is not the old container of a switch-over, so there is no "
				. "moved domain to check."
			);
		}
		$site = self::decommission_site_name($node);
		if (!preg_match('/^[a-z0-9_-]{1,50}$/', $site)) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' derives the site name '{$site}', which is not in the "
				. "shape the host agent accepts (lowercase letters, digits, _ and -, at most 50)."
			);
		}
		$host_node = self::decommission_host_node_for($node);
		if (!self::has_primitive($host_node, 'moved_site_check')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot check where a moved site's domain goes. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['moved_site_check'])
			);
		}
		$core = trim((string)$node->get('mgn_joinery_version'));
		if ($core === '' || version_compare($core, ProvisionPendingSsl::PROBE_MIN_CORE_VERSION, '<')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' runs core " . ($core === '' ? '(unknown)' : $core)
				. ", which has no routing-probe page, so its host cannot check where the domain goes."
			);
		}
		$db = DbConnector::get_instance()->get_db_link();
		$hq = $db->prepare(
			"SELECT COUNT(*) FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'decommission_node'
			   AND mjb_status IN ('pending', 'running')");
		$hq->execute([(int)$host_node->key]);
		if ((int)$hq->fetchColumn() > 0) {
			throw new Exception(
				"The host '{$host_node->get('mgn_slug')}' has a site removal pending or running. "
				. "Check again once it finishes."
			);
		}
		return self::build_moved_site_check_primitive($host_node, ['site' => $site]);
	}

	/**
	 * The new server of a switch-over whose old machine is $node: the row
	 * that took over the site ($node's mgn_copy_of_node_id). Throws naming
	 * why there is none.
	 */
	public static function moved_new_server_for($node) {
		$id = (int)$node->get('mgn_copy_of_node_id');
		$new = null;
		if ($id) {
			try {
				$new = new ManagedNode($id, TRUE);
			} catch (Exception $e) {
				$new = null;
			}
		}
		if (!$new || !$new->key || $new->get('mgn_delete_time')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' names no new server on the dashboard, so nothing can show that "
				. "its domain reaches the site's new home."
			);
		}
		return $new;
	}

	/**
	 * The other half of where a moved domain goes: does it reach the NEW
	 * server? A one-time token placed in the new server's web root through
	 * its own agent (ssl_probe_place), which this management node then
	 * fetches over the domain. The host's proof says only that the domain
	 * left the old container; any other answer, a parking page included,
	 * passes it. Addressed to the NEW server's node.
	 */
	public static function build_moved_site_reach($node, $token) {
		if (!self::decommission_is_moved($node)) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is not the old machine of a switch-over, so there is no new "
				. "server to reach."
			);
		}
		$new = self::moved_new_server_for($node);
		foreach (['ssl_probe_place', 'ssl_probe_clear'] as $word) {
			if (!self::has_primitive($new, $word)) {
				throw new Exception(
					"The new server '{$new->get('mgn_slug')}' cannot place a probe for the domain. "
					. AgentVocabulary::needs_newer_agent_text($new, [$word])
				);
			}
		}
		$core = trim((string)$new->get('mgn_joinery_version'));
		if ($core === '' || version_compare($core, ProvisionPendingSsl::PROBE_MIN_CORE_VERSION, '<')) {
			throw new Exception(
				"The new server '{$new->get('mgn_slug')}' runs core " . ($core === '' ? '(unknown)' : $core)
				. ", which has no routing-probe page, so it cannot show that the domain reaches it."
			);
		}
		return self::build_ssl_probe_place_primitive($new, ['token' => $token]);
	}

	/**
	 * Remove the HTTPS certificate the old container of a switch-over left on
	 * its host (remove_site_certificate). Its removal took the vhost and,
	 * before remove_account.sh 2.4, left the certificate, which certbot then
	 * kept failing to renew. Only once the container is gone, only a name the
	 * host reports for this row's domain (MovedSiteCheck::leftover_certificates),
	 * and never one a live site on the same host serves. The host's script
	 * refuses one any enabled site still names. Addressed to the HOST node.
	 */
	public static function build_remove_site_certificate($node, $name) {
		if (!MovedSiteCheck::applies($node) || (string)$node->get('mgn_moved_check_state') !== 'absent') {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is not a removed old container of a switch-over, so it has no "
				. "left-over certificate to remove."
			);
		}
		$name = (string)$name;
		if (!in_array($name, MovedSiteCheck::leftover_certificates($node), true)) {
			throw new Exception(
				"The host does not report a certificate named '{$name}' for this site's domain. Run a status check "
				. "on the host and try again."
			);
		}
		$host_node = self::decommission_host_node_for($node);
		$domain = SiteCopyRunner::site_domain($node);
		$live = new MultiManagedNode(['mgn_mgh_managed_host_id' => (int)$node->get('mgn_mgh_managed_host_id'), 'deleted' => false]);
		foreach ($live as $other) {
			if ((int)$other->key !== (int)$node->key && SiteCopyRunner::site_domain($other) === $domain) {
				throw new Exception(
					"'{$other->get('mgn_name')}' on the same host serves {$domain}, so its certificate stays."
				);
			}
		}
		if (!self::has_primitive($host_node, 'remove_site_certificate')) {
			throw new Exception(
				"The host agent '{$host_node->get('mgn_slug')}' cannot remove a certificate. "
				. AgentVocabulary::needs_newer_agent_text($host_node, ['remove_site_certificate'])
			);
		}
		return self::build_remove_site_certificate_primitive($host_node, ['name' => $name]);
	}

	/** The envelope, addressed to the HOST node: the certificate's name only. */
	public static function build_remove_site_certificate_primitive($host_node, $params = []) {
		$name = (string)($params['name'] ?? '');
		if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+(-[0-9]{4})?$/', $name)) {
			throw new Exception('A certificate is removed by its name: a domain, with certbot\'s optional -NNNN suffix.');
		}
		return ['primitive' => 'remove_site_certificate', 'params' => ['name' => $name]];
	}

	/** The envelope, addressed to the HOST node: the site's name only. */
	public static function build_moved_site_check_primitive($host_node, $params = []) {
		return ['primitive' => 'moved_site_check', 'params' => ['site' => (string)($params['site'] ?? '')]];
	}

	/** The envelope, addressed to the HOST node: the site's name, as decommission_site. */
	public static function build_decommission_held_site_primitive($host_node, $params = []) {
		return ['primitive' => 'decommission_held_site', 'params' => ['site' => (string)($params['site'] ?? '')]];
	}

	/** The envelope, addressed to the HOST node: the site's name, as decommission_site. */
	public static function build_decommission_moved_site_primitive($host_node, $params = []) {
		return ['primitive' => 'decommission_moved_site', 'params' => ['site' => (string)($params['site'] ?? '')]];
	}

	/**
	 * The envelope, addressed to the HOST node. One parameter: a site NAME,
	 * never a path — every path is composed host-side from compiled-in
	 * patterns, and the approval answer has no field to travel through.
	 */
	public static function build_decommission_site_primitive($host_node, $params = []) {
		return ['primitive' => 'decommission_site', 'params' => ['site' => (string)($params['site'] ?? '')]];
	}

	/** Pending or running jobs filed against a node. */
	private static function open_job_count($node) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT COUNT(*) FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ? AND mjb_status IN ('pending', 'running')");
		$q->execute([(int)$node->key]);
		return (int)$q->fetchColumn();
	}

	/**
	 * Delete ONE LOCAL backup file on the node. Local only: the cloud copy is
	 * deleted by the plane itself, in-process with S3Signer, which is what
	 * backup_actions_logic does before it ever files a job — a cloud delete
	 * needs the delete-capable credential, and that one stays on the
	 * management node.
	 *
	 * $params: filename (or local_path, from which the basename is taken), profile
	 */
	public static function build_delete_backup($node, $params) {
		$why = self::no_backup_word($node, 'delete_backup');
		if ($why !== '') {
			throw new Exception($why);
		}
		return self::build_delete_backup_primitive($node, $params);
	}

	/**
	 * Primitive path: delete ONE LOCAL backup file on the node.
	 *
	 * Local only, and the omission is the design. A node holds no bucket key
	 * at all, so a compromised node cannot erase the fleet's backups; the
	 * cloud object is deleted by the plane, in-process, with S3Signer — which
	 * backup_actions_logic does — and the node's vocabulary has no way to name
	 * a bucket, a key, or a credential.
	 *
	 * The node also cannot be told a path: it gets a filename and resolves it
	 * inside its compiled-in backup directory.
	 *
	 * Outcome rule, which is NOT the step's continue_on_error: a file already
	 * absent is SUCCESS, because the requested end state holds and deleting the
	 * same backup twice is not an error; any other failure is loud. The old flag
	 * ignored the outcome, so a cloud delete that quietly did nothing looked
	 * exactly like one that worked. Defining the end state is the only kind of
	 * forgiveness that is safe.
	 */
	public static function build_delete_backup_primitive($node, $params) {
		$filename = basename(trim((string)($params['filename'] ?? ($params['local_path'] ?? ''))));
		if ($filename === '' || $filename === '.' || $filename === '..') {
			throw new Exception('No backup filename given.');
		}
		return ['primitive' => 'delete_backup', 'params' => [
			'filename' => $filename,
			'profile'  => in_array(($params['profile'] ?? ''), ['site', 'manager'], true)
				? $params['profile'] : 'manager',
		]];
	}

	/**
	 * Run certbot on the node's host to provision a TLS certificate.
	 *
	 * For Docker nodes certbot runs on the host (where Apache reverse-proxy lives);
	 * for bare-metal it runs on the node itself. Called by ProvisionPendingSsl once
	 * DNS resolves to the host IP.
	 *
	 * $params:
	 *   domain      - FQDN to certify (required)
	 *   admin_email - Let's Encrypt notification address (uses --register-unsafely-without-email if absent)
	 */
	/**
	 * Issue or renew the origin certificate for a domain, on the node itself.
	 *
	 * BARE METAL ONLY, AND THIS PLANE IS THE ONLY PARTY THAT CAN ENFORCE THAT.
	 *
	 * On a container node the agent runs inside the container while Apache,
	 * certbot and /etc/letsencrypt live on the host — which is why every certbot
	 * step in the SSH job carried on_host. Dispatched at a container node this
	 * does not simply fail: certbot would install and issue INSIDE the
	 * container, writing /etc/letsencrypt to a filesystem the next rebuild
	 * discards, and spending one of the five certificates per domain per week
	 * Let's Encrypt allows. The failure is invisible, repeats on a timer, and is
	 * recoverable only by waiting out a rate limit.
	 *
	 * The node cannot refuse it on its own. "Am I in a container" has only
	 * heuristic answers (/.dockerenv, /proc/1/cgroup), and a heuristic that
	 * misfires would refuse certificates on legitimate machines. mgn_container_name
	 * is the non-heuristic answer and it lives here, so the gate lives here.
	 *
	 * The domain is the only value that crosses, and it is pattern-bound tightly
	 * on both sides for a reason beyond hygiene: Let's Encrypt allows five FAILED
	 * validations per hostname per hour. A bare IP, localhost or a wildcard
	 * cannot succeed but still spends that budget, so they are refused before a
	 * job exists rather than at the CA.
	 */
	public static function build_provision_certificate($node, $params) {
		// Refuses, naming the fix, when nothing can issue for this node.
		self::certificate_issuer_for($node);
		return self::build_provision_certificate_primitive($node, $params);
	}

	/**
	 * The node whose agent issues a certificate for this one.
	 *
	 * The node itself on bare metal. For a container, its HOST's own paired
	 * agent, reached the way decommission_site is routed: victim →
	 * mgn_mgh_managed_host_id → host row → mgh_mgn_managed_node_id. Apache, certbot and
	 * /etc/letsencrypt live on the host; a certificate issued from inside the
	 * container is written to a filesystem the next rebuild discards, after
	 * spending one of the five Let's Encrypt allows per domain per week. The
	 * node cannot refuse that on its own ("am I in a container" has only
	 * heuristic answers); mgn_container_name is the non-heuristic answer and
	 * it lives here, so the gate lives here.
	 *
	 * A container on a host with no paired host agent has no issuance path.
	 * That is the manual-enrollment case for a Docker host that predates the
	 * host agent, and the refusal says so.
	 */
	public static function certificate_issuer_for($node) {
		if (!trim((string)$node->get('mgn_container_name'))) {
			if (!self::has_primitive($node, 'provision_certificate')) {
				throw new Exception(
					"Node '{$node->get('mgn_slug')}' cannot issue its own certificate: no agent has paired "
					. "with this plane.");
			}
			return $node;
		}
		$host_node = self::decommission_host_node_for($node);
		if (!self::has_primitive($host_node, 'provision_certificate')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is a container, so its certificate is issued on its host — "
				. "and the host agent '{$host_node->get('mgn_slug')}' does not offer provision_certificate. "
				. "Update the host's agent.");
		}
		return $host_node;
	}

	public static function build_provision_certificate_primitive($node, $params) {
		// Lowercased before it crosses: the node's pattern accepts either case,
		// but two cases of one name are two certificate requests against a
		// weekly limit.
		$domain = strtolower(trim((string)($params['domain'] ?? '')));
		if ($domain === '') {
			throw new Exception('Issuing a certificate needs a domain.');
		}
		return ['primitive' => 'provision_certificate', 'params' => ['domain' => $domain]];
	}

	/**
	 * Place the one-time routing-probe token in the node's own webroot.
	 *
	 * The Cloudflare branch of provision_ssl needs to prove that a domain
	 * behind Cloudflare actually proxies to THIS node. The node writes a nonce
	 * this plane minted; this plane then fetches the domain from outside and
	 * compares. The fetch stays here on purpose — a node verifying its own
	 * routing proves nothing.
	 *
	 * The token is the only value that crosses. The old step also carried the
	 * PATH, composed here as mgn_web_root with '/var/www/html/{site}/public_html'
	 * behind a ?: — this plane's belief about the node's layout, with a hardcoded
	 * guess for when the belief was missing. The node has its own webroot and
	 * writes where its own probe view reads.
	 *
	 * Placing over an existing token SUCCEEDS rather than refusing, and the
	 * result says replaced:true when it happened. Refusing would look like the
	 * careful choice and be the wedging one: a probe abandoned between place and
	 * fetch would then block that domain permanently, curable only by someone
	 * with filesystem access to the node — and ProvisionPendingSsl retries this
	 * path, so an orphaned token is likely rather than theoretical. The token has
	 * no secrecy value (see views/sm_ssl_probe.php), so a refusal defends
	 * nothing. Treat replaced:true as a signal worth logging: it means either a
	 * previous probe leaked or two are racing on one node, and both are worth
	 * knowing before someone debugs it as a Cloudflare problem.
	 */
	public static function build_ssl_probe_place($node, $params) {
		if (!self::has_primitive($node, 'ssl_probe_place')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot place an SSL routing probe: no agent has paired "
				. "with this plane.");
		}
		return self::build_ssl_probe_place_primitive($node, $params);
	}

	public static function build_ssl_probe_place_primitive($node, $params) {
		$token = trim((string)($params['token'] ?? ''));
		// Minted here because the party that compares a nonce is the party that
		// must own it. The node checks the same shape independently.
		if (!preg_match('/^sm-ssl-probe-[a-f0-9]{24}$/', $token)) {
			throw new Exception('An SSL routing probe needs a well-formed one-time token.');
		}
		return ['primitive' => 'ssl_probe_place', 'params' => ['token' => $token]];
	}

	/** Mint a probe token in the one shape both ends accept. */
	public static function mint_ssl_probe_token() {
		return 'sm-ssl-probe-' . substr(md5(uniqid(mt_rand(), true)), 0, 24);
	}

	/**
	 * Remove the probe token. NO PARAMETERS — the path is compiled into the
	 * agent, and clearing does not depend on which token is there; a token
	 * parameter would invite a caller to believe it does.
	 *
	 * Clearing when nothing is there is success (cleared:false), so this is safe
	 * in a finally — which is where it belongs, since a failed probe must not
	 * leave a token sitting in a public webroot. A cleanup that can fail for
	 * having nothing to do would mask the error it was cleaning up after.
	 */
	public static function build_ssl_probe_clear($node) {
		if (!self::has_primitive($node, 'ssl_probe_clear')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot clear an SSL routing probe: no agent has paired "
				. "with this plane.");
		}
		return self::build_ssl_probe_clear_primitive($node);
	}

	public static function build_ssl_probe_clear_primitive($node) {
		return ['primitive' => 'ssl_probe_clear', 'params' => []];
	}

	// ── Managed domains ──
	//
	// Both of these reach into a customer's own box, and the reach is a job. It
	// was not always: PHP shelled out directly, which made it invisible to
	// transports_for(), to can_run(), to the SSH-only inventory and to the
	// agent's own refusal of shell steps, because it never entered the job
	// system at all. It enters it here.
	//
	// Neither has an SSH sibling, and neither may grow one: an SSH fallback would
	// recreate exactly what this removed. A node without the primitive gets an
	// exception naming what is missing, and the caller writes it where an
	// operator can read it.

	/**
	 * Ask a node to make itself mail-ready for one managed domain and report
	 * the DNS records that requires.
	 *
	 * The management node owns the registrar and the zone; the BOX owns
	 * everything that decides what belongs in that zone — its receive topology,
	 * its SPF shape, its DKIM key, whether it speaks Joinery Direct. A plane
	 * that computed those records itself would publish a plausible set the box
	 * does not match, and the mismatch shows up as mail silently failing
	 * authentication. So the box prints desired state and this plane publishes
	 * it. That split is the design; only the transport changed.
	 *
	 * The answer comes back as one JSON line in the job's output, which
	 * JobResultProcessor::process_managed_domain_prepare parses onto the job.
	 */
	public static function build_managed_domain_prepare($node, $params) {
		if (trim((string)$node->get('mgn_install_state')) === 'copy') {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' is a dormant copy, which runs only read-only words and the copy's own. "
				. 'It is prepared for mail once it has taken over as the site.');
		}
		if (!self::has_primitive($node, 'managed_domain_prepare')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot prepare a managed domain for mail: its agent "
				. "does not offer the managed_domain_prepare primitive. Apply an update to the node; "
				. "there is no SSH route left for this.");
		}
		return self::build_managed_domain_prepare_primitive($node, $params);
	}

	public static function build_managed_domain_prepare_primitive($node, $params) {
		// Lowercased before it crosses, because the node's pattern is lowercase
		// and one name has one spelling in a zone.
		$domain = strtolower(trim((string)($params['domain'] ?? '')));
		if ($domain === '') {
			throw new Exception('Preparing a node for mail needs the domain it is about.');
		}
		return ['primitive' => 'managed_domain_prepare', 'params' => ['domain' => $domain]];
	}

	/**
	 * Set the four managed-domain facts on a node, from which its own
	 * ManagedDomainNotice renders the take-ownership countdown.
	 *
	 * FOUR VALUES CROSS, AND NOT THE SETTING NAMES. Those are compiled into
	 * utils/managed_domain_notice.php on the node: this plane supplies what the
	 * notice says and cannot express where it lands. The alternative — a generic
	 * write-a-setting job — would hand a compromised management node every row
	 * in every node's stg_settings, which is where the credentials are.
	 *
	 * An empty state is a real value and the ordinary one: it is what renders
	 * nothing, and it is what a box holds for the first six months.
	 */
	public static function build_managed_domain_notice($node, $params) {
		if (!self::has_primitive($node, 'managed_domain_notice')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be told about its managed domain: its agent "
				. "does not offer the managed_domain_notice primitive. Apply an update to the node; "
				. "there is no SSH route left for this.");
		}
		return self::build_managed_domain_notice_primitive($node, $params);
	}

	public static function build_managed_domain_notice_primitive($node, $params) {
		$domain = strtolower(trim((string)($params['domain'] ?? '')));
		if ($domain === '') {
			throw new Exception('A managed-domain notice needs the domain it is about.');
		}

		// Only the domain is required. The other three are sent even when empty
		// so the node clears them: the caller converges on desired state, and a
		// push that could only add would leave a stale expiry date on a
		// customer's site after a renewal.
		$expiry = trim((string)($params['expiry_time'] ?? ''));
		if ($expiry !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $expiry)) {
			// Refused here as well as on the node, so a malformed date fails
			// where the row that holds it can be looked at rather than as an
			// opaque refusal from a machine.
			throw new Exception('The expiry ' . $expiry . ' is not a date this notice can carry.');
		}

		$state = trim((string)($params['state'] ?? ''));
		if (!in_array($state, self::MANAGED_DOMAIN_STATES, true)) {
			throw new Exception("Custody state '{$state}' is not one the notice renders.");
		}

		return ['primitive' => 'managed_domain_notice', 'params' => [
			'domain'      => $domain,
			'expiry_time' => $expiry,
			'state'       => $state,
			'manage_url'  => trim((string)($params['manage_url'] ?? '')),
		]];
	}

	/**
	 * The custody states the notice renders, plus the empty one that renders
	 * nothing. Mirrors the agent's own enum and RegisteredDomain's GRAD_
	 * constants; kept here so a builder can refuse a bad state without loading
	 * the domain model.
	 */
	const MANAGED_DOMAIN_STATES = ['operator_managed', 'push_requested', 'push_sent', 'self_custody', ''];

	// ── One more compiled-names settings writer (specs/ssh_single_bootstrap.md) ──
	//
	// The shape of managed_domain_notice: values cross, the setting names live
	// in a node-side script the release manifest covers. It has no SSH
	// sibling, and may not grow one.

	/**
	 * Seed a new site's fleet-service credentials: where the service is and
	 * the API key pair that authenticates to it as the buyer. Three values,
	 * three compiled names. The secret rides the job row until the node
	 * reports done; JobResultProcessor::process_fleet_enroll blanks it then.
	 */
	public static function build_fleet_enroll($node, $params) {
		if (!self::has_primitive($node, 'fleet_enroll')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be seeded for the fleet: its agent does not offer "
				. "the fleet_enroll primitive. Apply an update to the node; there is no SSH route for this.");
		}
		return self::build_fleet_enroll_primitive($node, $params);
	}

	public static function build_fleet_enroll_primitive($node, $params) {
		$url = trim((string)($params['service_url'] ?? ''));
		$pub = trim((string)($params['public_key'] ?? ''));
		$sec = trim((string)($params['secret_key'] ?? ''));
		// The same bounds the node applies, so a bad value fails where the row
		// that holds it can be looked at.
		if (!preg_match('#^https://[A-Za-z0-9.\-]+(:[0-9]{1,5})?(/[A-Za-z0-9.\-/_]*)?$#', $url)) {
			throw new Exception('Fleet seeding needs the service\'s https address, with no query string; got \'' . $url . '\'.');
		}
		if (!preg_match('/^public_[a-z0-9]{8,64}$/', $pub) || !preg_match('/^secret_[a-z0-9]{8,64}$/', $sec)) {
			throw new Exception('Fleet seeding needs the key pair in the shape the platform mints.');
		}
		return ['primitive' => 'fleet_enroll', 'params' => [
			'service_url' => $url,
			'public_key'  => $pub,
			'secret_key'  => $sec,
		]];
	}

	/**
	 * Hand a hosted site the outbound mail credentials its operator minted.
	 *
	 * TEN VALUES CROSS, AND NOT THE SETTING NAMES. Those are compiled into
	 * utils/hosted_mail_settings.php on the node. That is not tidiness: a
	 * primitive that could name a setting could name the mail settings on ANY
	 * node this plane manages, and a site whose outbound mail can be redirected
	 * is a site whose password-reset email can be redirected. A general
	 * settings writer was built for this feature and removed for that reason.
	 *
	 * Every value is sent every time, including empties, so a value this plane
	 * stops sending is CLEARED. That exists so a REPLACEMENT credential fully
	 * supersedes the one before it — NOT so a site can be blanked. Do not write
	 * a caller that clears these to hand a site back: the off-ramp is the owner
	 * typing their own provider's credentials into these same fields, and a
	 * push of empties arriving afterwards would wipe what they typed and stop
	 * their site sending. The operator's side of a hand-back is closing the
	 * subaccount at the provider.
	 */
	public static function build_hosted_mail_settings($node, $params) {
		if (!self::has_primitive($node, 'hosted_mail_settings')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be given its mail credentials: its agent does "
				. "not offer the hosted_mail_settings primitive. Apply an update to the node; there is "
				. "no SSH route for this.");
		}
		return self::build_hosted_mail_settings_primitive($node, $params);
	}

	public static function build_hosted_mail_settings_primitive($node, $params) {
		$service = trim((string)($params['service'] ?? ''));
		if (!in_array($service, array('smtp', ''), true)) {
			throw new Exception("Mail service '{$service}' is not one this platform can set remotely.");
		}
		$host = strtolower(trim((string)($params['host'] ?? '')));
		if ($service !== '' && $host === '') {
			throw new Exception('Turning mail on needs a host to send through; half a configuration '
				. 'fails every send with an authentication error rather than the truth.');
		}
		// The same bounds the node applies, refused here so a bad value fails
		// where the row that holds it can be looked at.
		foreach (array('host' => $host,
				'helo' => strtolower(trim((string)($params['helo'] ?? ''))),
				'hostname' => strtolower(trim((string)($params['hostname'] ?? '')))) as $field => $value) {
			if ($value !== '' && !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $value)) {
				throw new Exception("The mail {$field} '{$value}' is not a hostname.");
			}
		}
		$port = (int)($params['port'] ?? 0);
		if ($port < 0 || $port > 65535) {
			throw new Exception('A mail port is 0 to 65535.');
		}
		$sender = trim((string)($params['sender'] ?? ''));
		if ($sender !== '' && !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
			throw new Exception("The bounce address '{$sender}' is not an address.");
		}
		$password = (string)($params['password'] ?? '');
		if (preg_match('/[^\x20-\x7e]/', $password)) {
			throw new Exception('A mail password is printable text on one line.');
		}
		$trap = trim((string)($params['test_recipient'] ?? ''));
		if ($trap !== '' && !filter_var($trap, FILTER_VALIDATE_EMAIL)) {
			throw new Exception("The test site's mail trap '{$trap}' is not an address.");
		}
		// An agent refuses a key it does not declare, so the trap travels only
		// when there is one, and only to an agent that takes it. A test site
		// whose agent does not is refused here rather than given a credential
		// that would mail the people its rehearsal names.
		if ($trap !== '') {
			$agent = AgentVocabulary::version($node);
			if ($agent === '' || version_compare($agent, self::HOSTED_MAIL_TRAP_AGENT, '<')) {
				throw new Exception("This test site's agent (" . ($agent !== '' ? $agent : 'version unknown') . ') cannot be told to send '
					. 'its mail to ' . $trap . '; it needs ' . self::HOSTED_MAIL_TRAP_AGENT . ' or later. Apply an update to it.');
			}
		}

		// The DKIM key name, to an agent that takes it (1.120.0); an older one
		// refuses a key it does not declare, and its site's check simply guesses.
		$key_name = strtolower(trim((string)($params['dkim_key_name'] ?? '')));
		if ($key_name !== '' && !preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $key_name)) {
			throw new Exception("The DKIM key name '{$key_name}' is not one DNS label.");
		}
		$agent_for_key = AgentVocabulary::version($node);
		if ($key_name !== '' && ($agent_for_key === '' || version_compare($agent_for_key, self::HOSTED_MAIL_KEY_NAME_AGENT, '<'))) {
			$key_name = '';
		}

		$out = ['primitive' => 'hosted_mail_settings', 'params' => [
			'service'  => $service,
			'host'     => $host,
			'port'     => $port,
			'username' => trim((string)($params['username'] ?? '')),
			'password' => $password,
			'sender'   => $sender,
			'helo'     => strtolower(trim((string)($params['helo'] ?? ''))),
			'hostname' => strtolower(trim((string)($params['hostname'] ?? ''))),
		]];
		if ($trap !== '') {
			$out['params']['test_recipient'] = $trap;
		}
		if ($key_name !== '') {
			$out['params']['dkim_key_name'] = $key_name;
		}
		return $out;
	}

	/**
	 * Hand a site its AI credit key (specs/hosted_ai_credit.md §3.4).
	 *
	 * ONE VALUE CROSSES, AND NOT THE SETTING NAME. It is compiled into
	 * utils/hosted_ai_settings.php on the node, so this word can write the
	 * hosted AI key and nothing else. The key is capped at TrustedRouter, so a
	 * copy of it spends only this site's own credit.
	 *
	 * An empty key CLEARS the setting, which is how a site leaving us is
	 * switched off. That is safe here, unlike mail: the hosted AI key setting
	 * is ours alone, and an owner's own provider keys live in other settings.
	 */
	public static function build_hosted_ai_settings($node, $params) {
		if (!self::has_primitive($node, 'hosted_ai_settings')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be given its AI credit key: its agent does "
				. "not offer the hosted_ai_settings primitive. Apply an update to the node.");
		}
		return self::build_hosted_ai_settings_primitive($node, $params);
	}

	public static function build_hosted_ai_settings_primitive($node, $params) {
		$key = (string)($params['api_key'] ?? '');
		// The node's own bound, refused here first so a bad value fails where
		// the row that made it can be looked at.
		if (strlen($key) > 256 || preg_match('/[^\x20-\x7e]/', $key)) {
			throw new Exception('An AI credit key is printable text on one line, at most 256 characters.');
		}
		return ['primitive' => 'hosted_ai_settings', 'params' => ['api_key' => $key]];
	}

	/** The first agent whose hosted_mail_settings takes a test site's trap. */
	const HOSTED_MAIL_TRAP_AGENT = '1.118.0';

	/** The first agent whose hosted_mail_settings takes the DKIM key name. */
	const HOSTED_MAIL_KEY_NAME_AGENT = '1.120.0';

	/**
	 * Set the five hosting-banner facts on a site this operator hosts.
	 *
	 * The same shape as build_managed_domain_notice, and inert in the same way:
	 * every value here renders as escaped text on an admin page, so the worst
	 * this can do is say something misleading about somebody's billing. The
	 * mail credentials are deliberately NOT carried here.
	 *
	 * An empty state is a real value and is what renders nothing — it is how a
	 * box returns to silence when its hosting ends.
	 */
	public static function build_hosted_plan_notice($node, $params) {
		if (!self::has_primitive($node, 'hosted_plan_notice')) {
			throw new Exception(
				"Node '{$node->get('mgn_slug')}' cannot be told about its hosting: its agent does not "
				. "offer the hosted_plan_notice primitive. Apply an update to the node; there is no SSH "
				. "route for this.");
		}
		return self::build_hosted_plan_notice_primitive($node, $params);
	}

	public static function build_hosted_plan_notice_primitive($node, $params) {
		$state = trim((string)($params['state'] ?? ''));
		if (!in_array($state, self::HOSTED_PLAN_STATES, true)) {
			throw new Exception("Hosting state '{$state}' is not one the banner renders.");
		}
		$until = trim((string)($params['until_time'] ?? ''));
		if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $until)) {
			throw new Exception('The date ' . $until . ' is not one this notice can carry.');
		}
		$url = trim((string)($params['manage_url'] ?? ''));
		if ($url !== '' && !preg_match('#^https://[A-Za-z0-9.\-/_]+$#', $url)) {
			throw new Exception('The hosting management link must be an https address with no query string.');
		}
		foreach (array('notice' => (string)($params['notice'] ?? ''),
				'allowances' => (string)($params['allowances'] ?? '')) as $field => $value) {
			if (preg_match('/[\x00-\x1f\x7f]/', $value)) {
				throw new Exception("The banner's {$field} carries a control character or a line break.");
			}
		}

		return ['primitive' => 'hosted_plan_notice', 'params' => [
			'state'      => $state,
			'until_time' => $until,
			'notice'     => (string)($params['notice'] ?? ''),
			'allowances' => (string)($params['allowances'] ?? ''),
			'manage_url' => $url,
		]];
	}

	/**
	 * The BILLING states the hosting banner renders, plus the empty one that
	 * renders nothing. Sending suspension and a paused shelf are not among
	 * them — they are independent of whether the customer is paying, and both
	 * arrive as the notice sentence instead.
	 */
	const HOSTED_PLAN_STATES = ['trial', 'subscribed', 'grace', 'shutdown', 'services', ''];

	/**
	 * Does $domain resolve to Cloudflare's edge, over either family? The
	 * ranges are the one list the platform keeps
	 * (SessionControl::cloudflare_edge_ranges(), the file Apache's
	 * RemoteIPTrustedProxy lines are written from).
	 */
	public static function is_cloudflare_domain($domain) {
		$ips = array();
		foreach (array('getA', 'getAaaa') as $lookup) {
			try {
				$ips = array_merge($ips, DnsResolver::$lookup($domain));
			} catch (DnsLookupException $e) {
				// One family failing to resolve says nothing about the other.
			}
		}
		$ranges = SessionControl::cloudflare_edge_ranges();
		foreach ($ips as $ip) {
			foreach ($ranges as $cidr) {
				if (IpAddress::inPrefix((string)$ip, $cidr)) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Build steps for one-click node install (fresh, bare or a dormant copy).
	 *
	 * Target is assumed to be a bare host running an Ubuntu LTS the installer
	 * supports (26.04 or 24.04), with SSH root access.
	 * The flow bootstraps whichever prereqs (Docker or Apache/PHP/Postgres)
	 * are needed based on the admin's choice, then creates the site.
	 *
	 * $params:
	 *   mode           - 'fresh', 'bare' or 'copy'
	 *   sitename       - site directory name (e.g. 'mysite' → /var/www/html/mysite)
	 *   domain         - the site's domain
	 *   docker_mode    - 'docker' or 'bare-metal' (required; no auto-detect)
	 */
	/**
	 * Next free published port for a host's Docker containers (base 8080). THE
	 * single allocator — every path that assigns a container port goes through
	 * here so one set of rules applies. Uses MAX(mgn_port)+1 over ALL nodes on
	 * the machine — deleted rows included, so a removed-but-still-running
	 * container's port is never handed out again (P-18 collision-safety).
	 *
	 * Sibling identity is the placement FK, never the per-node host string —
	 * a container node without one cannot be allocated a port. But one
	 * MACHINE can be described by more than one host ROW (duplicates from the
	 * per-SSH-tuple backfill; a soft-deleted row re-minted later), and a port
	 * reserved under any of them is reserved on the machine — so the max runs
	 * over every node whose placement row, deleted rows included, shares the
	 * target row's address. Excludes the node being installed.
	 */
	public static function next_container_port($host_id, $exclude_node_id = 0) {
		if (!(int)$host_id) {
			throw new Exception('next_container_port requires a managed host id: a container node names its host by mgn_mgh_managed_host_id.');
		}
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT COALESCE(MAX(n.mgn_port), 0)
			 FROM mgn_managed_nodes n
			 JOIN mgh_managed_hosts h ON h.mgh_managed_host_id = n.mgn_mgh_managed_host_id
			 WHERE h.mgh_host = (SELECT mgh_host FROM mgh_managed_hosts WHERE mgh_managed_host_id = ?)
			   AND n.mgn_managed_node_id <> ?");
		$q->execute([(int)$host_id, (int)$exclude_node_id]);
		$max = (int)$q->fetchColumn();
		return $max >= 8080 ? $max + 1 : 8080;
	}

	/**
	 * The authorized_keys lines in $text that are safe to install: a bare public
	 * key (type, key, optional comment) and nothing else. A line with options
	 * (command=, from=, restrict) or anything unreadable is dropped, never
	 * installed without its options. Lines end at \r and \n alone: \R also ends
	 * one at the byte 0x85, which is half of letters such as Å.
	 *
	 * @return string[]
	 */
	public static function root_key_lines($text) {
		$out = [];
		foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
			$line = trim($line);
			if ($line !== '' && preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com) [A-Za-z0-9+\/=]+(?: [A-Za-z0-9._@:+=,\/ -]{0,100})?$/', $line)) {
				$out[$line] = $line;
			}
		}
		return array_values($out);
	}

}
?>
