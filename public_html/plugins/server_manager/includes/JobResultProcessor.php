<?php
/**
 * JobResultProcessor - Parses completed job output into structured data.
 *
 * Called when a job transitions to 'completed'. Extracts meaningful data
 * from raw command output and updates related records.
 *
 * @version 1.220 - vault_unlocker_counts: phone apps (agent 1.156.20)
 * @version 1.219 - an export keeps where the owner agreed to forward, and a moved-site check since when the host holds
 *                  the container stopped
 * @version 1.218 - no data_root_encrypt or data_root_provider_layer job, and a host report's data_root_provider_layer is
 *                  dropped as any key it does not know
 * @version 1.217 - build_own_agent is listed: its answer is the job's own output and status
 * @version 1.216 - an arrival count from a site that names no rule for unmatched mail reads without a warning
 * @version 1.215 - a result that could not be stored says so on its job's page (NOT_RECORDED), until a later look stores it
 * @version 1.214 - a status keeps since when a site's recovery key and root's record of it have disagreed; a record
 *                  root cannot read is still unusable when the stored status is read back
 * @version 1.213 - process_site_limits: a change to a site's limits the host did not make, or made in part, is a failed
 *                  job that says so; so is a container hold_container did not stop or start; a restart says whether
 *                  it cut a job of the site's agent off
 * @version 1.212 - a verify's stored result says whether the backup was judged at all ('verdict'): a job that was refused,
 *                  or that ended without an answer, says nothing about it
 * @version 1.211 - a run's BACKUP_CLEANUP_PROBLEM line is kept on its result ('cleanup'): what clean-ups on the node
 *                  have not finished for days, for the node's Backups line
 * @version 1.210 - a run a node reports is the run held when it started within SAME_RUN_SECONDS of it, so a node on an
 *                  earlier release does not put 'success' over its own warning; a Bring them back loop that lost
 *                  files, or stopped before every file was asked for, ends as a failed job that says how many
 * @version 1.209 - security_pending keeps lists_failing_since (host_report 1.72)
 * @version 1.208 - the backup a node's status names is stamped only when newer than the one held (adopt_reported_backup):
 *                  an hourly check carrying yesterday's status put its success back over tonight's failure;
 *                  a skipped backup keeps whether the machine was busy (BACKUP_BUSY), which is tried again;
 *                  the last job of a Bring them back loop is failed when any file did not come home on the way
 * @version 1.207 - the alert email is plain text whatever a name or a provider answer holds (EmailSender::sendText())
 * @version 1.206 - the welcome emails end with this site's own name and support address (SmHosting::buyer_mail_closing());
 *                  a kernel setting's key may name an interface (host_report_hardening)
 * @version 1.205 - an update's version is the one the upgrade reported; the site's public pages are not asked
 * @version 1.204 - process_php_sandbox is gone with the switch it read; a fence's details carry no switch's run
 * @version 1.203 - process_apply_update: a site that could not be asked its version (no site URL on record, or no
 *                  answer) is judged by the version its own apply reported, so one that takes releases from
 *                  another site is skipped by a rollout, not failed (0.8.793 halted on it)
 * @version 1.202 - switching the PHP fence asks for a host report, so the node page says what the machine is now
 * @version 1.201 - host_report keeps postgresql_sandbox (host_report 1.68): whether every PostgreSQL cluster is fenced
 * @version 1.200 - process_php_sandbox_status and process_php_sandbox (agent 1.155.0): the state of a machine's PHP
 *   fence and the answer to switching it, held to fixed sets, plain text and counts
 * @version 1.199 - host_report_php_sandbox() carries binding: whether web PHP binds system libraries only at start-up,
 *   and the machine's reason where it does not
 * @version 1.198 - follow_plane_upgrade_source's answer is folded into the node's reported settings, so the Updates tab
 *                  stops offering it at once, not at the next status check
 * @version 1.197 - process_top_processes (agent 1.153.0): what is using a machine's processor and memory, held to
 *                  numbers and names of a short safe set; lists capped
 * @version 1.196 - process_kernel_module (agent 1.152.0): one named module, held to yes or no, numbers and checked names
 * @version 1.196 - sanitise_host_report keeps php_sandbox (host_report 1.67): whether the PHP service runs inside its
 *   fence, and the reason where it does not
 * @version 1.195 - sanitise_host_report keeps never_load (host_report 1.66): the modules a machine's kernel never
 *                  loads, against the machine; names from the list and its holders only
 * @version 1.194 - process_rollout_status, process_request_publish (specs/release_from_one_page.md WP4)
 * @version 1.193 - process_package_signatures (agent 1.150.11): a verdict word for core and for each named plugin and
 *                  theme, counts for the rest, each held to its shape. disk_usage keeps a file-backed data root's
 *                  image and what /var/lib holds outside its named folders (disk_usage.sh 1.4), and forty machine rows
 * @version 1.192 - disable_root_login results are gone with the word; host_report keeps sshd.deny_users, a value that is
 *                  exactly * among its names (specs/remove_emergency_root_access.md)
 * @version 1.191 - host_report keeps installed_leftovers: a number for each known retired thing still on the machine (host_report.sh 1.64)
 * @version 1.190 - host_report keeps mail_helpers: the mail plugin's root helpers and whether its sudoers files are there (host_report.sh 1.63)
 * @version 1.189 - host_report keeps addresses, the machine's own public addresses, and the node row follows them (host_report.sh 1.62)
 * @version 1.188 - mailbox_status keeps each check row's fix kinds and button name (mailbox_status.php 1.5.0)
 * @version 1.187 - web_workers keeps requests_24h, the last day's requests and how many ran past 1, 10 and 30 seconds (web_workers.sh 1.5)
 * @version 1.186 - process_vault_unlocker_counts (agent 1.150.4): the vault and unlock-row counts held to whole numbers, with a line a person reads first
 * @version 1.185 - web_workers keeps the pool's slow_requests and slowlog_seconds (web_workers.sh 1.4)
 * @version 1.184 - a host report's data_root_script keeps mountpoint (host_report 1.61): how the data root's own mount point stands underneath it, one of six words
 * @version 1.183 - process_update_database (agent 1.150.3): the schema pass's migrations and schema changes, and why a failed one failed
 * @version 1.182 - host reports keep last_boot (host_report 1.60); restart_since() says a machine booted after a job started
 * @version 1.181 - process_site_validations: a status, a reason and detail words per check, each held to its shape
 *                 (SiteValidationsResult; specs/site_validations_report.md WP4)
 * @version 1.180 - host reports keep kernel_event_times_24h (host_report 1.59): when each kind of kernel event
 *                 first and last appeared in the day
 * @version 1.179 - a failed apply_update's message is why the update stopped (APPLY_RESULT stop, or the transcript's last ERROR from an older node)
 * @version 1.178 - sanitise_mail_log_summary: problems (compiled words, a count, two times and a checked name) and queue (counts, an age band, compiled reasons)
 * @version 1.177 - status_settings: check_status's settings (agent 1.149.4), each name held to its shape on arrival
 * @version 1.176 - process_unit_journal keeps a window's two ends and line count and a marker's count, each
 *   held to its kind, and says so when a window was asked of a node whose script is too old to apply one
 * @version 1.175 - upgrade_source_seen answers nothing for a source the agent masked (an address reads <ip>), so a
 *                 same-version run from it is not told to take releases from here
 * @version 1.174 - sanitise_mail_log_summary: own_mail's loopback_submitted, loopback_counts and site_counts (numbers), mail_log_from (a minute time)
 * @version 1.173 - sanitise_mailbox_status: each domain's unmatched word; sanitise_mail_log_summary: own_mail, with a role only from MAIL_LOG_ROLES
 * @version 1.172 - a host report's package_fixes keeps channel_role (host_report 1.57): 'issuer' or 'mirror' on a box
 *                 that takes only its own served copy of the fix channel
 * @version 1.171 - a host report's disk_pool keeps root_keeps_bytes (host_report 1.56): what the root disk keeps free
 *                 beside a bare-metal server's data root
 * @version 1.170 - follow_plane_upgrade_source (agent 1.143.0) is listed, and a same-version apply from another
 *                source points at Take releases from here on the node's Updates tab
 * @version 1.169 - the source is read from the output as stored, the agent's JSON with its slashes escaped
 *                (1.168 never found it, so a rollout still halted)
 * @version 1.168 - a same-version apply from another site than this plane says to point the site's upgrade source here;
 *                the job stays completed (result source_elsewhere), a setting to change, not a failed upgrade
 * @version 1.167 - a host report's security_pending keeps docker_series, a newer Docker release series than the one
 *                 installed (host_report 1.55), as {installed, newest, first_seen} or null
 * @version 1.166 - a host report's parser_jail (host_report 1.54): ok, refused with the launcher's reason, or none
 * @version 1.165 - a host report's conntrack keeps up_seconds, how long the machine has been up (host_report 1.53)
 * @version 1.164 - a host report's services_needing_restart keeps first_seen, when each service was first seen on replaced
 *                 code, carried from the report it replaces (host_report_restart_first_seen): the reboot they owe is timed by it
 * @version 1.163 - process_install_node and process_retire_install_password are gone: a site's server installs itself from
 *                  its first boot (SiteRolloutPayload); disable_root_login retires a provision's password that is retiring
 *                  too, the way an install over SSH by an earlier release has it retired; send_welcome_for_provision()
 * @version 1.162 - sanitise_host_report keeps script_version, the host report script's own version (host_report 1.51)
 * @version 1.161 - a site's code_check keeps omitted and wrong_release_only (host_report 1.49)
 * @version 1.160 - process_log_table_tail keeps older_than_hours, so a window read says which hours it covers
 * @version 1.159 - status_email drops 'active': emails_active is the email lists plugin's campaigns switch, so
 *                 the Email line said Sending is switched off on a site that sends (demona, 2026-11-29)
 * @version 1.158 - check_status's email section (status_email) and mailbox_status's unread_reports
 *                 (mailbox_unread_reports), each value held to its shape (specs/agent_words_outbox_email_window.md WP3, WP4)
 * @version 1.157 - sanitise_host_report keeps conntrack, the connection table's fill (host_report 1.47); null from an
 *                 older node. sanitise_net_health keeps the table's limits and the open connections beside it
 *                 (net_health 1.1), and its verdict says when a full table is mostly entries with nothing open
 * @version 1.156 - sanitise_host_report: hostname, the name the machine runs under (host_report 1.46); null from an older node
 * @version 1.155 - host_report_package_fixes: other_release, the Ubuntu a machine runs when our fixes are not built for it;
 *                 channel_refused, a newer fix channel that did not verify
 * @version 1.154 - sanitise_mail_log_summary: a blocklist refusal's matched word and client_domain, and blocklist_matched counts
 * @version 1.153 - sanitise_mailbox_status: each nameserver's reason, ms, tcp_53 and skipped_after, and each domain's arrival counts;
 *                sanitise_mail_log_summary (specs/mailbox_diagnosis_words.md)
 * @version 1.152 - an apply_update is judged against the release served when the node started it, not one
 *                 published while it ran (which the node never fetched)
 * @version 1.151 - hosted_ai_settings: the AI credit key is blanked from the job row once the node answers
 * @version 1.150 - the ready email to a store on this site goes on the outbox with EmailSender::queue(), about its provision
 * @version 1.149 - quiet_check results: whether anyone is busy, each signal a count or unknown (specs/automatic_reboot_when_quiet.md)
 * @version 1.148 - process_site_log keeps journal, the host converger's 'this host logs it to the journal' answer
 * @version 1.147 - process_unban_address: the jail, the address and how many bans the node lifted
 * @version 1.146 - web_workers keeps apache_modules, the names of the modules Apache loads (web_workers.sh 1.3)
 * @version 1.145 - process_managed_domain_prepare keeps the site's reason (mailbox_inactive) beside its error
 * @version 1.144 - host_report_package_fixes keeps fetch_failed (host_report 1.44)
 * @version 1.143 - host_report_package_fixes keeps the channel serial a machine took (host_report 1.43, package_fixes_automatic WP7)
 * @version 1.142 - process_log_table_tail keeps an error read's kind (agent 1.127.0)
 * @version 1.141 - a container inventory's packages and base_fixes (container_inventory 1.5): what each site runs of the
 *                sources a package fix can cover, and the fixes its base took
 * @version 1.140 - a host report's package_fixes (host_report 1.42; specs/package_fixes_ahead_of_ubuntu.md WP3)
 * @version 1.139 - the ready email of a site on its buyer's own domain names one DNS step, on the sites page (walkthrough Q16)
 * @version 1.138 - the ready email of a site whose domain we registered says to expect the registrar's email (walkthrough Q15)
 * @version 1.137 - the ready email is sent from the site's own default sender when no welcome address is set (a fixed
 *                getjoinery address was refused by dev's provider: every ready email there failed for good)
 * @version 1.136 - reads the paying line through CustomerCloudProvision::local_order_item(), never another store's id (hosting_after_purchase B11)
 * @version 1.135 - the hosted welcome email for a bring-your-own domain names both things left to add: the
 *                  address record, and the email records the sites page lists
 * @version 1.134 - a verified held removal (held_removal) closes the site's mail account and suspension first
 *                (HostedHeldRemoval, hosting_paid_launch B1)
 * @version 1.133 - script_json reads the last JSON line when a script's logged lines come ahead of its answer
 * @version 1.132 - sanitise_mail_test_send: sent with its token, or why it was refused
 * @version 1.131 - sanitise_mailbox_status: the no-domain counts and domain list, or one domain's rows, flags, DNS and send outcomes
 * @version 1.130 - process_site_log_count keeps the scheduled-task log's file names and each log's own coverage
 * @version 1.129 - the welcome email goes into this site's own mail queue when the store is this site, with no API key;
 *                 a remote store with no credentials alerts the operator instead of dropping it (hosting_launch S3 run)
 * @version 1.128 - process_site_create: a new Starter site's install on its host
 * @version 1.127 - status_recovery_key(): root's record of the site's recovery key, reported by check_status
 *                  (agent 1.116.0)
 * @version 1.126 - dns_target_ip() + dns_record_type(), shared with the sites page; the welcome emails name
 *                 an AAAA record for an IPv6 target, and for a hostname target its address or an ALIAS/ANAME
 * @version 1.125 - process_never_do_check counts the alarm and the review list (NeverDoCheck 1.1)
 * @version 1.124 - web_workers keeps the pool's request_terminate_seconds; a limit a model call can outlast is in its verdict
 * @version 1.123 - apply_result() keeps the upgrade's warnings (a role step that left the site on postgres), shown on the job page
 * @version 1.122 - process_log_table_tail keeps an event read's event and hours and its larger row count (agent_event_log_filter.md)
 * @version 1.121 - process_never_do_check: the never-do list folded into its node (NeverDoCheck), the job keeping counts only
 * @version 1.120 - sanitise_v1_census removed with the v1 code (v1_key_retirement WP2); parse_backup_keys_tokens
 *   reads the two kinds only (no x25519, retired count or old epochs); the host report keeps
 *   an X-Wing break-glass box (box_sealed up to 4096 characters, it was cut at 400); relay_status's
 *   transport key is its kind and generation
 * @version 1.119 - v1_census: an unscanned entry may name a column (table.column)
 * @version 1.118 - v1_census: each column's key generations and the chain entries not yet swept
 * @version 1.117 - v1_census (agent 1.103.0): sanitise_v1_census holds each field to its shape; TEMPORARY (v1_key_retirement)
 * @version 1.116 - relay_status carries the map's last push attempt (when, result, reason code)
 * @version 1.115 - relay_status (agent 1.101.0): sanitise_relay_status holds each field to its shape
 * @version 1.114 - an apply_update's target is the release this management node serves (DeploymentHelper::servedVersion);
 *                 a node whose source offered its own version is told the release is unpublished, not that it failed
 * @version 1.113 - process_largest_files: a site's biggest files, each a root, a path, a size and a day, capped
 * @version 1.112 - parse_backup_keys_tokens(): the backup keys' kinds from set_recovery_key.php 2.2 ride the status blob
 * @version 1.111 - process_site_converger: a site container's converger facts and log lines, each held to its kind
 * @version 1.110 - a recovery key report's pub= takes a 1216-byte X-Wing key, and only that is kept on the node
 *                 (specs/post_quantum_sealing.md WP1, reviewer2 B2)
 * @version 1.109 - a host report's data_root_provider_layer (host_report 1.41) is kept, and the machine is told
 *                 the provider's layer this side knows when it differs (DataRootLayers::push_provider_layer);
 *                 data_root_provider_layer asks for the next host report as it ends (B114)
 * @version 1.108 - disable_root_login results (agent 1.95.0): held to the script's shape; a completed run whose sshd
 *                 reads no retires the machine's kept or retire_failed install password, with an event naming who
 *                 asked (specs/implemented/beta_break_glass_root_access.md 5.3)
 * @version 1.107 - host_report's php_workers (host_report 1.39): PHP-FPM's worker ceiling and where it came from,
 *                 the host reserve beside what the rest of the machine holds, and PostgreSQL's settings
 *                 pending a restart, held to its shape (specs/php_fpm_sizing_bare_metal.md WP5)
 * @version 1.106 - net_health and web_workers results (agent 1.93.0, specs/slow_request_diagnosis_words.md): each
 *                 held to its shape with a one-line verdict; kernel_events_24h keeps conntrack_full and syn_flood
 *                 when the node reports them (host_report 1.38)
 * @version 1.105 - a certificate's first issuance sets reverse DNS only for a site on a machine of its own: a
 *                 site in a container answers at its host's shared address, whose reverse DNS is the host's
 * @version 1.104 - process_site_log_count: marker counts, bounded samples and how far back the read reached
 * @version 1.103 - a host report names its machine its host record's own agent where none is (ManagedHost::link_host_node,
 *                  fleet_security_patching B26)
 * @version 1.102 - check_status's dpkg_unfinished (agent 1.90.0): the packages a package run left half done
 *                  (fleet_security_patching B17)
 * @version 1.101 - security_pending carries each package's first_seen and the at-once install (WP6, Q2);
 *                  check_status's php packages carry installed_at
 * @version 1.100 - an install_security_updates result keeps repaired, reloaded and still_on_old_code
 *                  (install_security_updates.sh 1.2; fleet_security_patching WP3)
 * @version 1.99 - check_status's php (agent 1.88.0): the PHP packages and whether each php-fpm runs the binary
 *                 installed; a host report's security_pending and services_needing_restart (host_report 1.37;
 *                 fleet_security_patching WP1)
 * @version 1.98 - process_refresh_site_containers (agent 1.88.0): whether the host's nightly replacement of its
 *                 site containers started, and a host_report queued so the node page shows the run under way;
 *                 a host report's site_refresh.running (host_report 1.36; fleet_security_patching WP4)
 * @version 1.97 - process_install_security_updates (agent 1.87.0): what the machine's updater installed, each package
 *                with its old and new version, and a host_report behind it so the Machine card shows the reboot it asks for
 * @version 1.96 - a site_state_report result (agent 1.86.0) is kept, each field held to its shape and a value
 *                kept only on a plain record; without it the job page never showed the report's card
 * @version 1.95 - a data root's recipient_set_by (host_report 1.35) is kept
 * @version 1.94 - a container inventory's security (container_inventory 1.3); the host report's sites (host_report 1.32), and its sites' filter and capabilities
 *                (host_report 1.33, site_security) are kept; a proven recovery key's public half, when a report carries it and it matches the fingerprint, is
 *                kept on the node (mgn_backup_recovery_public_key): a copy into its owner's account is born sealed to it
 * @version 1.93 - a code check's wrong_release verdict (PackageSignature 1.9) is kept: a manifest of another
 *                release than the code, which IncidentSourceSiteCodeUnverified reports as a mismatch, not tampering
 * @version 1.92 - a host report's site_refresh (host_report 1.31): the nightly replacement of the host's site
 *                containers, its last check and run and each site's hold; a container being replaced keeps replacing
 *                (specs/multi_tenant_host_hardening.md D9)
 * @version 1.91 - a status check that finds the site's database not answering asks for no recovery_key_report: the
 *                report reads the key from that database and could only fail (drs1, data root stopped by hand)
 * @version 1.90 - a served certificate keeps self_signed (host_report 1.30)
 * @version 1.89 - data_root_stopped reads its own stored shape too ('YYYY-MM-DD HH:MM:SS'), so the stored report
 *                read back (IncidentSourceDataRootStopped) names the stop instead of reading as not stopped
 * @version 1.88 - a host report's hardening (host_report 1.29): whether the kernel holds every pinned setting, and
 *                each one it does not; kernel_events_24h keeps kernel_warning (specs/multi_tenant_host_hardening.md
 *                WP1, D7)
 * @version 1.87 - a host report's data_root_stopped (host_report 1.28): when a data root was stopped by hand, and
 *                which services stopped with it; null while it is not (reviewer2 B17 D2)
 * @version 1.86 - a status check's release_trust (agent 1.81.0): the release and statement keys the site and the
 *                agent trust, with the authority over them, by 12-hex name, kept only in that shape; a code
 *                check may name unauthorized_keys (specs/release_key_rotation.md R6)
 * @version 1.85 - a host report's site container answers quiet where its host records the site quiet (host_report
 *                1.27: a dormant copy, a frozen source) and is kept as quiet, not unknown (specs/site_container_engine.md B27)
 * @version 1.84 - a host report's site_engine (host_report 1.26) is kept: podman, docker, none or unknown, null
 *                from an older node, for a copy onto a host to be placed by (specs/site_container_engine.md D9)
 * @version 1.83 - container_inventory keeps 32 mounts a container (a site has 16 volumes), as container_inventory.sh
 *                 1.2 lists, and a list it cuts, by containers or by mounts, says truncated (B65)
 * @version 1.82 - listening_sockets, container_inventory, spam_learning_status and reboot_machine results (agent
 *                 1.76.0); a host report keeps data_root_script and boot_id (host_report 1.23), and a boot id that
 *                 is not the one a reboot_machine job recorded says the machine came back (reboot_seen)
 * @version 1.81 - a data root job that ends (encrypt, decrypt, rekey, migrate, recipient, an enrolment confirmed)
 *                 queues a host report: the node page, the escrow sync and the address swap's check read the
 *                 last one, and the next hourly one left them saying what the machine was before (B62)
 * @version 1.80 - a host report of a plain data root hands it to DataRootEscrowSync::from_plain_report (B55)
 * @version 1.79 - script_text(): a script primitive's own text out of the agent's envelope; a host report's disk_pool keeps the device a data root on a device sits on (host_report 1.22)
 * @version 1.78 - a host report's host_restrictions and each container's code_check (host_report 1.21,
 *                 specs/host_restrictions.md D8) are kept
 * @version 1.77 - a host report's mail_gateway (host_report 1.20) is kept
 * @version 1.76 - process_data_root_enrol; a host report's data_root_encryption (host_report 1.19) is kept
 *                 and handed to DataRootEscrowSync (specs/hosted_data_promise_disk_encryption.md WP2)
 * @version 1.76 - process_repair_release_files: which files were put back, from where, and which remain
 *                 (agent 1.79.0, specs/release_file_repair_by_hash.md)
 * @version 1.75 - a lost apply_update keeps its own message ("what it did is unknown"), never "finished but
 *                 the node is still on X" (reviewer2 F5)
 * @version 1.74 - a host report's disk_pool keeps not_mounted (host_report 1.18): a data root declared and down,
 *                  which the node page tells apart from none
 * @version 1.74 - process_upgrade_preflight, process_restore_release_file (specs/release_file_repair.md)
 * @version 1.73 - process_disk_usage keeps the data root's figures and tree (disk_usage.sh 1.1), or none
 * @version 1.72 - process_run_plugin_installers and process_host_converge go red with the runner's reason when the host's
 *                 data root is not ready and nothing ran (one_data_root WP1, reviewer2 F2)
 * @version 1.71 - process_copy_take_key keeps the run, and when and at which provider the copy read that the backup
 *                 was stored (specs/storage_targets.md F7)
 * @version 1.70 - process_move_to_plane keeps the move's management node, name and fingerprint for the job page
 * @version 1.69 - process_decommission_node stamps mgn_site_removed_time on the victim when the host verifies it gone
 * @version 1.68 - a comment names S3Signer::list() (TargetLister is folded into it)
 * @version 1.68 - process_install_node records the agents' keys the install printed (JoinAutoApproval::record_from_install)
 * @version 1.67 - host reports keep root_ssh (host_report 1.16): root's public keys and fingerprints; only bare keys are carryable
 * @version 1.66 - host reports keep up to 100 site containers and 100 sites' outbound figures
 *                 (HOST_REPORT_MAX_SITES, host_report 1.15), not 20: a multi-tenant host takes 50;
 *                 disk_pool: a Docker host's disk pool (host_report 1.15), its figures or none
 * @version 1.65 - host reports keep the outbound limits' figures while they are off too (what turning them
 *                 on brings back), and each site's set_by (host_report 1.14)
 * @version 1.63 - host reports keep the outbound limits' figures in force (host_report 1.12): the machine's,
 *                 who set them, the web server's user's ceiling and each limited site's
 * @version 1.62 - a site row's held state follows its host (ManagedNode::fold_container_holds): from every host
 *                 report, and from a hold_container result, which also updates the host's last report
 *                 (specs/multi_tenant_docker_hosts.md WP7)
 * @version 1.61 - host reports keep outbound_limits and each container's outbound_dropped (host_report
 *                 1.11, specs/node_outbound_and_transfer.md WP3); host_report_container_rates() adds the
 *                 packets each site's outbound limits dropped between two reports
 * @version 1.60 - process_hold_container: what became of a switch-over's old container; host reports keep a
 *                 container's held mark (host_report 1.10)
 * @version 1.58 - host reports keep reboot_required_since (host_report 1.8): when a pending reboot was
 *                 first asked for, a time only while one is pending (specs/multi_tenant_docker_hosts.md
 *                 WP5 item 7)
 * @version 1.57 - process_remove_site_certificate: what the host removed of a left-over certificate, then a
 *                 status check so its certificate list is current
 * @version 1.56 - process_moved_site_reach: the probe on a switch-over's new server, fetched over the domain
 *                 (MovedSiteCheck::finish_reach)
 * @version 1.55 - host reports keep each site container's figures (host_report 1.7: memory, peak,
 *                 limit, out-of-memory kills, CPU, processes, bytes sent, disk), and
 *                 host_report_container_rates() turns two reports into each container's CPU and
 *                 traffic since the last one (specs/multi_tenant_docker_hosts.md WP1)
 * @version 1.54 - process_moved_site_check folds the host's answer onto the old machine of a switch-over;
 *                 a verified decommission_node records that machine's container gone
 * @version 1.53 - a full backup's success asks the node for its recovery key, so a rotated key is on record at once
 * @version 1.52 - process_copy_look and process_copy_take_key: a copy from backups (site_copy.md WP10)
 * @version 1.51 - process_copy_vouch keeps the frozen source's vouch for its copy; vouch_of() reads it back
 *                 (site_copy.md B44)
 * @version 1.50 - Clone is retired (site_copy.md WP9): process_clone_export_arm and blank_install_clone_key are gone
 * @version 1.49 - process_check_status fills an empty mgn_site_url from the site domain the agent reports
 *                 (ManagedNode::adopt_reported_site_domain; site_copy.md B38)
 * @version 1.48 - sanitise_host_report keeps cpus and an answer of quiet (host_report 1.6)
 * @version 1.47 - site copy WP8: process_copy_import keeps the copy's look path (look_path_of()); process_take_node_id
 *                 records what the copy staged, and complete_take_node_id() makes the row swap only in the answer
 *                 to that result; process_install_node leaves a copy's row in state copy
 * @version 1.46 - recovery_report_window(): a node whose key is not yet proven is asked again after two
 *                 minutes, not six hours, so a key set up on the node is seen at the next status check
 *                 (site_copy.md B33)
 * @version 1.45 - process_copy_export keeps the sealed bundle a source made for its copy; bundle_of() reads it back
 *                 for the copy's import (site_copy.md WP4)
 * @version 1.44 - process_page_probe keeps the node's `error` (a probe that could not run) and fails the
 *                 job with it, where it had recorded a completed job with status 0 and no reason
 * @version 1.43 - process_site_census keeps the census a node counted; census_of() reads it back
 * @version 1.42 - process_decommission_node records what removing the node also did ('also')
 * @version 1.41 - process_check_status fills an empty mgn_web_root from the web root the agent reports
 *                 (ManagedNode::adopt_reported_web_root), before the recovery-key report is considered
 * @version 1.40 - a backup run's BACKUP_BYTES figure is the run's whole size (BackupRunner 1.22)
 * @version 1.39 - specs/agent_recipes_and_vocabulary.md: process_restart_unit / _container, process_run_installer,
 *                 process_file_head, process_schema_probe; sanitise_host_report keeps sshd's widened
 *                 settings, answers, served_certificates and containers (absent = not reported).
 * @version 1.38 - sanitise_host_report carries os: the distribution, version and codename, and the
 *                release upgrade the node's own daily check last offered with when it checked
 * @version 1.37 - backup_run: the BACKUP_KEEP_DAYS line stamps mgn_backup_keep_days, the site's own
 *                retention window the fleet pass prunes by
 * @version 1.36 - process_if_due(): the one rule for folding a single finished job (terminal, handled type,
 *                unprocessed, live node), used by the agent channel as a result arrives and by the job page;
 *                TERMINAL_STATUSES names completed and failed once
 * @version 1.35 - process_reset_failed_unit: the unit's state before and after, and a host_report
 *                queued behind a reset the node accepted, so the Host card re-measures rather than
 *                showing the cleared unit until the next report
 * @version 1.34 - parse_backup_run_verdict reads BACKUP_LEVEL / BACKUP_BYTES and process_backup_run
 *                stores them in mjb_result (level, bytes)
 * @version 1.33 - restore_objects: process_restore_objects records the node's answer (a survey's names,
 *                 a page's counts) and issues the next job of the loop through FleetObjectRestore;
 *                 process_restore_chain starts that loop in missing mode as the chain restore's last
 *                 step (specs/implemented/backup_offloaded_files.md § Restore)
 * @version 1.32 - the hosted welcome email carries the A-record instruction when the buyer brought their
 *                 own domain (no registration row for the order), and says there is nothing to add only
 *                 when this plane registered the name (specs/managed_hosting_phase1_purchase.md §14)
 * @version 1.32 - process_unit_journal and process_disk_usage: the two observe words of
 *                 specs/disk_headroom_and_unit_diagnosis.md land as bounded results the job page
 *                 renders; sanitise_host_report carries avail_bytes, inodes_used_pct and the three
 *                 kernel-event counts
 * @version 1.31 - process_site_log and process_log_table_tail record a log word's envelope as the job's
 *                 result, bounded on intake, so the job page renders the excerpt (specs/agent_log_access.md)
 * @version 1.30 - a status check on a node that hosts no site (ManagedNode::hosts_site) queues no
 *                 recovery_key_report: the host has no key to report, the bundle does not carry the
 *                 reporting script, and the refusal read as a tampered file (docker-prod, 2026-09-15)
 * @version 1.29 - process_host_converge reads a host_converge job's transcript the way
 *                 process_run_plugin_installers reads the full run: host_housekeeping.sh: ok is green,
 *                 a WARNING, a refusal, a lock it never got or silence is red with the reason; a
 *                 completed run queues one host_report so the Host card shows the machine after it
 * @version 1.29 - process_verify_backup carries the offloaded-files counters of the contract (objects,
 *                 object_bytes, objects_sampled) into the job's result, beside the rest
 * @version 1.28 - process_host_report stores a host_report job's object in mgn_last_host_report with
 *                 mgn_last_host_report_time, after sanitise_host_report caps it on intake: every key
 *                 present, every list and string bounded, anything unreadable the string unknown.
 *                 Its own column, not the status fold: check_status is the site, this is the machine
 * @version 1.27 - the status fold adopts a verify the node reports in its own backup summary
 *                 (adopt_reported_verify) when it is newer than the stamp this plane holds
 * @version 1.26 - process_verify_backup reads a verify_backup job's VERIFY_* lines and stamps the
 *                 node's mgn_backup_verify_* columns (a skip records its reason and leaves the time
 *                 alone); parse_verify_backup_result is the pure half, for the fold test
 * @version 1.25 - a primitive status check on a node whose recovery-key state was never measured
 *                 queues the recovery_key_report job, not only one whose state was carried forward
 * @version 1.24 - parse_check_status_ssh_output reads the Swap: line of free -m it always
 *                 received (swap_total_mb, swap_used_mb), so a node's swap pressure is a
 *                 recorded fact and not a guess (specs/vault_exposure_quick_fixes.md Q5)
 * @version 1.23 - process_apply_update keeps the node's own refusal or failure reason instead of
 *                 replacing it with the version verdict; the probe only confirms the version
 *                 did not move.
 * @version 1.23 - backup_run: a BACKUP_WARNING line (a full a tenth the size of the last one) stamps
 *                 the node's outcome 'warning' and carries the text, so the fleet card says it
 * @version 1.22 - process_retire_install_password records whether the machine retired its install
 *                 password; the provision pipeline reads the job's status and erases the password
 * @version 1.21 - process_backup_run stamps a run with no BACKUP_TIME at the job's own completion
 *                 time, never at the moment the sweep happened to read it, and records the node's
 *                 refusal reason as the run's message so the health card can repeat it
 * @version 1.20 - SSH is one bootstrap (specs/ssh_single_bootstrap.md): process_provision_ssl and
 *                 process_discover_nodes are gone with their builders; process_provision_certificate
 *                 stamps the node the job was FOR (for_node_id — a container's certificate is issued
 *                 on its host); process_install_node leaves a bare host's SSL state alone;
 *                 process_clone_export_arm and process_fleet_enroll blank the secret the job carried
 * @version 1.19 - process_decommission_node reads the primitive envelope first and finalizes the
 *                 VICTIM named in the job params — the job's subject is now the HOST that ran the
 *                 teardown (docker_host_agent.md)
 * @version 1.18 - process_backup_database and process_backup_project are gone with their
 *                 builders; backup_run is the one backup result that stamps a node
 * @version 1.17 - the managed-domain pair: process_managed_domain_prepare reads the node's mail plan
 *                 off the job, and process_managed_domain_notice puts the type in the sweep
 * @version 1.16 - process_backup_run unwraps the primitive/API JSON envelope before parsing BACKUP_RESULT,
 *                 so a backup that ran over the primitive transport is stamped by its real verdict instead
 *                 of reading as failed fleet-wide (the /m anchors missed the envelope's escaped newlines)
 * @version 1.15 - the agent SSL chain reports what it did rather than that it ran: provision_certificate
 *                 is classified from its output (setup_ssl.sh exits 0 whether or not it issued anything),
 *                 and the probe place/clear results are recorded, with a replaced token logged
 * @version 1.14 - one fold path for node status, with per-key provenance: every writer records which
 *                 transport measured each key and when, unmeasured keys carry with their ORIGINAL
 *                 measured time, and a key nothing has measured for 30 days is dropped. Adds the
 *                 run_plugin_installers and restart_agent handlers, and dedupes the recovery_key_report
 *                 job a primitive status check queues
 * @version 1.13 - records which backup recovery key each node holds, and queues a push to any node
 *                 the status check finds with an empty slot
 * @version 1.12 - process_decommission_node: soft-delete the node only on a verified host teardown
 *                 (escrow rows + job history preserved); leave it intact on any failure
 * @version 1.11 - every terminal job records a result (sweep never re-processes); CF SSL gated on
 *                 CF_ROUTING_VERIFIED (no rDNS on the CF path); escrow reconcile matches ANY row;
 *                 install records the ACTUAL published container port (CONTAINER_PORT readback)
 * @version 1.11 - the relay job handlers are gone (specs/relay_without_a_shell.md WP4): a relay
 *                 registers itself through its birth report, never through a job
 * @version 1.11 - the hosted tier's two settings writers: process_hosted_mail_settings blanks the
 *                 SMTP password once the node has answered, process_hosted_plan_notice puts the
 *                 banner job in the sweep so it is not re-filed every tick
 * @version 1.10 - processable_types() drives the dashboard sweep (P-17: relay/ssl/backup results no longer skipped)
 */

require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));

class JobResultProcessor {

	/**
	 * The terminal statuses a result is folded for. A failed job carries a
	 * result too — a verify or a backup that failed is exactly what the node
	 * card must say — and a node's refusal is recorded as 'failed'.
	 */
	const TERMINAL_STATUSES = ['completed', 'failed'];

	/**
	 * Every job type this processor can reconcile — i.e. each type with a
	 * process_<type> handler. The dashboard sweep derives its list from this so
	 * an unwatched terminal job of ANY handled type (SSL, backups, …) is
	 * reconciled, not just a hardcoded few (P-17).
	 */
	public static function processable_types(): array {
		$types = [];
		foreach ((new ReflectionClass(self::class))->getMethods() as $m) {
			if ($m->isStatic() && strpos($m->getName(), 'process_') === 0) {
				$types[] = substr($m->getName(), strlen('process_'));
			}
		}
		return $types;
	}

	/** Where the per-key provenance lives, inside the status blob itself. */
	const STATUS_META_KEY = 'status_meta';

	/** The derived display list: which keys this blob inherited rather than measured. */
	const STATUS_CARRIED_KEY = 'status_carried_keys';

	/** The provenance entry describing the fold itself rather than any one key. */
	const STATUS_FOLD_KEY = '_fold';

	/** Since when a node's recovery key and root's record of it have disagreed; absent while they agree. */
	const RECOVERY_KEY_WRONG_SINCE = 'recovery_key_wrong_since';

	/** Provenance for a key that predates provenance — measured at an unknown time. */
	const STATUS_TRANSPORT_LEGACY = 'legacy';

	/** A key nothing has measured for this long is dropped rather than carried forever. */
	const STATUS_MAX_UNMEASURED_DAYS = 30;

	/** Past this age, a reading is too old to colour a health badge with. */
	const STATUS_STALE_AFTER_SECONDS = 21600; // 6 hours

	/**
	 * Fold a freshly measured set of node facts into the ones already stored.
	 *
	 * EVERY writer of mgn_last_status_data comes through here. There are four —
	 * a check_status job (agent primitive, API envelope or SSH text), the
	 * dashboard's synchronous API refresh, the recovery-key report, and the
	 * dashboard refresh button's HTTP fallback, which learns only a version — and
	 * before this they disagreed about what a missing key meant. The job path
	 * carried absent keys forward; the API refresh replaced the whole blob. So
	 * the same node's facts survived or were deleted depending on which writer
	 * happened to run last, and nothing recorded which transport had measured
	 * what.
	 *
	 * The rule is that transports answer different questions, so an absent key
	 * means "this transport did not measure it" and never "the node stopped
	 * having one". The agent can read /etc/letsencrypt, which the API (running
	 * as the web user) cannot; the API can call BackupRecoveryKey::key_report(),
	 * which the agent has no way to invoke.
	 *
	 * Carrying alone is not enough, because a carried value keeps looking current
	 * forever. So each key carries a stamp beside it:
	 *
	 *   status_meta: {
	 *     "<key>":  {"t": "<transport>", "m": "<UTC time it was measured>"},
	 *     "<key>":  {"t": "legacy", "m": null, "s": "<UTC time this fold first saw it>"},
	 *     "_fold":  {"t": "<transport>", "m": "<UTC time of this fold>"}
	 *   }
	 *
	 * A writer stamps only the keys it actually measured. A carried key keeps its
	 * ORIGINAL stamp, so its age is the age of the measurement, not of the carry.
	 * 'legacy' is the honest answer for a key inherited from a blob written before
	 * provenance existed: we know we hold the value and not when it was taken, so
	 * `m` is null and readers treat its age as unknowable rather than fresh. `s`
	 * starts its expiry clock, which is the only thing about it we can date.
	 *
	 * Ageing is what retires a key the fleet no longer measures. `databases` was
	 * superseded by `db_list` and five ssl_* fields were replaced by the
	 * certificate enumeration, and every one of them sat in all nine nodes' blobs
	 * indefinitely because carry-forward has no expiry of its own.
	 *
	 * @param string|array|null $previous      the stored blob (raw JSON or decoded)
	 * @param array             $measured      what THIS writer actually measured
	 * @param string            $transport     'primitive' | 'api' | 'ssh'
	 * @param string|null       $measured_time UTC 'Y-m-d H:i:s'; defaults to now
	 * @return array the blob to store
	 */
	public static function fold_status_data($previous, array $measured, $transport, $measured_time = null) {
		$now       = $measured_time ?: gmdate('Y-m-d H:i:s');
		$transport = (string)$transport;

		if (is_string($previous)) {
			$previous = json_decode($previous, true);
		}
		if (!is_array($previous)) {
			$previous = [];
		}

		$meta = [];
		if (isset($previous[self::STATUS_META_KEY]) && is_array($previous[self::STATUS_META_KEY])) {
			$meta = $previous[self::STATUS_META_KEY];
		}
		// The fold owns these two; they are never data and never carried as data.
		unset($previous[self::STATUS_META_KEY], $previous[self::STATUS_CARRIED_KEY]);
		unset($measured[self::STATUS_META_KEY], $measured[self::STATUS_CARRIED_KEY]);
		// The site's email settings (check_status, agent 1.139.0), held to their
		// shapes here because every writer comes through here; a value of any
		// other shape is dropped, and an email section of no shape at all is not kept.
		if (array_key_exists('email', $measured)) {
			$measured['email'] = self::status_email($measured['email']);
			if ($measured['email'] === null) {
				unset($measured['email']);
			}
		}

		// The site's own settings (check_status, agent 1.149.4), the same way:
		// each listed name in its shape, nothing else. A theme's name is
		// checked against the themes of the same answer.
		if (array_key_exists('settings', $measured)) {
			$measured['settings'] = self::status_settings($measured['settings'], $measured['themes'] ?? null);
			if ($measured['settings'] === null) {
				unset($measured['settings']);
			}
		}

		// Since when root's record of the recovery key and the site's own have
		// disagreed, or the record could not be read: kept here from one check to
		// the next, never taken from a node (IncidentSourceRecoveryKeyChanged).
		unset($measured[self::RECOVERY_KEY_WRONG_SINCE]);
		if (array_key_exists('recovery_key', $measured)) {
			$rk = self::status_recovery_key($measured['recovery_key']);
			if ($rk !== null && ($rk['unusable'] || $rk['matches'] === false)) {
				$measured[self::RECOVERY_KEY_WRONG_SINCE] = $previous[self::RECOVERY_KEY_WRONG_SINCE] ?? $now;
			}
			unset($previous[self::RECOVERY_KEY_WRONG_SINCE]);
		}

		$folded   = $measured;
		$new_meta = [];
		foreach ($measured as $key => $ignored) {
			$new_meta[$key] = ['t' => $transport, 'm' => $now];
		}

		// DB times are ISO-formatted UTC, so string comparison is the ordering.
		$cutoff = gmdate('Y-m-d H:i:s',
			strtotime($now . ' UTC') - (self::STATUS_MAX_UNMEASURED_DAYS * 86400));

		foreach ($previous as $key => $value) {
			if (array_key_exists($key, $folded)) {
				continue; // measured this time; the fresh stamp stands
			}
			$stamp = (isset($meta[$key]) && is_array($meta[$key]) && array_key_exists('m', $meta[$key]))
				? $meta[$key]
				: ['t' => self::STATUS_TRANSPORT_LEGACY, 'm' => null, 's' => $now];

			// Age from the measurement when we have one, from first sight when we
			// do not. Either way the clock is running, so a key the fleet has
			// stopped measuring leaves rather than becoming permanent furniture.
			$age_from = $stamp['m'] ?: ($stamp['s'] ?? $now);
			if ((string)$age_from < $cutoff) {
				continue;
			}
			$folded[$key]   = $value;
			$new_meta[$key] = $stamp;
		}

		$carried = [];
		foreach ($new_meta as $key => $stamp) {
			if (($stamp['m'] ?? null) !== $now) {
				$carried[] = $key;
			}
		}
		sort($carried);

		$new_meta[self::STATUS_FOLD_KEY] = ['t' => $transport, 'm' => $now];
		$folded[self::STATUS_META_KEY]   = $new_meta;
		if ($carried) {
			$folded[self::STATUS_CARRIED_KEY] = $carried;
		}
		return $folded;
	}

	/** The provenance map out of a status blob, or an empty one. */
	public static function status_meta($status) {
		if (is_string($status)) {
			$status = json_decode($status, true);
		}
		if (!is_array($status) || !isset($status[self::STATUS_META_KEY])
				|| !is_array($status[self::STATUS_META_KEY])) {
			return [];
		}
		return $status[self::STATUS_META_KEY];
	}

	/**
	 * When anything in this blob was last actually measured, or null.
	 *
	 * This is the honest answer to "last checked". mgn_last_status_check answers
	 * a different question — when a check last RAN — and a check that reached the
	 * node and read nothing off it stamps that column while measuring nothing.
	 * The fold stamp (_fold) is excluded for the same reason: a fold that folded
	 * an empty measurement is not a measurement.
	 */
	public static function status_last_measured($status) {
		$newest = null;
		foreach (self::status_meta($status) as $key => $stamp) {
			if ($key === self::STATUS_FOLD_KEY || !is_array($stamp)) {
				continue;
			}
			$m = $stamp['m'] ?? null;
			if ($m && ($newest === null || (string)$m > $newest)) {
				$newest = (string)$m;
			}
		}
		return $newest;
	}

	/**
	 * How old, in seconds, the OLDEST of the named readings is — or null when
	 * that cannot be known.
	 *
	 * Oldest rather than newest because a reader that draws one conclusion from
	 * several figures is only as current as its stalest input: a health badge
	 * computed from disk, postgres and load is not fresh because the load number
	 * is. Null is returned when any named key is present without a measurement
	 * stamp (a legacy carry), and that is not the same as "no data" — it means we
	 * hold a figure and cannot date it, which a caller must not render as fresh.
	 */
	public static function status_age_seconds($status, array $keys) {
		if (is_string($status)) {
			$status = json_decode($status, true);
		}
		if (!is_array($status)) {
			return null;
		}
		$meta   = self::status_meta($status);
		$oldest = null;
		foreach ($keys as $key) {
			if (!array_key_exists($key, $status)) {
				continue;
			}
			$m = (isset($meta[$key]) && is_array($meta[$key])) ? ($meta[$key]['m'] ?? null) : null;
			if (!$m) {
				return null;
			}
			if ($oldest === null || (string)$m < $oldest) {
				$oldest = (string)$m;
			}
		}
		if ($oldest === null) {
			return null;
		}
		return max(0, time() - strtotime($oldest . ' UTC'));
	}

	/**
	 * Are the named readings too old to draw a health conclusion from?
	 *
	 * True also when their age cannot be established, which is the case that used
	 * to read as green: a figure of unknown age is not a figure you may colour a
	 * badge with.
	 */
	public static function status_figures_are_stale($status, array $keys) {
		$age = self::status_age_seconds($status, $keys);
		return ($age === null) || ($age > self::STATUS_STALE_AFTER_SECONDS);
	}

	/**
	 * Fold a job's result if it is due: terminal, of a type this processor
	 * handles, not yet processed (no mjb_result), and on a node that has not
	 * been removed. The one rule every caller that meets a single finished
	 * job uses — the agent channel as a result arrives, and the job page — and
	 * the same rule the dashboard sweep applies as a query over all of them.
	 *
	 * @return bool whether it was processed
	 */
	public static function process_if_due($job) {
		if (!in_array((string)$job->get('mjb_status'), self::TERMINAL_STATUSES, true)) { return false; }
		if (!in_array((string)$job->get('mjb_job_type'), self::processable_types(), true)) { return false; }
		if ($job->get('mjb_result')) { return false; }
		$node_id = $job->get('mjb_mgn_managed_node_id');
		if ($node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
			} catch (Exception $e) {
				return false;
			}
			if ($node->get('mgn_delete_time')) { return false; }
		}
		self::process($job);
		return true;
	}

	/**
	 * Process a finished job. Dispatches to the type-specific handler if one exists.
	 */
	public static function process($job) {
		$type = $job->get('mjb_job_type');
		$method = 'process_' . $type;
		if (!method_exists(self::class, $method)) {
			return;
		}
		// The Go agent marks jobs completed by writing the DB directly, so result
		// processing runs lazily on the first PHP view of the finished job — often
		// a GET (job detail page, status poll). These writes are server-side
		// reconciliation, not something a user asked a link for.
		SystemBase::server_initiated_write(function () use ($job, $method) {
			try {
				self::$method($job);
			} catch (Throwable $e) {
				self::note_not_recorded($job, $e->getMessage());
				throw $e;
			}
			self::note_not_recorded($job, null);   // what an earlier try noted
			// Sweep invariant: a terminal job must never leave processing without
			// a recorded result — the dashboard sweep keys on mjb_result IS NULL
			// and would re-process it on every render, forever. Handlers record
			// their own richer shapes; this backstop covers every path that
			// returns without recording.
			if (in_array($job->get('mjb_status'), self::TERMINAL_STATUSES, true)
				&& !$job->get('mjb_result')) {
				$job->set('mjb_result', json_encode(['status' => (string)$job->get('mjb_status')]));
				$job->save();
			}
		});
	}

	/** How the job page's error starts when what the job reported could not be stored. */
	const NOT_RECORDED = 'What this job reported was not recorded: ';

	/**
	 * The reason on the job's own page, after any error of the job's own; null
	 * takes it away again. The job otherwise reads as finished. Its result
	 * stays empty, so the next look tries again. Written to that one column:
	 * whatever refused the result must not refuse this.
	 */
	private static function note_not_recorded($job, ?string $why): void {
		$had = (string)$job->get('mjb_error_message');
		$own = rtrim(explode(self::NOT_RECORDED, $had, 2)[0]);
		$now = $why === null ? $own : ltrim($own . "\n" . self::NOT_RECORDED . $why);
		if ($now === $had) {
			return;
		}
		try {
			ManagementJob::updateColumns((int)$job->key, array('mjb_error_message' => $now === '' ? null : $now));
			$job->set('mjb_error_message', $now === '' ? null : $now);
		} catch (Throwable $e) {
			error_log('JobResultProcessor: job ' . $job->key . ' could not be marked: ' . $e->getMessage());
		}
	}

	/**
	 * Parse check_status output into structured data and update the node record.
	 *
	 * Handles both transports:
	 *   - API path: output is a JSON envelope {api_version,data:{...}} — extract data.
	 *   - SSH path: output is concatenated command output — parse with regexes.
	 *
	 * SSL detection uses two paths:
	 *   1. SSH cert token: Let's Encrypt cert file found on disk → 'letsencrypt'
	 *   2. HTTPS probe fallback: curl HEAD to https://domain/ — catches Cloudflare/edge SSL
	 * The API path implicitly proves HTTPS works (no separate probe needed; handled in
	 * fetch_status_via_api). For job-based API output, we probe explicitly here.
	 */
	private static function process_check_status($job) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));

		$output = $job->get('mjb_output') ?: '';

		$api_data = self::extract_api_envelope_data($output);
		if (is_array($api_data) && !empty($api_data)) {
			$result = $api_data;
		} else {
			$result = self::parse_check_status_ssh_output($output);
		}
		// The release keys the site and the agent trust: kept only in its own
		// shape, as the dashboard reads it (specs/release_key_rotation.md R6).
		if (array_key_exists('release_trust', $result)) {
			$result['release_trust'] = self::status_release_trust($result['release_trust']);
		}
		// Root's record of the site's recovery key beside the site's own key
		// (agent 1.116.0), by fingerprint only.
		if (array_key_exists('recovery_key', $result)) {
			$result['recovery_key'] = self::status_recovery_key($result['recovery_key']);
		}
		// The PHP it runs, and whether old code still serves (agent 1.88.0).
		if (array_key_exists('php', $result)) {
			$result['php'] = self::status_php($result['php']);
		}
		// The packages a package run left half done (agent 1.90.0, B17).
		if (array_key_exists('dpkg_unfinished', $result)) {
			$result['dpkg_unfinished'] = self::status_dpkg_unfinished($result['dpkg_unfinished']);
		}
		$version     = $result['joinery_version'] ?? null;
		$is_api_path = ($api_data !== null);

		// Load node early — needed for HTTPS probe (mgn_site_url, mgn_tls_insecure)
		$node_id = $job->get('mjb_mgn_managed_node_id');
		$node    = null;
		if ($node_id) {
			try { $node = new ManagedNode($node_id, TRUE); } catch (Exception $e) {}
		}

		// SSL detection
		$ssl_token     = self::parse_ssl_tokens($output);
		$ssl_new_state = null;  // null = no explicit state change from detection

		// The agent enumerates every certificate lineage on the node rather than
		// answering about one name the plane chose. Matching the node's expected
		// host against what it reported happens HERE, so the node stays ignorant
		// of what this plane believes it is called.
		//
		// Folded into the same token shape the SSH step produced, deliberately:
		// the branch below already does the right thing with "no certificate" —
		// it falls through to an HTTPS probe, which is what catches a
		// Cloudflare-terminated site that has no origin certificate at all and is
		// perfectly healthy. A zero from the node must never short-circuit that.
		if ($ssl_token === null && $node) {
			$ssl_token = self::ssl_token_from_certificates($result, $node);
			if ($ssl_token !== null) {
				// Lets a view tell "the node looked and found none" apart from
				// "this transport cannot see certificates". They are not the same
				// fact, and rendering the second as the first reads as a node
				// that lost its certificate.
				$result['ssl_source'] = 'node_enumeration';
			}
		}

		if ($ssl_token !== null) {
			// SSH path: explicit cert check result from the job steps
			$result['ssl_domain']   = $ssl_token['domain'];
			$result['ssl_le_cert']  = $ssl_token['found'];
			if ($ssl_token['found']) {
				$result['ssl_state']            = 'active';
				$result['ssl_detection_method'] = 'letsencrypt';
				$ssl_new_state = 'active';
				if (!empty($ssl_token['expiry_raw'])) {
					$result['ssl_expiry_raw'] = $ssl_token['expiry_raw'];
					$ts = strtotime($ssl_token['expiry_raw']);
					if ($ts) $result['ssl_expiry_ts'] = $ts;
				}
			} else {
				// No LE cert on disk — probe HTTPS to catch Cloudflare / other edge SSL
				$probe = JobCommandBuilder::probe_https($ssl_token['domain']);
				$result['ssl_https_probe'] = $probe['ok'];
				if ($probe['ok']) {
					$result['ssl_state']            = 'active';
					$result['ssl_detection_method'] = 'https_probe';
					$ssl_new_state = 'active';
				} else {
					$result['ssl_state'] = null;
				}
			}
		} elseif ($is_api_path && $node) {
			// API path: the Go agent called the API via HTTPS; probe to confirm valid cert
			$domain = parse_url($node->get('mgn_site_url') ?: '', PHP_URL_HOST) ?: '';
			if ($domain && !filter_var($domain, FILTER_VALIDATE_IP)
					&& $domain !== 'localhost' && !$node->get('mgn_tls_insecure')) {
				$probe = JobCommandBuilder::probe_https($domain);
				$result['ssl_https_probe'] = $probe['ok'];
				if ($probe['ok']) {
					$result['ssl_state']            = 'active';
					$result['ssl_domain']           = $domain;
					$result['ssl_detection_method'] = 'https_probe';
					$ssl_new_state = 'active';
				}
			}
		}

		if ($node) {
			$prev_ssl_state = $node->get('mgn_ssl_state');
			$node->set('mgn_last_status_check', gmdate('Y-m-d H:i:s'));

			// Fold what this report measured into what the node already carried.
			// fold_status_data owns the carry-forward rule and stamps each key
			// with the transport that measured it, so a later reader can date a
			// figure instead of assuming the whole blob is as fresh as the check
			// that last touched it.
			//
			// Naming the transport honestly matters here: a primitive check_status
			// arrives in the same envelope shape as an API one, and they do NOT
			// measure the same things. backup_recovery_state comes only from the
			// API/SSH path — RecoveryKeyFleet gates every backup on it — so a
			// primitive check that claimed to have measured it would let the next
			// fold treat a stale answer as current.
			$transport = $job->isPrimitiveJob() ? 'primitive' : ($is_api_path ? 'api' : 'ssh');
			$folded    = self::fold_status_data($node->get('mgn_last_status_data'), $result, $transport);

			$node->set('mgn_last_status_data', json_encode($folded));
			if ($version) {
				$node->set('mgn_joinery_version', $version);
			}
			// A node made without a web root (a join from an agent before 1.44.0)
			// hosts no site until one is recorded; the agent's own report fills
			// it. Before the save, so the recovery-key report below is asked of
			// a node that now hosts a site.
			ManagedNode::adopt_reported_web_root($node, $result['web_root'] ?? null, 'status check');
			// Likewise its site address: a node that joined on its own has none,
			// and uptime checks and site copies need one.
			ManagedNode::adopt_reported_site_domain($node, $result['site_domain'] ?? null, 'status check');
			if ($ssl_new_state !== null) {
				$node->set('mgn_ssl_state', $ssl_new_state);
			} elseif ($ssl_token !== null && !$ssl_token['found']) {
				// SSH cert missing AND HTTPS probe failed — cert disappeared from active node
				if ($node->get('mgn_ssl_state') === 'active') {
					$node->set('mgn_ssl_state', 'failed');
				}
			}
			// Which recovery key the node is holding. Recorded even when it is
			// not ours: the fleet view has to be able to show that a node is
			// carrying a key the management node did not put there, because that
			// is the one case the push deliberately walks away from.
			if (isset($folded['backup_recovery_state'])) {
				$node->set('mgn_backup_recovery_fpr', (string)($folded['backup_recovery_fpr'] ?? ''));
				$node->set('mgn_backup_recovery_public_key', self::recovery_public_key_of($folded));
			}

			// What the node says about MY backups of it. The node's history is the
			// authority — it is the only record that includes runs which failed —
			// so a status check refreshes the fleet's copy from it rather than
			// trusting what the last job happened to stamp. The site's own profile
			// travels in the same payload and is kept as information, never
			// promoted into a fleet problem.
			if (isset($folded['backups']['manager'])) {
				$mgr = $folded['backups']['manager'];
				self::adopt_reported_backup($node, $mgr);
				// A verify the node ran itself (its own scheduled task, or its
				// own Backups page) is as much a proof as one dispatched from
				// here, and the node's history row is the authority either way.
				self::adopt_reported_verify($node, $mgr);
			}
			$node->save();

			// If backup_recovery_state was INHERITED rather than measured, ask
			// the node for it now.
			//
			// The primitive transport cannot produce that field — it comes from
			// BackupRecoveryKey::key_report(), PHP the agent cannot call — and
			// every backup of this node is gated on it. Carrying it forward stops
			// a primitive status check from deleting the answer, but carried is
			// not measured: a node whose recovery key genuinely changed would go
			// unnoticed for as long as only primitives ran. So a primitive status
			// check schedules the one small observe job that CAN measure it, and
			// the answer is fresh again by the time anything reads it.
			//
			// Queued rather than done inline because measuring it means running a
			// script on the node, which is a job, not a page render.
			//
			// Asked for at most once per window (recovery_report_window()), and
			// never beside a report already queued or running. Every primitive
			// status check carries backup_recovery_state forward, so every one of
			// them wants this job; the fleet status sweep runs them together and
			// on 08-28 that queued 33 identical reports across nine nodes inside a
			// minute.
			//
			// A node that has NEVER had it measured wants the job just as much:
			// nothing is carried because there is nothing to carry from, and the
			// backup gate reads that as "awaiting its recovery key" forever. The
			// plane's own node, paired after the API/SSH path retired, was
			// skipped by every fleet backup pass this way (2026-09-13).
			//
			// Never asked of a node that hosts no site. The Docker host is a
			// machine in the fleet, not a site on one: it has no recovery key,
			// its agent runs scripts from the support bundle, and the bundle
			// does not carry set_recovery_key.php. Asking got a manifest
			// refusal that the trust classifier read as a file that fails its
			// release, and the host showed as tampered with (2026-09-15). The
			// recovery-key page already reports such a node as not applicable;
			// this is the same test.
			//
			// Nor while this check found the site's database not answering. The
			// report reads the key from that database, so it could only fail;
			// the first check after the database is back asks, since the state
			// is still unmeasured then (a data root stopped by hand, drs1
			// 2026-10-17).
			if ($node->hosts_site()
					&& self::database_answering($result)
					&& self::wants_recovery_key_report($folded)
					&& JobCommandBuilder::has_primitive($node, 'recovery_key_report')
					&& !ManagementJob::activeOrRecentForNode($node->key, 'recovery_key_report',
						self::recovery_report_window($folded))) {
				try {
					$built = JobCommandBuilder::build_recovery_key_report($node);
					ManagementJob::createFromBuild($node->key, 'recovery_key_report', $built, null,
						$job->get('mjb_created_by'));
				} catch (Exception $e) {
					// Not being able to ask is not a reason to fail the status
					// check that just succeeded.
				}
			}

			// An empty slot is REPORTED and nothing else. That slot holds the key
			// for the site's own backups, and its custodian is whoever
			// administers the site — filling it from here would make this management
			// node the holder of the private half of a key the site believes is
			// its own. A management node's own backups of this node need nothing in
			// it: the manager profile carries its key with each run.
			// The first confirmation of an active cert doubles as the
			// reverse-DNS moment for cloud-born nodes: the domain has just
			// proven it resolves to this box, which is the provider's
			// precondition for accepting it as rDNS. Best-effort and
			// transition-only — a stale grant or manual node leaves the PTR
			// to the mailbox Setup tab checklist, and a later custom PTR is
			// never overwritten by routine status checks.
			// Not for a site in a container: its address is its host's, shared.
			if ($ssl_new_state === 'active' && $prev_ssl_state !== 'active'
					&& trim((string)$node->get('mgn_container_name')) === '') {
				$rdns_domain = $folded['ssl_domain']
					?? (parse_url($node->get('mgn_site_url') ?: '', PHP_URL_HOST) ?: '');
				if ($rdns_domain && !filter_var($rdns_domain, FILTER_VALIDATE_IP)) {
					require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeReverseDns.php'));
					$result['rdns_attempt'] = NodeReverseDns::setQuietly($node, $rdns_domain);
				}
			}
		}

		// What THIS job measured, which is not what the node now holds — the node
		// carries the fold, this carries the reading. A job result that repeated
		// the inherited keys read as a job that had measured them.
		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/** Two start times this close are one backup run. A second run sent this soon still says its own outcome, by its own job. */
	const SAME_RUN_SECONDS = 60;

	/**
	 * Stamp the last backup the node reported in its status summary onto the
	 * node, when it started later than the one held. The summary is measured
	 * by one transport and carried by the others for days (fold_status_data),
	 * so it may be older than a job result already stamped; and a run held as
	 * 'warning' is reported as a plain success, which is no news about it.
	 * A run still in flight reports 'running', neither success nor failure
	 * yet, and keeps the stamp held. Pure over the node object.
	 *
	 * The time names the run. A node's BACKUP_TIME line and its status give the
	 * same time for one run, but a node that reads the line's time off its own
	 * clock before it writes the run down reports it up to seconds later in its
	 * status, so one that started within SAME_RUN_SECONDS of the run held is
	 * that run.
	 *
	 * @return bool whether anything was stamped
	 */
	public static function adopt_reported_backup($node, array $summary): bool {
		$outcome = (string)($summary['last_outcome'] ?? '');
		$reported = strtotime(trim((string)($summary['last_run'] ?? '')) . ' UTC');
		if (trim((string)($summary['last_run'] ?? '')) === '' || $reported === false || $outcome === 'running') {
			return false;
		}
		$held_raw = trim((string)$node->get('mgn_last_backup_time'));
		$held = ($held_raw !== '') ? strtotime($held_raw . ' UTC') : false;
		if ($held !== false && $reported <= $held + self::SAME_RUN_SECONDS) {
			return false;
		}
		$node->set('mgn_last_backup_time', gmdate('Y-m-d H:i:s', $reported));
		$node->set('mgn_last_backup_outcome', ($outcome === 'success') ? 'success' : 'failed');
		return true;
	}

	/**
	 * Stamp a verify the node reported in its status summary onto the node's
	 * mgn_backup_verify_* columns, when it is newer than the stamp held.
	 * Pure over the node object, so the fold test can pin it.
	 *
	 * @return bool whether anything was stamped
	 */
	public static function adopt_reported_verify($node, array $summary): bool {
		$time = trim((string)($summary['last_verify_time'] ?? ''));
		$outcome = (string)($summary['last_verify_outcome'] ?? '');
		if ($time === '' || !in_array($outcome, ['pass', 'fail'], true)) {
			return false;
		}
		$reported = strtotime($time . ' UTC');
		$held_raw = trim((string)$node->get('mgn_backup_verify_time'));
		$held = ($held_raw !== '') ? strtotime($held_raw . ' UTC') : false;
		if ($reported === false || ($held !== false && $reported <= $held)) {
			return false;
		}
		$node->set('mgn_backup_verify_time', gmdate('Y-m-d H:i:s', $reported));
		$node->set('mgn_backup_verify_level', (int)($summary['last_verify_level'] ?? 0) ?: null);
		$node->set('mgn_backup_verify_outcome', $outcome);
		$node->set('mgn_backup_verify_message', (string)($summary['last_verify_message'] ?? ''));
		return true;
	}

	/**
	 * Read the RECOVERY_KEY=<outcome> [fpr=<sha256>] [proven=0|1] [pub=<base64>] line that
	 * set_recovery_key.php prints, in either of its modes.
	 *
	 * The keys it returns are the ones the management API's stats endpoint
	 * returns for the same facts, so a node reached over SSH and a node reached
	 * over the API leave mgn_last_status_data looking identical.
	 *
	 * @return array{backup_recovery_state:string, backup_recovery_fpr?:string, backup_recovery_public_key?:string}|null
	 */
	private static function parse_recovery_key_token($output) {
		if (!preg_match('/^RECOVERY_KEY=(\w+)(?:\s+fpr=([0-9a-f]{64}))?(?:\s+proven=([01]))?(?:\s+pub=([A-Za-z0-9+\/]{1622}==|[A-Za-z0-9+\/]{43}=))?/m',
				(string)$output, $m)) {
			return null;
		}
		$fpr    = $m[2] ?? '';
		$proven = (($m[3] ?? '0') === '1');

		switch ($m[1]) {
			case 'none':    return ['backup_recovery_state' => 'unconfigured', 'backup_recovery_fpr' => ''];
			case 'invalid': return ['backup_recovery_state' => 'invalid',      'backup_recovery_fpr' => ''];
		}
		if ($fpr === '') return null;

		$out = [
			'backup_recovery_state' => $proven ? 'proven' : 'unproven',
			'backup_recovery_fpr'   => $fpr,
		];
		if ($proven && ($m[4] ?? '') !== '') {
			$out['backup_recovery_public_key'] = $m[4];
		}
		return $out;
	}

	/**
	 * Read the kind lines set_recovery_key.php prints after RECOVERY_KEY=:
	 * RECOVERY_KEY_KIND and BACKUP_SITE_KEY. Each is kept only when present,
	 * so a node on an older release leaves a fact it never reported unmeasured
	 * rather than guessed. Public and pure: tested against the
	 * script's own lines.
	 *
	 * @return array{backup_recovery_kind?:string, backup_site_key?:string}
	 */
	public static function parse_backup_keys_tokens($output): array {
		$out = [];
		$output = (string)$output;
		if (preg_match('/^RECOVERY_KEY_KIND=(xwing|none|invalid)\s*$/m', $output, $m)) {
			$out['backup_recovery_kind'] = $m[1];
		}
		if (preg_match('/^BACKUP_SITE_KEY=(xwing|none|unreadable|invalid)\s*$/m', $output, $m)) {
			$out['backup_site_key'] = $m[1];
		}
		return $out;
	}

	/**
	 * A proven recovery key's public half from a report, or null: kept only
	 * when the report says proven, the key is the one its fingerprint names,
	 * and it is an X-Wing key (1216 bytes).
	 */
	private static function recovery_public_key_of(array $report): ?string {
		$pub = (string)($report['backup_recovery_public_key'] ?? '');
		$raw = $pub !== '' ? base64_decode($pub, true) : false;
		return (($report['backup_recovery_state'] ?? '') === 'proven' && $raw !== false && strlen($raw) === XWing::PUBLIC_KEY_BYTES
			&& hash_equals((string)($report['backup_recovery_fpr'] ?? ''), hash('sha256', $raw))) ? $pub : null;
	}

	/**
	 * Does a folded status blob leave the node's recovery-key state unmeasured?
	 * True when the state was carried forward from an earlier check rather than
	 * measured by this one, and equally when it has never been measured at all
	 * — both are a node the backup gate cannot yet answer for.
	 */
	public static function wants_recovery_key_report(array $folded): bool {
		$carried = $folded[self::STATUS_CARRIED_KEY] ?? [];
		return in_array('backup_recovery_state', is_array($carried) ? $carried : [], true)
			|| !array_key_exists('backup_recovery_state', $folded);
	}

	/**
	 * Did a status check find the site's database answering? Only a check that
	 * measured it and found it down says no: one that did not measure it leaves
	 * the answer to whoever asks the database next.
	 */
	public static function database_answering(array $measured): bool {
		return !isset($measured['postgres_status']) || $measured['postgres_status'] === 'accepting connections';
	}

	/** How long a proven key's answer stands: a recovery key changes at a human's pace. */
	const RECOVERY_REPORT_PROVEN_SECONDS = 6 * 3600;

	/** How long any other answer stands: long enough to fold a status sweep's burst into one report. */
	const RECOVERY_REPORT_PENDING_SECONDS = 120;

	/**
	 * How long after one recovery_key_report a status check may ask for another.
	 * Six hours once the node's key is proven. Two minutes while it is not: then
	 * every backup of the node is refused until this plane hears that its
	 * administrator has set up and proven a key, and the node detail page tells
	 * that administrator a status check is what clears it. A six-hour window
	 * there kept a node's backups refused for hours after its key was proven
	 * (site_copy.md B33).
	 */
	public static function recovery_report_window(array $folded): int {
		return (($folded['backup_recovery_state'] ?? '') === 'proven')
			? self::RECOVERY_REPORT_PROVEN_SECONDS
			: self::RECOVERY_REPORT_PENDING_SECONDS;
	}

	/**
	 * A script primitive's own text, out of the agent's envelope when it is in
	 * one (its contract lines are escaped inside the JSON), else the output as
	 * it stands.
	 */
	public static function script_text(string $output): string {
		$data = self::extract_api_envelope_data($output);
		return (is_array($data) && isset($data['output'])) ? (string)$data['output'] : $output;
	}

	/**
	 * Pull the `data` field out of an api_success-style JSON envelope that the
	 * agent appended to mjb_output. The envelope is wrapped in step-header text
	 * ("=== [Step 1/1] ... ==="), so we scan for the first "{" and parse from
	 * there. Returns the decoded data array on success, null otherwise.
	 */
	private static function extract_api_envelope_data($output) {
		$start = strpos($output, '{');
		if ($start === false) return null;
		$candidate = substr($output, $start);
		// Trim trailing step-footer text ("[Step 1/1 OK ...") if present.
		$decoded = json_decode($candidate, true);
		if (is_array($decoded) && isset($decoded['api_version'], $decoded['data'])) {
			return is_array($decoded['data']) ? $decoded['data'] : null;
		}
		// Try progressively shorter prefixes — agents may append bytes after the JSON.
		$end = strrpos($candidate, '}');
		while ($end !== false && $end > 0) {
			$decoded = json_decode(substr($candidate, 0, $end + 1), true);
			if (is_array($decoded) && isset($decoded['api_version'], $decoded['data'])) {
				return is_array($decoded['data']) ? $decoded['data'] : null;
			}
			$end = strrpos(substr($candidate, 0, $end), '}');
		}
		return null;
	}

	/**
	 * Parse the multi-command SSH output into the structured result array.
	 */
	private static function parse_check_status_ssh_output($output) {
		$result = [];

		if (preg_match('/(\d+)%\s+\/\s*$/m', $output, $m)) {
			$result['disk_usage_percent'] = intval($m[1]);
		}
		if (preg_match('/(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\d+)%\s+\/\s*$/m', $output, $m)) {
			$result['disk_total']     = $m[2];
			$result['disk_used']      = $m[3];
			$result['disk_available'] = $m[4];
		}

		if (preg_match('/Mem:\s+(\d+)\s+(\d+)\s+(\d+)/m', $output, $m)) {
			$result['memory_total_mb'] = intval($m[1]);
			$result['memory_used_mb']  = intval($m[2]);
			$result['memory_free_mb']  = intval($m[3]);
		}
		// A swapless box prints "Swap: 0 0 0" - a real reading of zero, kept.
		if (preg_match('/Swap:\s+(\d+)\s+(\d+)\s+(\d+)/m', $output, $m)) {
			$result['swap_total_mb'] = intval($m[1]);
			$result['swap_used_mb']  = intval($m[2]);
		}

		if (preg_match('/up\s+(.+?),\s+\d+\s+user/m', $output, $m)) {
			$result['uptime'] = trim($m[1]);
		}

		if (preg_match('/load average:\s+([\d.]+),\s+([\d.]+),\s+([\d.]+)/m', $output, $m)) {
			$result['load_1m']  = floatval($m[1]);
			$result['load_5m']  = floatval($m[2]);
			$result['load_15m'] = floatval($m[3]);
		}

		if (preg_match('/accepting connections/i', $output)) {
			$result['postgres_status'] = 'accepting connections';
		} elseif (preg_match('/no response|not accepting/i', $output)) {
			$result['postgres_status'] = 'not responding';
		}

		if (preg_match("/VERSION\s*=\s*['\"]?([^'\";\s]+)/", $output, $m)) {
			$result['joinery_version'] = trim($m[1]);
		}

		if (preg_match('/^CRON_LAST_RUN=(.+)$/m', $output, $m)) {
			$result['cron_last_run'] = trim($m[1]);
		}

		$recovery = self::parse_recovery_key_token($output);
		if ($recovery !== null) {
			$result = array_merge($result, $recovery, self::parse_backup_keys_tokens($output));
		}

		if (preg_match('/^CURRENT_DB=(\S+)$/m', $output, $m)) {
			$result['current_db'] = trim($m[1]);
		}
		if (preg_match_all('/^DB:(\S+)$/m', $output, $m)) {
			$result['db_list'] = $m[1];
		}

		return $result;
	}

	/**
	 * Scan raw job output for SSL_CERT_FOUND / SSL_CERT_MISSING tokens emitted by
	 * the check_status SSL step. Returns an array with 'found', 'domain', and
	 * (when found) 'expiry_raw', or null if no token is present.
	 */
	/**
	 * Build the same token from the agent's enumerated certificate lineages.
	 *
	 * The node lists every lineage in /etc/letsencrypt/live and says nothing
	 * about which one matters; deciding that is this plane's job, because the
	 * expected hostname is this plane's belief. The SSH step asked the node
	 * about one name, so a node holding a certificate under a lineage the plane
	 * did not name looked exactly like a node holding none — which is the real
	 * shape of a certbot re-issue writing {domain}-0001 while the vhost still
	 * points at {domain}: a current certificate that is not being served and a
	 * stale one that is.
	 *
	 * Returns null when the node reported no certificate data at all — that is a
	 * transport that cannot see certificates, not a node without one. The
	 * management API runs as the web user and /etc/letsencrypt/live is
	 * drwx------ root, so an API-collected node can never answer this.
	 */
	private static function ssl_token_from_certificates($result, $node) {
		// Key on the COUNT, not the list. The collector reports
		// ssl_certificate_count = 0 and returns without setting ssl_certificates
		// when /etc/letsencrypt/live does not exist — a complete answer, and the
		// common one on a Cloudflare-terminated node. Keying on the list made
		// that read as "this transport did not look", so five derived ssl_ fields
		// fell through to carry-forward on every primitive status check and were
		// permanently inherited.
		if (!array_key_exists('ssl_certificate_count', $result)) {
			return null;
		}
		// Looked and could not see. Not an absence, and not something to derive
		// a state from — leave the previous answer standing.
		if (!empty($result['ssl_certificates_unreadable'])) {
			return null;
		}
		$domain = parse_url($node->get('mgn_site_url') ?: '', PHP_URL_HOST) ?: '';
		if ($domain === '') {
			return null;
		}

		// Absent means zero: see the count check above.
		$certs = isset($result['ssl_certificates']) && is_array($result['ssl_certificates'])
			? $result['ssl_certificates'] : [];
		foreach ($certs as $cert) {
			// A self-signed placeholder is served by Apache and trusted by no
			// browser. Counted as "a certificate" it would read as "TLS is fine".
			if (!empty($cert['self_signed'])) {
				continue;
			}
			$names = isset($cert['domains']) && is_array($cert['domains']) ? $cert['domains'] : [];
			foreach ($names as $name) {
				if (self::cert_name_covers((string)$name, $domain)) {
					return [
						'found'      => true,
						'domain'     => $domain,
						'expiry_raw' => (string)($cert['not_after'] ?? ''),
					];
				}
			}
		}

		// No lineage covers this host — including the zero-certificate case. The
		// caller probes HTTPS from here, which is what recognises a
		// Cloudflare-terminated site with no origin certificate as healthy.
		return ['found' => false, 'domain' => $domain];
	}

	/** Does a certificate name cover this host? Exact, or a single-label wildcard. */
	public static function cert_name_covers($name, $domain) {
		$name   = strtolower(trim($name));
		$domain = strtolower($domain);
		if ($name === '' || $domain === '') return false;
		if ($name === $domain) return true;

		if (strpos($name, '*.') === 0) {
			// *.example.com covers a.example.com and NOT a.b.example.com or
			// example.com itself — the same rule browsers apply.
			$suffix = substr($name, 1);
			if (strlen($domain) <= strlen($suffix)) return false;
			if (substr($domain, -strlen($suffix)) !== $suffix) return false;
			return strpos(substr($domain, 0, -strlen($suffix)), '.') === false;
		}
		return false;
	}

	private static function parse_ssl_tokens($output) {
		if (preg_match('/SSL_CERT_FOUND domain=(\S+) expiry=(.+)$/m', $output, $m)) {
			return ['found' => true, 'domain' => $m[1], 'expiry_raw' => trim($m[2])];
		}
		if (preg_match('/SSL_CERT_MISSING domain=(\S+)/m', $output, $m)) {
			return ['found' => false, 'domain' => $m[1]];
		}
		return null;
	}

	/**
	 * Record what a manager-profile run did, and stamp it on the node.
	 *
	 * The verdict comes from the machine-readable BACKUP_RESULT line rather than
	 * the exit status, because the runner deliberately exits 0 for a run it
	 * SKIPPED — another backup was already in progress on that machine. A skip
	 * is neither a success nor a failure: nothing was backed up, so it must not
	 * refresh "last successful backup", and nothing is wrong, so it must not
	 * raise an alarm.
	 *
	 * The time comes from the node's BACKUP_TIME line for the same reason: it is
	 * when the run STARTED, as the node's own history records it — the value a
	 * status check would later copy (adopt_reported_backup()) — so the stamp
	 * means one thing whichever path wrote it. A run that never said when it started (the node
	 * refused it, or the runner predates the line) is stamped at the job's own
	 * completion time — see backup_run_stamp_time().
	 *
	 * A refused run carries its reason in mjb_error_message and nothing in its
	 * output; that reason becomes the run's message, so the one line that says
	 * WHY a backup did not happen is on the result the health card reads.
	 */
	private static function process_backup_run($job) {
		$verdict = self::parse_backup_run_verdict(
			$job->get('mjb_output') ?: '',
			(string)$job->get('mjb_status')
		);
		$status = $verdict['status'];
		// A run the node kept but does not vouch for. It is not a success the
		// card may rest on, and not a failure either: the archive exists.
		if ($status === 'success' && $verdict['warning'] !== '') {
			$status = 'warning';
		}

		$result = ['backup_status' => $status];
		foreach (['level', 'bytes', 'keep_days', 'busy', 'cleanup'] as $k) {
			if (isset($verdict[$k])) { $result[$k] = $verdict[$k]; }
		}
		if ($verdict['warning'] !== '') {
			$result['warning'] = $verdict['warning'];
		}
		if ($verdict['message'] !== '') {
			$result['message'] = $verdict['message'];
		} elseif ($status !== 'success' && trim((string)$job->get('mjb_error_message')) !== '') {
			$result['message'] = trim((string)$job->get('mjb_error_message'));
		}

		$node_id = $job->get('mjb_mgn_managed_node_id');
		if ($node_id && $status !== 'skipped') {
			try {
				$node = new ManagedNode($node_id, TRUE);
				$node->set('mgn_last_backup_time',
					self::backup_run_stamp_time($verdict, (string)$job->get('mjb_completed_time')));
				$node->set('mgn_last_backup_outcome',
					($status === 'success') ? 'success' : (($status === 'warning') ? 'warning' : 'failed'));
				if (isset($verdict['keep_days'])) {
					$node->set('mgn_backup_keep_days', $verdict['keep_days']);
				}
				$node->save();
				// A full backup starts a chain, and a changed recovery key always
				// starts one: ask which key the node holds now, so the new key is
				// on record (and its first backup verified) without waiting for
				// the six-hourly report.
				if ($status === 'success' && isset($verdict['level']) && (int)$verdict['level'] === 0
						&& JobCommandBuilder::has_primitive($node, 'recovery_key_report')
						&& !ManagementJob::activeOrRecentForNode($node->key, 'recovery_key_report',
							self::RECOVERY_REPORT_PENDING_SECONDS)) {
					ManagementJob::createFromBuild($node->key, 'recovery_key_report',
						JobCommandBuilder::build_recovery_key_report($node), null, $job->get('mjb_created_by'));
				}
			} catch (Exception $e) {
				error_log('JobResultProcessor: could not stamp the backup outcome for node '
					. $node_id . ': ' . $e->getMessage());
			}
		}

		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * Post-process verify_backup: the node has opened and read one of its
	 * backups, or rehearsed a restore of it, and printed VERIFY_* lines saying
	 * how it went. Those lines are the node's own words about its own history
	 * row, which is the authority; this stamps the plane's copy on the node
	 * (mgn_backup_verify_*) and stores the result in plain words on the job.
	 *
	 * Three outcomes, three different stamps. A pass and a fail both stamp the
	 * time, the level, the outcome and the message — a failed verify is
	 * surfaced exactly like a failed backup, and never triggers anything on its
	 * own. A skip (not enough disk, a throwaway database that could not be
	 * created, a machine busy with a backup) proves nothing either way, so it
	 * leaves the time and outcome alone and records only the reason, where the
	 * card can show "could not verify" beside the last real result.
	 */
	private static function process_verify_backup($job) {
		$verdict = self::parse_verify_backup_result(
			$job->get('mjb_output') ?: '',
			(string)$job->get('mjb_status'),
			trim((string)$job->get('mjb_error_message'))
		);
		$result = [
			'verify_status' => $verdict['result'],
			'verdict'       => $verdict['verdict'],
			'level'         => (int)($verdict['level'] ?? 0),
			'message'       => $verdict['message'],
		];
		foreach (['run', 'run_time', 'artifacts', 'bytes', 'files', 'objects', 'object_bytes', 'objects_sampled',
		          'tables', 'rows', 'duration', 'reason', 'needs_bytes', 'free_bytes'] as $k) {
			if (isset($verdict[$k])) { $result[$k] = $verdict[$k]; }
		}

		$node_id = $job->get('mjb_mgn_managed_node_id');
		if ($node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				if ($verdict['result'] === 'skipped') {
					$node->set('mgn_backup_verify_message', $verdict['message']);
				} else {
					$node->set('mgn_backup_verify_time',
						self::backup_run_stamp_time([], (string)$job->get('mjb_completed_time')));
					$node->set('mgn_backup_verify_level', (int)($verdict['level'] ?? 0) ?: null);
					$node->set('mgn_backup_verify_outcome', $verdict['result']);
					$node->set('mgn_backup_verify_message', $verdict['message']);
				}
				$node->save();
			} catch (Exception $e) {
				error_log('JobResultProcessor: could not stamp the verify outcome for node '
					. $node_id . ': ' . $e->getMessage());
			}
		}

		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * A chain restore's last step: once the archives and the database are
	 * back, the run's offloaded files are brought home in missing mode
	 * (specs/implemented/backup_offloaded_files.md § Restore). The loop is
	 * FleetObjectRestore's; here the restore is recorded and the survey is
	 * started. A node whose agent lacks the word, or a run with no index, is
	 * recorded as such — the restore itself stands either way.
	 *
	 * Only a FRESH result starts the loop. Results are processed lazily, and
	 * a restore that finished before this plane knew about offloaded files
	 * has sat with no result since; the sweep reaching it months later must
	 * not start bringing files home behind an operator who restored again
	 * since. Fresh means within the restore's own claim budget, the longest
	 * a genuine result can lag its job.
	 */
	const RESTORE_CHAIN_OBJECTS_WINDOW_SECONDS = 15720;

	private static function process_restore_chain($job) {
		$result = ['status' => (string)$job->get('mjb_status')];
		$stamp = trim((string)$job->get('mjb_completed_time'));
		$completed = ($stamp !== '') ? strtotime($stamp . ' UTC') : false;
		if ($job->get('mjb_status') === 'completed'
				&& $completed !== false && (time() - $completed) > self::RESTORE_CHAIN_OBJECTS_WINDOW_SECONDS) {
			$result['objects'] = 'Offloaded files were not brought home: this restore finished at '
				. (string)$job->get('mjb_completed_time') . ' UTC, before its result was read. Use Bring them back.';
		} elseif ($job->get('mjb_status') === 'completed') {
			$params = $job->get('mjb_parameters');
			if (is_string($params)) { $params = json_decode($params, true); }
			$params = is_array($params) ? $params : [];
			try {
				require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetObjectRestore.php'));
				$node = new ManagedNode((int)$job->get('mjb_mgn_managed_node_id'), TRUE);
				$survey = FleetObjectRestore::start($node, [
					'chain_id' => (string)($params['chain_id'] ?? ''),
					'profile'  => (string)($params['profile'] ?? ''),
					'seq'      => $params['seq'] ?? '',
					'mode'     => BackupObjectRestore::MODE_MISSING,
				], $job->get('mjb_created_by'), (int)$job->key);
				$result['objects_job'] = (int)$survey->key;
				$result['objects'] = 'Bringing the offloaded files home the file store cannot serve: job #' . (int)$survey->key . '.';
			} catch (Throwable $e) {
				$result['objects'] = 'Offloaded files were not brought home: ' . $e->getMessage();
			}
		}
		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * One job of the offloaded-files loop: a survey's answer (the names the
	 * node would bring home) or a page's counts, recorded as the job's
	 * result; then the next job of the loop, issued by FleetObjectRestore
	 * from this one's record and answer. A job that failed ends the loop with
	 * its reason in its own result.
	 *
	 * The job that ends the loop answers for all of it: when any file did not
	 * come home, or the loop stopped before every file was asked for, that job
	 * is failed and its error says how many and why, so the loop reads as
	 * failed wherever a job's status is shown.
	 */
	private static function process_restore_objects($job) {
		$verdict = self::parse_restore_objects_result(
			$job->get('mjb_output') ?: '',
			(string)$job->get('mjb_status'),
			trim((string)$job->get('mjb_error_message'))
		);
		$result = $verdict;
		$result['restore_status'] = $verdict['result'];
		// The result is written BEFORE the next job is issued: a page reads
		// the survey's names out of the survey's result.
		$job->set('mjb_result', json_encode($result));
		$job->save();

		$next = null;
		$why = '';
		$failed = 0;
		$stopped = '';
		try {
			require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetObjectRestore.php'));
			$next = FleetObjectRestore::continue_after($job, $verdict, $why, $failed);
		} catch (Throwable $e) {
			$stopped = $e->getMessage();
			$why = 'no further job could be issued: ' . $stopped;
			error_log('JobResultProcessor: restore_objects loop stopped after job ' . $job->key . ': ' . $stopped);
		}
		$result['next_job'] = $next ? (int)$next->key : null;
		$result['next']     = $next ? 'job #' . (int)$next->key : $why;
		if (!$next) {
			$whole_loop = [];
			if ($failed > 0) {
				$result['failed_in_all'] = $failed;
				$whole_loop[] = 'In all, ' . number_format($failed) . ' offloaded file' . ($failed === 1 ? '' : 's')
					. ' did not come home; each page\'s own result names some of them. Bring them back tries them again';
			}
			if ($stopped !== '') {
				$whole_loop[] = 'The next files could not be asked for (' . rtrim($stopped, '. ') . '), so some may still be missing. '
					. 'Bring them back goes on with them';
			}
			if ($whole_loop) {
				$result['restore_status'] = BackupObjectRestore::RESULT_FAIL;
				$result['message'] = implode('. ', array_merge([rtrim($result['message'], '. ')], $whole_loop));
			}
			if ($result['restore_status'] !== BackupObjectRestore::RESULT_OK) {
				// The job's own error stays first: a refusal is read back out of it.
				$own = rtrim(trim((string)$job->get('mjb_error_message')), '. ');
				$words = array_merge($own !== '' ? [$own] : [], $whole_loop);
				$job->set('mjb_status', 'failed');
				$job->set('mjb_error_message', implode('. ', $words ?: [$result['message']]));
			}
		}
		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * Read a restore_objects job's answer out of its output. Pure. The
	 * contract is BackupObjectRestore's, printed by the node and parsed by
	 * the same class here. A job that failed before printing a result is a
	 * failed step with the job's own error as its reason.
	 *
	 * @return array the parsed contract plus 'message' in plain words
	 */
	public static function parse_restore_objects_result(string $output, string $job_status, string $job_error = ''): array {
		require_once(PathHelper::getIncludePath('includes/BackupObjectRestore.php'));

		$envelope = self::extract_api_envelope_data($output);
		if ($envelope !== null && isset($envelope['output']) && is_string($envelope['output'])) {
			$output = $envelope['output'];
		}

		$parsed = BackupObjectRestore::parse_contract($output);
		if (!preg_match('/^RESTORE_OBJECTS_RESULT=/m', $output)) {
			$parsed['result'] = BackupObjectRestore::RESULT_FAIL;
			$parsed['reason'] = ($job_status === 'failed' && $job_error !== '')
				? $job_error
				: 'the node reported no result';
		}
		$parsed['message'] = BackupObjectRestore::describe($parsed);
		return $parsed;
	}

	/**
	 * Read a verify_backup job's verdict out of its output. Pure — no DB, no
	 * job mutation — so the fold test can pin every shape.
	 *
	 * The contract is BackupVerifier's, printed by the node and parsed by the
	 * same class here, so the two sides cannot disagree about a key. The
	 * primitive transport wraps the text in the same JSON envelope backup_run's
	 * does, so it is unwrapped first. A job that failed before printing a
	 * result (the node refused the script, the agent timed out) is a failed
	 * verify with the job's own error as its reason — never an unknown.
	 *
	 * 'verdict' says whether the backup itself was judged: the script printed a
	 * result and the level it read at. A verify the agent or the script
	 * refused, or one that timed out, is failed without one, and retention
	 * takes nothing from it (FleetBackupRetention::verified_chains()).
	 *
	 * @return array the parsed contract plus 'verdict' and 'message', in plain words
	 */
	public static function parse_verify_backup_result(string $output, string $job_status, string $job_error = ''): array {
		require_once(PathHelper::getIncludePath('includes/BackupVerifier.php'));

		$envelope = self::extract_api_envelope_data($output);
		if ($envelope !== null && isset($envelope['output']) && is_string($envelope['output'])) {
			$output = $envelope['output'];
		}

		$parsed = BackupVerifier::parse_contract($output);
		$parsed['verdict'] = preg_match('/^VERIFY_RESULT=(pass|fail|skipped)\s*$/m', $output) === 1 && (int)($parsed['level'] ?? 0) > 0;
		if (!preg_match('/^VERIFY_RESULT=/m', $output)) {
			$parsed['result'] = 'fail';
			$parsed['reason'] = ($job_status === 'failed' && $job_error !== '')
				? $job_error
				: 'the node reported no result';
		}
		$parsed['message'] = BackupVerifier::describe($parsed);
		return $parsed;
	}

	/**
	 * When to say a run happened. The node's BACKUP_TIME line when it gave one;
	 * otherwise the job's completion time, which is when the plane learned the
	 * outcome. Never now(): the sweep processes a refused job on whatever page
	 * view comes next, and a stamp taken then reads on the dashboard as a backup
	 * that failed the moment the operator looked, hours after it actually did.
	 * Pure, so the fold test can pin it.
	 */
	public static function backup_run_stamp_time(array $verdict, string $completed_time): string {
		if (!empty($verdict['time'])) {
			return $verdict['time'];
		}
		if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $completed_time, $m)) {
			return $m[1];
		}
		return gmdate('Y-m-d H:i:s');
	}

	/**
	 * Read a manager-profile run's verdict out of its output. Pure — no DB, no
	 * job mutation — so both wire shapes can be pinned by the fold test.
	 *
	 * The verdict comes from the machine-readable BACKUP_RESULT line, not the
	 * exit status: the runner exits 0 for a run it SKIPPED (another backup was
	 * already in progress), and a skip is neither success nor failure. The time
	 * comes from the BACKUP_TIME line (when the run STARTED, as the node's own
	 * history records it) so the stamp means one thing whichever path wrote it.
	 *
	 * The primitive/API transport wraps that text in a JSON envelope
	 * ({api_version,data:{output}}), where the runner's newlines survive as
	 * literal \n escapes — so unwrapping FIRST is what lets the /m anchors below
	 * find a line start. Without it every primitive-transport run parses as
	 * 'unknown' and stamps 'failed'. The plain SSH path has no envelope, so the
	 * helper returns null and the raw output stands.
	 *
	 * @return array{status:string,time:string,message:string}
	 */
	public static function parse_backup_run_verdict(string $output, string $job_status): array {
		$envelope = self::extract_api_envelope_data($output);
		if ($envelope !== null && isset($envelope['output']) && is_string($envelope['output'])) {
			$output = $envelope['output'];
		}

		$status = 'unknown';
		if (preg_match('/^BACKUP_RESULT=(\w+)$/m', $output, $m)) {
			$status = $m[1];
		} elseif ($job_status === 'failed') {
			// The step never got far enough to say anything — a failed job with
			// no verdict is a failed backup, not an unknown one.
			$status = 'error';
		}

		$time = '';
		if (preg_match('/^BACKUP_TIME=(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})$/m', $output, $m)) {
			$time = $m[1];
		}

		$message = '';
		if (preg_match('/^\[[^\]]+\] manager \w+: (.+)$/m', $output, $m)) {
			$message = trim($m[1]);
		}

		$warning = '';
		if (preg_match('/^BACKUP_WARNING=(.+)$/m', $output, $m)) {
			$warning = trim($m[1]);
		}

		// The run's level and whole size, as the run printed them. Absent
		// on a failed run and from a runner that predates the lines.
		$figures = [];
		if (preg_match('/^BACKUP_LEVEL=(\d{1,2})$/m', $output, $m)) {
			$figures['level'] = (int)$m[1];
		}
		if (preg_match('/^BACKUP_BYTES=(\d{1,18})$/m', $output, $m)) {
			$figures['bytes'] = (int)$m[1];
		}
		// The site's own retention window, which this management node prunes
		// its copies by (never below its own minimum). Absent from a runner
		// that predates the line.
		if (preg_match('/^BACKUP_KEEP_DAYS=(\d{1,5})$/m', $output, $m) && (int)$m[1] > 0) {
			$figures['keep_days'] = (int)$m[1];
		}
		// What clean-ups after the node's runs have not finished for days. The
		// run is a good one. Absent from a runner that predates the line.
		if (preg_match('/^BACKUP_CLEANUP_PROBLEM=(.+)$/m', $output, $m)) {
			$figures['cleanup'] = mb_substr(trim($m[1]), 0, 2000);
		}
		// Skipped only because another backup or a verification was at work on
		// the machine: FleetBackupPolicy::is_due() tries this one again.
		if ($status === 'skipped' && preg_match('/^BACKUP_BUSY=1$/m', $output)) {
			$figures['busy'] = true;
		}

		return ['status' => $status, 'time' => $time, 'message' => $message, 'warning' => $warning] + $figures;
	}

	/**
	 * Post-process apply_update: stamp the node's current version so the
	 * Updates tab reflects reality the moment the job completes, instead of
	 * waiting for the node's next check-in, which carries the same number. It
	 * is the version the upgrade itself reported when it finished, read from
	 * the installed files (APPLY_RESULT's version_after).
	 *
	 * That version is also the verdict. upgrade.php exits 0 in states where nothing
	 * was installed — most notably after refreshing its own deployment tooling,
	 * where a version predating the automatic re-run stops and waits for a human.
	 * Trusting the exit code alone reports those jobs as successful upgrades and
	 * the node silently stays on its old version. A job is therefore only a
	 * success if the node is actually running the version it was sent.
	 */
	private static function process_apply_update($job) {
		$node_id = $job->get('mjb_mgn_managed_node_id');
		if (!$node_id) { return self::record_apply_update_result($job, ['reason' => 'no node on job']); }
		try {
			$node = new ManagedNode($node_id, TRUE);
		} catch (Exception $e) {
			return self::record_apply_update_result($job, ['reason' => 'node could not be loaded']);
		}
		if (!$node->key) { return self::record_apply_update_result($job, ['reason' => 'node not found']); }
		$reported = self::apply_result((string)($job->get('mjb_output') ?: ''));
		$version = $reported['version_after'] ?? null;

		if ($version) {
			$node->set('mgn_joinery_version', $version);
			$node->save();
		}

		// A run the node reported failed says why in its own result. That is
		// the job's message, in place of the exit status the agent wrote.
		if ((string)$job->get('mjb_agent_outcome') === 'failed' || (string)$job->get('mjb_status') === 'failed') {
			$why = self::apply_stop_reason((string)($job->get('mjb_output') ?: ''));
			if ($why !== '') {
				$job->set('mjb_error_message', $why);
			}
		}

		require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
		// What the node was offered: the release this management node served
		// when the node started the job (it fetched that one; a release
		// published while it ran is not what it was sent), which a release
		// applied here but not yet published here is not.
		$target = self::apply_target($job);

		$result = [
			'version'        => $version,
			'target_version' => $target !== '' ? $target : null,
		];

		// Only a version it reported counts against the target. A run that
		// reported none tells us nothing, and guessing failure there would turn
		// every cut-off report into a red job.
		$is_behind = $version !== null
			&& $target !== ''
			&& preg_match('/^\d+\.\d+\.\d+$/', $version)
			&& version_compare($version, $target) < 0;

		$failed = (string)$job->get('mjb_agent_outcome') === 'failed' || (string)$job->get('mjb_status') === 'failed';
		if ($version === null && !$failed) {
			$result['reason'] = 'The update reported no release, so this job cannot say which one the site runs. '
				. 'The node\'s own check-in does: see the version on its page.';
		}
		$result['upgraded'] = $version !== null && !$is_behind && !$failed;

		if ($is_behind) {
			$node_said = (string)$job->get('mjb_agent_outcome');
			$verdict = self::behind_verdict($node_said, (string)$job->get('mjb_error_message'),
				(string)$job->get('mjb_output'), $version, $target, (string)LibraryFunctions::get_absolute_url());
			$result['reason'] = $verdict['reason'];
			if ($verdict['node_outcome'] !== '') { $result['node_outcome'] = $verdict['node_outcome']; }
			if ($verdict['rewrite_message']) { $job->set('mjb_error_message', $verdict['reason']); }
			if (!empty($verdict['source_elsewhere'])) {
				// Nothing failed on the node: it is set to upgrade from another
				// site than this one, a setting to change, not an upgrade gone
				// wrong. The job stays completed and a rollout skips the node.
				$result['source_elsewhere'] = $verdict['source_elsewhere'];
			} else {
				$job->set('mjb_status', 'failed');
			}
		}

		self::record_apply_update_result($job, $result);
	}

	/**
	 * The release an apply_update was sent: what this management node served
	 * when the node started it (queued, for a job with no start time), else
	 * what it serves now, else the version it runs.
	 */
	public static function apply_target($job): string {
		$at = (string)($job->get('mjb_started_time') ?: $job->get('mjb_create_time'));
		return DeploymentHelper::servedVersion($at !== '' ? $at : null)
			?: DeploymentHelper::servedVersion()
			?: LibraryFunctions::get_joinery_version();
	}

	/**
	 * The site an upgrade run downloaded its core archive from (https://host),
	 * or '' when its output does not say or names no host. The job's output is kept as the
	 * agent's JSON, where every / is written \/, so those are read as /.
	 */
	private static function upgrade_source_seen(string $output): string {
		if (preg_match('#Downloading core archive: (https?://[^/\s"]+)#', str_replace('\\/', '/', $output), $m)
				&& preg_match('#^https?://[A-Za-z0-9.-]+(:\d{1,5})?$#', $m[1])) {
			return $m[1];
		}
		// A source named by address arrives masked (the agent writes <ip>, and
		// its JSON writes that as \u003cip\u003e): not a host to compare, so
		// the run says only that the source offered the version it runs.
		return '';
	}

	/**
	 * Why is the node still behind, in one sentence for the job record?
	 *
	 * What the node itself said outranks the version. A node that refused the
	 * primitive, or ran it and failed, has already given the reason the upgrade
	 * did not happen; replacing that with 'still on X, not Y' swaps a cause for
	 * a symptom and sends whoever reads the job hunting a broken upgrader
	 * instead of the refusal that stopped it before it started. On those the
	 * probe only confirms the version did not move, and the stored message is
	 * left exactly as the node wrote it.
	 */
	private static function behind_verdict(string $node_outcome, string $node_message,
		string $output, string $version, string $target, string $plane_url = ''): array {
		// A lost job is the plane not knowing, never a node that finished: its
		// own message (what is unknown, and what to do) stands.
		if ($node_outcome === 'refused' || $node_outcome === 'failed' || $node_outcome === ManagementJob::OUTCOME_LOST) {
			$message = trim($node_message);
			if ($message !== '') {
				return ['reason' => $message, 'node_outcome' => $node_outcome, 'rewrite_message' => false];
			}
			return [
				'reason' => 'The node reported ' . $node_outcome . ' and is still on '
					. $version . ', not ' . $target . '.',
				'node_outcome'    => $node_outcome,
				'rewrite_message' => true,
			];
		}

		// The node's source offered the version it already runs: it reinstalled
		// that, and nothing failed on the node. The release asked for is not
		// published where the node upgrades from. Where that is another site
		// than this management node, which published it, the site is pointed
		// at the wrong source: publishing again here would change nothing.
		if (strpos($output, 'SAME VERSION') !== false) {
			$source = self::upgrade_source_seen($output);
			$plane = rtrim($plane_url, '/');
			if ($source !== '' && $plane !== ''
					&& strtolower((string)parse_url($source, PHP_URL_HOST)) !== strtolower((string)parse_url($plane, PHP_URL_HOST))) {
				return [
					'reason' => 'The node upgrades from ' . $source . ', which offered ' . $version . ', the version it already '
						. 'runs, so it reinstalled that. ' . $target . ' is published here, on ' . $plane . ': press Take releases '
						. 'from here on the node\'s Updates tab (or set the site\'s upgrade source to ' . $plane . ' on its '
						. 'settings page), then apply again.',
					'node_outcome'    => '',
					'rewrite_message' => true,
					'source_elsewhere' => $source,
				];
			}
			return [
				'reason' => 'The node\'s upgrade source offered ' . $version . ', the version it already runs, so it '
					. 'reinstalled that. ' . $target . ' is not published there yet: publish it, then apply again.',
				'node_outcome'    => '',
				'rewrite_message' => true,
			];
		}

		return [
			'reason' => self::halted_at_self_update($output)
				? 'Upgrade stopped after refreshing its own deployment tooling. '
					. 'The node is still on ' . $version . ' and needs a second pass to reach ' . $target . '.'
				: 'Upgrade finished but the node is still on ' . $version . ', not ' . $target . '.',
			'node_outcome'    => '',
			'rewrite_message' => true,
		];
	}

	/**
	 * Did this upgrade stop to refresh its own deployment tooling?
	 *
	 * upgrade.php copies new deployment files over the live ones and restarts the
	 * pipeline. Versions from 0.8.112 onward re-run themselves; older ones print
	 * this request and exit 0, which is the case worth naming in the job result
	 * because the remedy is simply to run it again.
	 */
	private static function halted_at_self_update(string $output): bool {
		return stripos($output, 'PLEASE RE-RUN THE UPGRADE') !== false
			|| stripos($output, 'Re-run with the same command to continue') !== false
			|| stripos($output, 'Automatic re-run already attempted once') !== false;
	}

	/**
	 * Mark an apply_update job as processed.
	 *
	 * Every terminal path must land here. The dashboard selects finished jobs
	 * with mjb_result IS NULL, so a path that returns without recording leaves
	 * the job permanently unprocessed — and its HTTPS probe then re-runs on
	 * every page load, forever, once per accumulated job.
	 */
	/** The rollback steps upgrade.php names. */
	const APPLY_ROLLBACK_STEPS = ['permissions', 'deploy', 'composer', 'migrations', 'deploy_tier'];

	/**
	 * The structured apply result (specs/agent_recipes_and_vocabulary.md, "The
	 * structured apply result"): the last APPLY_RESULT line upgrade.php
	 * printed, rebuilt with only the known keys and bounded values. Null when
	 * the transcript carries none (an older upgrade.php): not reported.
	 * Public: staged_rollout gates on it and the test drives it.
	 */
	public static function apply_result($output) {
		$data = self::extract_api_envelope_data($output);
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : (string)$output;
		$line = null;
		foreach (preg_split('/\r?\n/', $text) as $l) {
			if (strpos($l, 'APPLY_RESULT: ') === 0) { $line = substr($l, strlen('APPLY_RESULT: ')); }
		}
		$in = ($line !== null) ? json_decode($line, true) : null;
		if (!is_array($in)) {
			return null;
		}
		$ver = function ($v) { return (is_string($v) && preg_match('/^\d+\.\d+\.\d+$/', $v)) ? $v : null; };
		$str = function ($v, $max) { return mb_substr(preg_replace('/[\x00-\x1f<>]/', '', (string)$v), 0, $max); };
		list($migrations, $schema) = self::database_facts($in);
		$plugins = [];
		foreach (array_slice((array)($in['plugins'] ?? []), 0, 100) as $p) {
			if (!is_array($p)) { continue; }
			$plugins[] = [
				'name'   => substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)($p['name'] ?? ''))), 0, 64),
				'before' => $str($p['before'] ?? '', 32),
				'after'  => $str($p['after'] ?? '', 32),
			];
		}
		$tier = is_array($in['deploy_tier'] ?? null) ? $in['deploy_tier'] : [];
		$failed_tests = [];
		foreach (array_slice((array)($tier['failed_tests'] ?? []), 0, 50) as $t) {
			$t = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$t));
			if ($t !== '') { $failed_tests[] = substr($t, 0, 64); }
		}
		$rb = is_array($in['rolled_back'] ?? null) ? $in['rolled_back'] : [];
		// Steps that did not stop the upgrade but left something for a person
		// (a site still connecting as postgres because site_db_role.sh failed).
		$warnings = [];
		foreach (array_slice((array)($in['warnings'] ?? []), 0, 50) as $w) {
			if (is_scalar($w)) { $warnings[] = $str($w, 300); }
		}
		// Why a run that did not finish stopped (upgrade.php 1.52): one of two
		// kinds, and a reason held to plain text of 500 characters.
		$stop = null;
		if (is_array($in['stop'] ?? null) && in_array($in['stop']['kind'] ?? null, ['refused', 'stopped'], true)
				&& is_string($in['stop']['reason'] ?? null) && trim($str($in['stop']['reason'], 500)) !== '') {
			$stop = ['kind' => $in['stop']['kind'], 'reason' => trim($str($in['stop']['reason'], 500))];
		}
		return [
			'warnings'         => $warnings,
			'stop'             => $stop,
			'version_before'   => $ver($in['version_before'] ?? null),
			'version_after'    => $ver($in['version_after'] ?? null),
			'self_updated'     => ($in['self_updated'] ?? false) === true,
			'outcome'          => in_array($in['outcome'] ?? '', ['completed', 'failed'], true) ? $in['outcome'] : 'failed',
			'migrations'       => $migrations,
			'schema_changes'   => $schema,
			'plugins'          => $plugins,
			'deploy_tier'      => [
				'verdict'      => in_array($tier['verdict'] ?? '', ['passed', 'failed', 'not_run'], true) ? $tier['verdict'] : 'not_run',
				'failed_tests' => $failed_tests,
			],
			'rolled_back'      => [
				'rolled_back'          => ($rb['rolled_back'] ?? false) === true,
				'step'                 => in_array($rb['step'] ?? null, self::APPLY_ROLLBACK_STEPS, true) ? $rb['step'] : null,
				'schema_ahead_of_code' => ($rb['schema_ahead_of_code'] ?? false) === true,
			],
			'duration_seconds' => max(0, (int)($in['duration_seconds'] ?? 0)),
			// Present from an upgrade.php that bounds the line: the full counts
			// when the lists were cut to fit the agent's output tail.
			'migrations_total'     => max(count($migrations), (int)($in['migrations_total'] ?? 0)),
			'schema_changes_total' => max(count($schema), (int)($in['schema_changes_total'] ?? 0)),
			'plugins_total'        => max(count($plugins), (int)($in['plugins_total'] ?? 0)),
			'truncated'            => ($in['truncated'] ?? false) === true,
		];
	}

	/**
	 * The migrations and schema changes a database update reported, each held
	 * to its shape: what update_database.php prints as UPDATE_DATABASE_RESULT,
	 * and what an apply carries on into its APPLY_RESULT.
	 *
	 * @return array{0: array, 1: array} migrations [{version, outcome, rows}], schema changes [string]
	 */
	private static function database_facts(array $in): array {
		$str = function ($v, $max) { return mb_substr(preg_replace('/[\x00-\x1f<>]/', '', (string)$v), 0, $max); };
		$migrations = [];
		foreach (array_slice((array)($in['migrations'] ?? []), 0, 200) as $m) {
			if (!is_array($m)) { continue; }
			$migrations[] = [
				'version' => $str($m['version'] ?? '', 120),
				'outcome' => in_array($m['outcome'] ?? '', ['applied', 'failed'], true) ? $m['outcome'] : 'unknown',
				'rows'    => is_int($m['rows'] ?? null) ? $m['rows'] : null,
			];
		}
		$schema = [];
		foreach (array_slice((array)($in['schema_changes'] ?? []), 0, 300) as $c) {
			if (is_scalar($c)) { $schema[] = $str($c, 200); }
		}
		return [$migrations, $schema];
	}

	/**
	 * An update_database job (agent 1.150.3): the site's schema pass, run alone.
	 * Its result is what the pass reported in its UPDATE_DATABASE_RESULT line:
	 * {reported, migrations, schema_changes, busy}. A failed run's message says
	 * why in plain words where the transcript does: another run held the lock
	 * (nothing was changed), or how many migrations failed. The agent masked
	 * the transcript on the node.
	 */
	private static function process_update_database($job) {
		$output = (string)($job->get('mjb_output') ?: '');
		$job->set('mjb_result', json_encode(self::update_database_result($output)));
		if ((string)$job->get('mjb_agent_outcome') === 'failed' || (string)$job->get('mjb_status') === 'failed') {
			$why = self::update_database_stop_reason($output);
			if ($why !== '') {
				$job->set('mjb_error_message', $why);
			}
		}
		$job->save();
	}

	/** What an update_database transcript reported. Public: the test drives it. */
	public static function update_database_result($output): array {
		$data = self::extract_api_envelope_data($output);
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : (string)$output;
		$line = null;
		foreach (preg_split('/\r?\n/', $text) as $l) {
			if (strpos($l, 'UPDATE_DATABASE_RESULT: ') === 0) { $line = substr($l, strlen('UPDATE_DATABASE_RESULT: ')); }
		}
		$in = ($line !== null) ? json_decode($line, true) : null;
		list($migrations, $schema) = self::database_facts(is_array($in) ? $in : []);
		return [
			'reported'       => is_array($in),
			'busy'           => strpos($text, 'update_database is already running in another process') !== false,
			'migrations'     => $migrations,
			'schema_changes' => $schema,
		];
	}

	/** Why a failed update_database run failed, or '' when its transcript does not say. Public: the test drives it. */
	public static function update_database_stop_reason($output): string {
		$r = self::update_database_result($output);
		if ($r['busy']) {
			return 'Another database update was running on the node (an update in progress runs one), so this one did not start. Nothing was changed. Run it again when that one has finished.';
		}
		$failed = [];
		foreach ($r['migrations'] as $m) {
			if ($m['outcome'] === 'failed') { $failed[] = $m['version']; }
		}
		if ($failed) {
			return count($failed) . ' migration' . (count($failed) === 1 ? '' : 's') . ' failed: ' . implode(', ', array_slice($failed, 0, 5))
				. (count($failed) > 5 ? ' and ' . (count($failed) - 5) . ' more' : '')
				. '. A migration that finished stays finished; the transcript says what each failure was.';
		}
		return $r['reported'] ? 'The database update reported errors. The transcript says what they were.' : '';
	}

	/**
	 * Why an update that failed stopped, in the node's own words, or '' when
	 * its transcript does not say. From the run's APPLY_RESULT (stop), else
	 * from a node whose upgrade.php predates that: the transcript's last
	 * ERROR: line and the indented line after it, which is how upgrade.php
	 * prints a stop. The agent masked the transcript on the node; this holds
	 * the text to 500 plain characters. Public: the test drives it.
	 */
	public static function apply_stop_reason($output) {
		$apply = self::apply_result($output);
		if (is_array($apply) && is_array($apply['stop'] ?? null)) {
			return $apply['stop']['reason'];
		}
		$data = self::extract_api_envelope_data($output);
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : (string)$output;
		$lines = preg_split('/\r?\n/', $text);
		for ($i = count($lines) - 1; $i >= 0; $i--) {
			// upgrade.php's own stop only: ERROR, one space, the title. A
			// database's own line (ERROR, two spaces) can quote a row's value
			// and is never the stop.
			if (!preg_match('/^ERROR: \S/', $lines[$i])) { continue; }
			$why = trim(substr($lines[$i], strlen('ERROR: ')));
			if (isset($lines[$i + 1]) && strpos($lines[$i + 1], '  ') === 0 && trim($lines[$i + 1]) !== '') {
				$why .= ': ' . trim($lines[$i + 1]);
			}
			return trim(mb_substr(preg_replace('/[\x00-\x1f<>]/', '', $why), 0, 500));
		}
		return '';
	}

	private static function record_apply_update_result($job, array $result) {
		$result['processed_time'] = gmdate('Y-m-d H:i:s');
		// The node's own account of the apply, beside the probe's reading of
		// the version it now serves (null from a node whose upgrade.php
		// predates the line: not reported).
		$result['apply'] = self::apply_result((string)($job->get('mjb_output') ?: ''));
		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * site_create: a new Starter site's install on its host (specs/starter_tier.md).
	 *
	 * The job is the HOST's; the site's own node is named in its record
	 * (node_id). The job never held the admin password: its slot was opened
	 * at hand-out (AgentChannelEndpoint), so there is nothing here to blank,
	 * and a re-run resolves it again. Installed, the site's node leaves the installing state and awaits its
	 * certificate, the site agent's key the install printed is kept for its
	 * join, and the buyer's welcome email goes out as for any provisioned
	 * site.
	 */
	private static function process_site_create($job) {
		$params = $job->get('mjb_parameters');
		$params = is_string($params) ? json_decode($params, true) : $params;
		$node_id = (int)(is_array($params) ? ($params['node_id'] ?? 0) : 0);
		$node = null;
		if ($node_id > 0) {
			$node = new ManagedNode($node_id, TRUE);
			if (!$node->key) {
				$node = null;
			}
		}
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = is_array($data) && isset($data['output'])
			? (string)$data['output'] : (string)($job->get('mjb_output') ?: '');
		$installed = $job->get('mjb_status') === 'completed';
		if ($node !== null) {
			$node->set('mgn_install_state', $installed ? null : 'install_failed');
			if ($installed && $node->get('mgn_ssl_state') !== 'active') {
				$node->set('mgn_ssl_state', 'pending');
			}
			$node->save();
			if ($installed) {
				try {
					JoinAutoApproval::record_from_install($node, $text);
				} catch (Throwable $e) {
					error_log('site_create record_from_install: ' . $e->getMessage());
				}
				if ($job->get('mjb_external_order_item_id')) {
					self::send_provisioning_welcome_email($job, $node);
				}
			}
		}
		$job->set('mjb_result', json_encode([
			'installed' => $installed && $node !== null,
			'site_key'  => JoinAutoApproval::site_key_from_output($text),
		]));
		$job->save();
	}

	/** A person's task, never silent: logged, and mailed to the provisioning alert address. */
	private static function alert_operator(string $subject, string $body): void {
		try {
			require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionManagedDomains.php'));
			$to = ProvisionManagedDomains::resolve_alert_recipient();
			if ($to !== '') {
				EmailSender::sendText($to, '[provisioning] ' . $subject, $body . "\n");
			}
		} catch (Throwable $e) {
			error_log('JobResultProcessor alert_operator failed: ' . $e->getMessage());
		}
	}

	/**
	 * The welcome email for a Starter site a site_create job installed: its
	 * domain, buyer address and name from the job's parameters.
	 */
	public static function send_provisioning_welcome_email($job, $node) {
		$params = $job->get('mjb_parameters');
		$params = is_string($params) ? json_decode($params, true) : $params;
		self::send_welcome(is_array($params) ? $params : [], $node);
	}

	/**
	 * The welcome email for a site a provision installed on a server of its
	 * own (SiteRolloutPayload::complete): its domain, its buyer's address and
	 * name, as the install was given them.
	 */
	public static function send_welcome_for_provision($provision, $node) {
		self::send_welcome([
			'domain'      => (string)$provision->get('cvp_domain'),
			'admin_email' => trim((string)$provision->get('cvp_buyer_email')),
			'user_name'   => trim((string)$provision->get('cvp_buyer_name')) ?: 'Customer',
		], $node);
	}

	/**
	 * Send the post-provisioning welcome email to the customer via getjoinery's
	 * QueuedEmail API. Reads credentials from Server Manager plugin settings.
	 * Silently returns on any failure — email delivery is best-effort.
	 * $params: domain, admin_email, user_name.
	 */
	private static function send_welcome(array $params, $node) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/GetJoineryApiClient.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ProvisioningSetup.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_hosts_class.php'));

		$settings   = Globalvars::get_instance();
		$api_url    = $settings->get_setting('server_manager_getjoinery_api_url');
		$pub_key    = $settings->get_setting('server_manager_getjoinery_api_public_key');
		$sec_key    = ProvisioningSetup::readApiSecret();
		// From the site's own sender when no welcome address is set (SmHosting).
		list($from_email, $from_name) = SmHosting::buyer_mail_sender();

		// The store this plane sells through may be this same site (getjoinery
		// is both): its own mail queue then takes the email, and no API key is
		// needed. A remote store needs its key; without one nothing is sent, and
		// a person is told rather than a buyer silently getting no email.
		$is_self = $api_url === '' || $api_url === null || rtrim((string)$api_url, '/') === ProvisioningSetup::selfApiUrl();
		if (!$is_self && (!$pub_key || !$sec_key)) {
			error_log('send_welcome: the store API at ' . $api_url
				. ' has no credentials (Provisioning Setup); no welcome email for node #' . (int)$node->key);
			self::alert_operator('Welcome email not sent: ' . $node->get('mgn_name'),
				'The store API at ' . $api_url . ' has no credentials, so the welcome email for node #' . (int)$node->key
				. ' (' . $node->get('mgn_name') . ') was not sent. Set them on Provisioning Setup, then send the buyer their welcome by hand.');
			return;
		}

		$domain      = $params['domain'] ?? '';
		$admin_email = $params['admin_email'] ?? '';
		$user_name   = $params['user_name'] ?? 'Customer';

		if (!$admin_email || !$domain) return;

		$host_ip = self::dns_target_ip($node);

		// A site whose DNS this plane published needs no A-record instruction,
		// and a site whose admin password this plane sealed needs a link to
		// where it can be read — once. Both are true of a hosted provision and
		// neither is true of a bring-your-own one, so the two emails differ.
		$provision = null;
		if (class_exists('CustomerCloudProvision')) {
			$provision = CustomerCloudProvision::latest_for_node($node->key);
		}
		$hosted = $provision !== null && $provision->is_operator_hosted();
		$sites_url = trim((string)$settings->get_setting('server_manager_hosted_manage_url'));

		// A hosted site whose name this plane did NOT register is the buyer's
		// own domain: the address record and the email records are theirs to
		// add, and the email has to say so. Decided by the registration row, which
		// exists exactly when the plane bought the name for this order.
		$needs_dns = false;
		if ($hosted) {
			$needs_dns = !self::plane_registered_domain($provision);
		}

		$email = [
			'equ_from'      => $from_email,
			'equ_from_name' => mb_substr($from_name, 0, 70),
			'equ_to'        => $admin_email,
			'equ_to_name'   => mb_substr($user_name, 0, 70),
			'equ_subject'   => mb_substr('Your site is ready: ' . $domain, 0, 128),
			'equ_body'      => $hosted
				? self::build_hosted_welcome_email_body($domain, $user_name, $sites_url,
					$provision->admin_password_state() === 'sealed', $needs_dns ? $host_ip : '')
				: self::build_welcome_email_body($domain, $host_ip, $user_name,
					($provision !== null && ProvisionBuyerDns::applies($provision)) ? ($sites_url !== '' ? $sites_url
						: 'https://' . trim((string)$settings->get_setting('webDir')) . ManagedSiteDraft::SITES_URL) : ''),
			'equ_status'    => QueuedEmail::READY_TO_SEND,
		];
		if ($is_self) {
			// The store is this site: on its outbox, about the order's provision.
			$message = new EmailMessage();
			$message->to($admin_email, $user_name)
				->from($from_email, $from_name)
				->subject('Your site is ready: ' . $domain)
				->html($email['equ_body']);
			if ($provision !== null) {
				$message->about($provision);
			}
			try {
				(new EmailSender())->queue($message);
			} catch (Throwable $e) {
				// A bad address must never cost the job its recorded result.
				error_log('JobResultProcessor: the ready email for ' . $domain . ' was not queued: ' . $e->getMessage());
			}
			return;
		}
		// Posted to another site's store, which may run older code: the old
		// columns at their old sizes.
		$client = new GetJoineryApiClient($api_url, $pub_key, $sec_key);
		$client->post('QueuedEmail', $email);
	}

	/**
	 * The address a site's A or AAAA record points at: a shared-host node
	 * lives on a ManagedHost machine; a customer-cloud node has no host row,
	 * and its own address is the target. It may be stored as a hostname,
	 * which is returned as it is: resolving it can answer with a proxy's
	 * address instead of the server's.
	 */
	public static function dns_target_ip($node): string {
		$target = '';
		$host_id = $node->get('mgn_mgh_managed_host_id');
		if ($host_id) {
			try {
				$host = new ManagedHost($host_id, true);
				$target = (string)$host->get('mgh_host');
			} catch (Exception $e) {}
		}
		if ($target === '') {
			$target = (string)$node->get('mgn_host');
		}
		return $target;
	}

	/** The record that points a name at $target: A for IPv4, AAAA for IPv6, '' for a hostname. */
	public static function dns_record_type(string $target): string {
		$packed = @inet_pton($target);
		if ($packed === false) {
			return '';
		}
		return strlen($packed) === 16 ? 'AAAA' : 'A';
	}

	/**
	 * The welcome email's instruction for pointing $dom at $target, as HTML
	 * ($dom and $target already escaped). A bare domain cannot take a CNAME at
	 * most registrars, so a hostname target asks for its address, or an
	 * ALIAS/ANAME record where the registrar offers one.
	 */
	private static function dns_instruction_html(string $dom, string $target, string $rtype, bool $at_registrar): string {
		$lead = $at_registrar ? 'At your domain registrar, ' : '';
		if ($rtype === '') {
			return '<p>' . ($at_registrar ? $lead . 'point' : 'Point') . " <code>{$dom}</code> at the server <strong>{$target}</strong>: add an "
				. "<strong>A record</strong> with that server's address (your hosting provider's control panel shows it), "
				. "or an <strong>ALIAS</strong> or <strong>ANAME</strong> record to <code>{$target}</code> if your registrar "
				. "offers one.</p>\n";
		}
		return '<p>' . ($at_registrar ? $lead . 'add' : 'Add') . " this <strong>{$rtype} record</strong> for <code>{$dom}</code> pointing to:</p>\n"
			. "<p style=\"font-size:1.5em;text-align:center;font-weight:bold;letter-spacing:.05em;background:#f4f4f4;"
			. "padding:12px;border-radius:4px\">{$target}</p>\n";
	}

	/** Did this plane register the provision's domain (a registration row on its order)? */
	public static function plane_registered_domain($provision): bool {
		$item_id = $provision->local_order_item_id();
		if ($item_id <= 0 || !class_exists('MultiRegisteredDomain')) {
			return false;
		}
		$rows = new MultiRegisteredDomain(['external_order_item_id' => $item_id, 'deleted' => false]);
		foreach ($rows as $row) {
			return true;
		}
		return false;
	}

	/**
	 * $dns_list_url: where the buyer's whole DNS list is shown, for a site we
	 * built on its buyer's own domain; the email then names that one step and
	 * no record of its own.
	 */
	private static function build_welcome_email_body($domain, $host_ip, $user_name, $dns_list_url = '') {
		$name      = htmlspecialchars($user_name);
		$dom       = htmlspecialchars($domain);
		$ip        = htmlspecialchars($host_ip);
		$dns_block = self::dns_instruction_html($dom, $ip, self::dns_record_type((string)$host_ip), false);
		$login_url = htmlspecialchars('https://' . $domain . '/admin');
		$closing   = SmHosting::buyer_mail_closing();
		if ($dns_list_url !== '') {
			$list = htmlspecialchars($dns_list_url);
			return <<<HTML
<html><body style="font-family:sans-serif;max-width:600px;margin:0 auto;padding:20px;color:#333">
<h2 style="color:#1a1a1a">Your site is ready!</h2>
<p>Hi {$name},</p>
<p>Your Joinery site for <strong>{$dom}</strong> has been installed successfully.</p>

<h3>Next step: add your DNS records</h3>
<p><a href="{$list}">Your sites page</a> lists every record, all together, within a few minutes of this email: the one that points your domain at your site, and the ones for its email. Add them where your domain is registered. DNS changes typically take a few minutes to a few hours, and HTTPS is provisioned automatically once your domain points at the site.</p>

<h3>Log in</h3>
<p>After DNS resolves, your admin panel is at:<br>
<a href="{$login_url}">{$login_url}</a></p>

{$closing}
</body></html>
HTML;
		}
		$login_url = htmlspecialchars('https://' . $domain . '/admin');

		return <<<HTML
<html><body style="font-family:sans-serif;max-width:600px;margin:0 auto;padding:20px;color:#333">
<h2 style="color:#1a1a1a">Your site is ready!</h2>
<p>Hi {$name},</p>
<p>Your Joinery site for <strong>{$dom}</strong> has been installed successfully.</p>

<h3>Next step: point your DNS</h3>
{$dns_block}<p>DNS changes typically propagate in a few minutes to a few hours. Once your domain resolves to that IP, HTTPS will be provisioned automatically — no action needed on your part.</p>

<h3>Log in</h3>
<p>After DNS resolves, your admin panel is at:<br>
<a href="{$login_url}">{$login_url}</a></p>

{$closing}
</body></html>
HTML;
	}

	/**
	 * The hosted welcome: the site's address, and where the first password is.
	 *
	 * THE PASSWORD IS NOT IN THIS EMAIL. Email is a copy that lives in somebody
	 * else's system indefinitely, and this one is going to an address that was
	 * typed at a checkout. The password is shown once, behind a sign-in, on the
	 * buyer's own sites page — which erases it as it shows it.
	 */
	private static function build_hosted_welcome_email_body($domain, $user_name, $sites_url, $has_password, $dns_ip = '') {
		$name      = htmlspecialchars($user_name);
		$dom       = htmlspecialchars($domain);
		$login_url = htmlspecialchars('https://' . $domain . '/admin');
		$sites     = htmlspecialchars($sites_url);
		$closing   = SmHosting::buyer_mail_closing();

		$password_block = $has_password && $sites_url !== ''
			? "<h3>Your password</h3>\n<p>For safety it is not in this email. Sign in to your account "
				. "and open <a href=\"{$sites}\">your sites</a> — it is shown there once, and your site "
				. "will ask you to choose your own as soon as you use it.</p>"
			: "<h3>Your password</h3>\n<p>Use the <strong>Forgot password</strong> link at "
				. "<a href=\"{$login_url}\">{$login_url}</a> with this email address to set one.</p>";

		// The buyer's own domain: the address record now, and the email
		// records the sites page lists once mail setup has them. A domain
		// this plane registered needs nothing.
		$intro = $dns_ip !== ''
			? "<p>Your site for <strong>{$dom}</strong> is built, and its server is running. Next, where your "
				. "domain is registered, add its DNS records.</p>\n"
				. "<h3>Add your DNS records</h3>\n"
				. "<p>" . ($sites !== '' ? "<a href=\"{$sites}\">Your sites page</a>" : "Your sites page")
				. " lists every record, all together, within a few minutes of this email: the one that points your "
				. "domain at your site, and the ones for its email. Until they are in place your site has no address "
				. "and no security certificate. DNS changes typically take a few minutes to a few hours.</p>"
			: "<p>Your site is live at <strong><a href=\"https://{$dom}\">https://{$dom}</a></strong>. The server and\n"
				. "its email are set up and running — there is no DNS record to add and nothing\n"
				. "to install.</p>\n<p><strong>About your domain:</strong> " . SmHosting::registrar_verify_line() . "</p>";

		return <<<HTML
<html><body style="font-family:sans-serif;max-width:600px;margin:0 auto;padding:20px;color:#333">
<h2 style="color:#1a1a1a">Your site is ready!</h2>
<p>Hi {$name},</p>
{$intro}

<h3>Log in</h3>
<p><a href="{$login_url}">{$login_url}</a> — your username is this email address.</p>

{$password_block}

<h3>Your backups</h3>
<p>Offsite backups are included, and they start once you make your recovery key. Your site's setup asks for it soon after you sign in. The key locks your backups so that only you can open them, so nobody here can make it for you.</p>

{$closing}
</body></html>
HTML;
	}

	/**
	 * Record what a provision_certificate job actually achieved.
	 *
	 * THE JOB'S STATUS DOES NOT ANSWER THIS, and that is the whole reason this
	 * handler is more than a status copy. setup_ssl.sh ends `return 0` on every
	 * branch by design — issued, fell back to DNS-01, or found no challenge path
	 * at all — so that a site which cannot get a certificate stays on HTTP
	 * rather than failing its install. A handler that read 'completed' as
	 * success would set this node's SSL to active while it holds nothing, and
	 * nothing on the dashboard would look wrong.
	 *
	 * SslProvisionOutcome reads the output and separates the states that need
	 * different things from a person — in particular a missing
	 * /etc/letsencrypt/{provider}.ini, which is one file away from working and
	 * which the script has already named — so the recorded result can say which
	 * one it was instead of "completed".
	 */
	private static function process_provision_certificate($job) {
		// A container's certificate is issued by its HOST's agent, so the job
		// is filed against the host and names the site it was for. Stamp that
		// node, never the one the job ran on.
		$params = $job->get('mjb_parameters');
		if (is_string($params)) { $params = json_decode($params, true); }
		$node_id = (is_array($params) && !empty($params['for_node_id']))
			? (int)$params['for_node_id']
			: $job->get('mjb_mgn_managed_node_id');
		if (!$node_id) return;

		try {
			$node = new ManagedNode($node_id, TRUE);
		} catch (Exception $e) { return; }

		$outcome = SslProvisionOutcome::classify($job->get('mjb_output') ?: '');
		$result  = [
			'ssl_outcome' => $outcome['state'],
			'detail'      => $outcome['detail'],
			'ssl_state'   => $node->get('mgn_ssl_state'),
		];

		// A job that never ran tells us nothing about the certificate; only the
		// terminal-failure fact is recorded.
		if ($job->get('mjb_status') !== 'completed') {
			$job->set('mjb_result', json_encode($result));
			$job->save();
			return;
		}

		if (!SslProvisionOutcome::is_issued($outcome['state'])) {
			$result['needs_operator'] = SslProvisionOutcome::needs_operator($outcome['state']);
			$job->set('mjb_result', json_encode($result));
			$job->save();
			return;
		}

		$was_active = ($node->get('mgn_ssl_state') === 'active');
		$node->set('mgn_ssl_state', 'active');
		$node->save();

		$result['ssl_state'] = 'active';
		$result['challenge'] = $outcome['challenge'];

		// Reverse DNS, on first issuance only, and only where the certificate is
		// itself the evidence. HTTP-01 cannot have succeeded unless the domain
		// resolves to this box, which is exactly the precondition the PTR
		// provider checks. DNS-01 proves control of the zone and says nothing
		// about where the name points — on a Cloudflare-proxied domain the A
		// records are Cloudflare's, which is what the provider would reject.
		// Best-effort: a stale grant leaves the PTR to the Setup tab checklist,
		// and a later custom PTR is never overwritten by a renewal.
		// A site in a container answers at its host's address, which every site
		// there shares: that address's reverse DNS is the host's, never one site's.
		if (!$was_active && $outcome['challenge'] === SslProvisionOutcome::CHALLENGE_HTTP_01
				&& trim((string)$node->get('mgn_container_name')) === '') {
			$rdns_domain = is_array($params) && !empty($params['domain'])
				? $params['domain']
				: (parse_url($node->get('mgn_site_url') ?: '', PHP_URL_HOST) ?: '');
			if ($rdns_domain && !filter_var($rdns_domain, FILTER_VALIDATE_IP)) {
				require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeReverseDns.php'));
				$result['rdns_attempt'] = NodeReverseDns::setQuietly($node, $rdns_domain);
			}
		}

		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * Record a routing-probe placement.
	 *
	 * The one fact here worth more than the status is `replaced`. The node
	 * overwrites an existing token on purpose — refusing would wedge a domain
	 * permanently whenever a probe died between place and clear — but a
	 * replacement still means either that an earlier probe leaked or that two
	 * are racing on one node, and both are worth knowing BEFORE somebody starts
	 * debugging it as a Cloudflare problem. So it is logged, not just stored.
	 */
	private static function process_ssl_probe_place($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');

		$result = ['placed' => false];
		if (is_array($data) && array_key_exists('placed', $data)) {
			$result = [
				'placed'   => (bool)$data['placed'],
				'replaced' => !empty($data['replaced']),
				'filename' => $data['filename'] ?? null,
			];
			if (!empty($data['replaced'])) {
				error_log('JobResultProcessor: SSL routing probe on node '
					. $job->get('mjb_mgn_managed_node_id') . ' replaced a token that was already there — '
					. 'an earlier probe did not clean up, or two are in flight.');
			}
		}

		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * Record a routing-probe cleanup.
	 *
	 * Nothing to clear is success, not a failure: the request names an end state
	 * — no probe token on this node — and a file already gone satisfies it. The
	 * result keeps `was_present` for anyone who cares which of the two happened.
	 */
	private static function process_ssl_probe_clear($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');

		$result = ['cleared' => false];
		if (is_array($data) && array_key_exists('cleared', $data)) {
			$result = [
				'cleared'     => true,
				'was_present' => (bool)$data['cleared'],
				'filename'    => $data['filename'] ?? null,
			];
		}

		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * managed_domain_prepare: the mail DNS the node says its own topology needs.
	 *
	 * The utility prints ONE JSON line — {"ok":…,"dkim_ready":…,"records":[…]} —
	 * and the agent wraps that text inside its own envelope, so the line is
	 * behind escaped newlines that no /m anchor matches. Unwrap first, then read
	 * the LAST decodable line: anything before it is noise from the site's own
	 * bootstrap.
	 *
	 * ok:false and dkim_ready:false are both recorded rather than flattened into
	 * a failure. They are different facts and the caller branches on both: a
	 * refusal is retried, while records without DKIM are published anyway — MX
	 * and SPF are what make mail arrive — and the step is left open so the
	 * signing key still gets published later.
	 */
	private static function process_managed_domain_prepare($job) {
		$output = (string)($job->get('mjb_output') ?: '');

		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && isset($data['output'])) {
			$output = (string)$data['output'];
		}

		$payload = null;
		$lines = array_values(array_filter(array_map('trim', explode("\n", $output)), 'strlen'));
		for ($i = count($lines) - 1; $i >= 0; $i--) {
			$decoded = json_decode($lines[$i], true);
			if (is_array($decoded) && array_key_exists('ok', $decoded)) {
				$payload = $decoded;
				break;
			}
		}

		if ($payload === null) {
			// A node that answered something unreadable. Recorded as measured:
			// false rather than invented, so the caller retries instead of
			// publishing a record set nobody described.
			$job->set('mjb_result', json_encode(['answered' => false]));
			$job->save();
			return;
		}

		$job->set('mjb_result', json_encode([
			'answered'    => true,
			'ok'          => !empty($payload['ok']),
			'dkim_ready'  => !empty($payload['dkim_ready']),
			'records'     => is_array($payload['records'] ?? null) ? $payload['records'] : [],
			'error'       => (string)($payload['error'] ?? ''),
			'reason'      => (string)($payload['reason'] ?? ''),
		]));
		$job->save();
	}

	/**
	 * managed_domain_notice: intentionally thin, like restart_agent.
	 *
	 * There is nothing to fold. The script writes four settings and says so;
	 * whether it did is the job's own terminal status, which process()'s
	 * backstop already records. The handler exists so processable_types() lists
	 * the type deliberately rather than by omission — without one the dashboard
	 * sweep skips it and a terminal notice job keeps mjb_result NULL forever,
	 * which is how the sweep re-processes a job on every render.
	 *
	 * It matters more here than for restart_agent: ManagedDomainWatch decides
	 * whether to re-push by looking for the last COMPLETED notice job, so a job
	 * the sweep never finishes is a push that repeats every tick.
	 */
	private static function process_managed_domain_notice($job) {
		// Deliberately empty: see the docblock.
	}

	/**
	 * fleet_enroll: the site's fleet credentials were seeded (or not).
	 *
	 * The secret half of the key pair rode the job row to the node. Once the
	 * node has answered — either way — it is blanked here, so the plaintext
	 * does not outlive the job. ProvisionCustomerCloud reads `seeded`.
	 */
	private static function process_fleet_enroll($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = is_array($data) && isset($data['output']) ? (string)$data['output'] : (string)($job->get('mjb_output') ?: '');
		self::blank_secret_params($job, ['secret_key']);
		$job->set('mjb_result', json_encode([
			'seeded' => ($job->get('mjb_status') === 'completed' && strpos($text, 'FLEET_ENROLL=ok') !== false),
		]));
		$job->save();
	}

	/**
	 * hosted_mail_settings: the site was given its mail credentials, or not.
	 *
	 * The SMTP password rode the job row to the node. Once the node has
	 * answered — either way — it is blanked here, so the plaintext does not
	 * outlive the job that delivered it. The plane keeps no copy: the next
	 * attempt mints a fresh credential rather than re-sending this one, which
	 * is a better property than a password sitting in a job table.
	 */
	private static function process_hosted_mail_settings($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = is_array($data) && isset($data['output'])
			? (string)$data['output'] : (string)($job->get('mjb_output') ?: '');
		self::blank_secret_params($job, ['password']);
		$job->set('mjb_result', json_encode([
			'configured' => ($job->get('mjb_status') === 'completed'
				&& strpos($text, 'HOSTED_MAIL_SETTINGS=ok') !== false),
		]));
		$job->save();
	}

	/**
	 * hosted_ai_settings: the site was given its AI credit key, or not.
	 *
	 * The key rode the job row to the node. Once the node has answered, either
	 * way, it is blanked here, so it does not outlive the job that delivered
	 * it. The plane keeps no copy: a retry mints a fresh key and deletes this
	 * one at TrustedRouter.
	 */
	private static function process_hosted_ai_settings($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = is_array($data) && isset($data['output'])
			? (string)$data['output'] : (string)($job->get('mjb_output') ?: '');
		self::blank_secret_params($job, ['api_key']);
		$job->set('mjb_result', json_encode([
			'configured' => ($job->get('mjb_status') === 'completed'
				&& strpos($text, 'HOSTED_AI_SETTINGS=ok') !== false),
		]));
		$job->save();
	}

	/**
	 * hosted_plan_notice: intentionally thin, like managed_domain_notice.
	 *
	 * There is nothing to fold — the script writes five settings and says so.
	 * The handler exists so processable_types() lists the type deliberately
	 * rather than by omission: without one the dashboard sweep skips it, a
	 * terminal job keeps mjb_result NULL for ever, and HostedTrialWatch — which
	 * decides whether to re-push by looking for the last COMPLETED notice job —
	 * would re-file the same banner on every tick.
	 */
	private static function process_hosted_plan_notice($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = is_array($data) && isset($data['output'])
			? (string)$data['output'] : (string)($job->get('mjb_output') ?: '');
		$job->set('mjb_result', json_encode([
			'shown' => ($job->get('mjb_status') === 'completed'
				&& strpos($text, 'HOSTED_PLAN_NOTICE=ok') !== false),
		]));
		$job->save();
	}

	/**
	 * Blank named parameters out of both places a primitive job carries them:
	 * the envelope the node read (mjb_commands) and the plane's own record
	 * (mjb_parameters). The value is replaced, not removed, so the row still
	 * says what shape the job had.
	 */
	private static function blank_secret_params($job, array $names) {
		foreach (['mjb_commands', 'mjb_parameters'] as $column) {
			$raw = $job->get($column);
			$decoded = is_string($raw) ? json_decode($raw, true) : $raw;
			if (!is_array($decoded)) continue;
			$changed = false;
			foreach ($names as $name) {
				if (isset($decoded['params'][$name]) && $decoded['params'][$name] !== '') {
					$decoded['params'][$name] = '';
					$changed = true;
				}
				if (isset($decoded[$name]) && $decoded[$name] !== '') {
					$decoded[$name] = '';
					$changed = true;
				}
			}
			if ($changed) {
				$job->set($column, json_encode($decoded));
			}
		}
	}

	/**
	 * Parse list_backups output into a local-file list. Cloud listings are
	 * fetched web-server-side at display time via S3Signer::list(), merged by
	 * BackupListHelper.
	 *
	 * Handles both transports:
	 *   - API path: JSON envelope with data.files[] (already structured).
	 *   - SSH path: LOCAL|size_bytes|mtime_epoch|filepath lines.
	 */
	private static function process_list_backups($job) {
		$output = $job->get('mjb_output') ?: '';
		$files = [];

		$api_data = self::extract_api_envelope_data($output);
		if (is_array($api_data) && isset($api_data['files']) && is_array($api_data['files'])) {
			$files = $api_data['files'];
		} elseif (preg_match_all('/^LOCAL\|(\d+)\|(\d+)\|(.+)$/m', $output, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $m) {
				$path = trim($m[3]);
				$filename = basename($path);
				$size_bytes = intval($m[1]);
				$mtime = intval($m[2]);
				$files[] = [
					'filename' => $filename,
					'size' => self::format_size($size_bytes),
					'size_bytes' => $size_bytes,
					'date' => gmdate('Y-m-d', $mtime),
					'mtime' => $mtime,
					'local_path' => $path,
					'cloud_path' => null,
					'location' => 'local',
				];
			}
		}

		usort($files, function($a, $b) { return ($b['mtime'] ?? 0) - ($a['mtime'] ?? 0); });

		$job->set('mjb_result', json_encode(['files' => $files]));
		$job->save();
	}

	/** The most bytes of log text a site_log result keeps; the node's own output cap, mirrored. */
	const LOG_EXCERPT_MAX_BYTES = 65536;
	/** The most columns a log_table_tail result keeps; every table the node knows has fewer. */
	const LOG_TABLE_MAX_COLUMNS = 32;
	/** The longest a single cell of a log_table_tail result may be. */
	const LOG_TABLE_MAX_CELL = 4096;

	/**
	 * A site_log job's result is the node's envelope, reduced to the keys the
	 * job page renders and bounded on intake (specs/agent_log_access.md §4).
	 * The node redacted the text before it left; nothing here undoes that, and
	 * the page's own redactor is the second pass. An unreadable envelope
	 * records read=false rather than nothing, so the job never looks
	 * unprocessed and the page says plainly that no excerpt came back.
	 */
	private static function process_site_log($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !array_key_exists('text', $data)) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$text = is_string($data['text']) ? $data['text'] : '';
		$truncated_here = strlen($text) > self::LOG_EXCERPT_MAX_BYTES;
		if ($truncated_here) {
			$text = substr($text, 0, self::LOG_EXCERPT_MAX_BYTES);
		}
		$file = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($data['file'] ?? '')));
		$job->set('mjb_result', json_encode([
			'read'           => true,
			'file'           => substr($file, 0, 64),
			'previous'       => !empty($data['previous']),
			'present'        => !empty($data['present']),
			// host_converger on a data-root host: the unit logs to the journal (agent 1.132.0).
			'journal'        => !empty($data['journal']),
			'size_bytes'     => max(0, (int)($data['size_bytes'] ?? 0)),
			'modified_time'  => substr(preg_replace('/[^0-9TZ:\- ]/', '', (string)($data['modified_time'] ?? '')), 0, 32),
			'lines_returned' => max(0, min((int)($data['lines_returned'] ?? 0), JobCommandBuilder::LOG_MAX_COUNT)),
			'truncated'      => !empty($data['truncated']) || $truncated_here,
			'text'           => $text,
		]));
		$job->save();
	}

	/**
	 * A site_log_count job's result: per known marker its count, first and
	 * last time and at most three redacted sample lines, and how far back the
	 * read reached. Marker names not in JobCommandBuilder::SITE_LOG_COUNT_MARKERS
	 * are dropped; covers_since is kept exactly as the node said it.
	 */
	private static function process_site_log_count($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !isset($data['markers']) || !is_array($data['markers'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$time = function ($v) {
			return substr(preg_replace('/[^0-9TZ:\-+ ]/', '', (string)$v), 0, 32);
		};
		$markers = [];
		foreach (JobCommandBuilder::SITE_LOG_COUNT_MARKERS as $name => $label) {
			$m = is_array($data['markers'][$name] ?? null) ? $data['markers'][$name] : [];
			$samples = [];
			foreach (array_slice(is_array($m['samples'] ?? null) ? $m['samples'] : [], 0, 3) as $s) {
				if (is_string($s)) {
					$samples[] = substr($s, 0, 400);
				}
			}
			$markers[$name] = [
				'count'   => max(0, (int)($m['count'] ?? 0)),
				'first'   => $time($m['first'] ?? ''),
				'last'    => $time($m['last'] ?? ''),
				'samples' => $samples,
			];
		}
		// Only the names the node can read: the error log, the scheduled-task
		// log, and their numbered rotations.
		$log_file = '/^(error|cron_scheduled_tasks)\.log(\.[0-9]{1,2}(\.gz)?)?$/';
		$files = [];
		foreach (array_slice(is_array($data['files_read'] ?? null) ? $data['files_read'] : [], 0, 30) as $f) {
			if (is_string($f) && preg_match($log_file, $f)) {
				$files[] = $f;
			}
		}
		// Each log's own coverage, so a short read names the log that fell short.
		$logs = [];
		foreach (['error', 'cron_scheduled_tasks'] as $log) {
			$l = is_array($data['logs'][$log] ?? null) ? $data['logs'][$log] : null;
			if ($l === null) {
				continue;
			}
			$logs[$log] = [
				'present'      => !empty($l['present']),
				'covers_since' => ($l['covers_since'] ?? false) === true,
				'covered_from' => $time($l['covered_from'] ?? ''),
				'not_covered'  => substr((string)($l['not_covered'] ?? ''), 0, 300),
			];
		}
		$job->set('mjb_result', json_encode([
			'read'            => true,
			'since'           => $time($data['since'] ?? ''),
			'present'         => !empty($data['present']),
			'covers_since'    => ($data['covers_since'] ?? false) === true,
			'covered_from'    => $time($data['covered_from'] ?? ''),
			'not_covered'     => substr((string)($data['not_covered'] ?? ''), 0, 300),
			'files_read'      => $files,
			'bytes_read'      => max(0, (int)($data['bytes_read'] ?? 0)),
			'lines_in_window' => max(0, (int)($data['lines_in_window'] ?? 0)),
			'logs'            => $logs,
			'markers'         => $markers,
		]));
		$job->save();
	}

	/**
	 * A log_table_tail job's result: the node's columns and rows, kept only as
	 * far as the plane's own caps (LOG_MAX_COUNT rows, LOG_TABLE_MAX_COLUMNS
	 * columns, LOG_TABLE_MAX_CELL per cell) and with every cell reduced to a
	 * scalar, so the page renders a table it can bound rather than whatever
	 * shape the node chose to send.
	 */
	private static function process_log_table_tail($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !isset($data['rows']) || !is_array($data['rows'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$columns = [];
		foreach ((is_array($data['columns'] ?? null) ? $data['columns'] : []) as $c) {
			if (!is_scalar($c)) { continue; }
			$columns[] = substr(preg_replace('/[^A-Za-z0-9_]/', '', (string)$c), 0, 64);
			if (count($columns) >= self::LOG_TABLE_MAX_COLUMNS) { break; }
		}
		// An event read (agent 1.113.0) is one kind of row and may carry more
		// of them; the event must be one this plane asks for.
		$event = (string)($data['event'] ?? '');
		$event = array_key_exists($event, JobCommandBuilder::LOG_EVENTS) ? $event : null;
		$max_rows = $event !== null ? JobCommandBuilder::LOG_EVENT_MAX_COUNT : JobCommandBuilder::LOG_MAX_COUNT;
		$hours = isset($data['hours']) && is_numeric($data['hours'])
			? max(1, min(JobCommandBuilder::LOG_MAX_HOURS, (int)$data['hours'])) : null;
		// The window's near end (agent 1.139.0), so the page and ask_node can say
		// which hours the rows came from.
		$older_than = isset($data['older_than_hours']) && is_numeric($data['older_than_hours'])
			? max(1, min(JobCommandBuilder::LOG_MAX_HOURS - 1, (int)$data['older_than_hours'])) : null;
		// The kind an error read was narrowed to, when it is one this plane asks for.
		$kind = (string)($data['kind'] ?? '');
		$kind = array_key_exists($kind, JobCommandBuilder::LOG_ERROR_KINDS) ? $kind : null;
		$rows = [];
		$truncated_here = count($data['rows']) > $max_rows;
		foreach (array_slice($data['rows'], 0, $max_rows) as $row) {
			if (!is_array($row)) { continue; }
			$kept = [];
			foreach ($columns as $c) {
				$v = $row[$c] ?? null;
				if (is_bool($v) || $v === null) {
					$kept[$c] = $v;
				} elseif (is_int($v) || is_float($v)) {
					$kept[$c] = $v;
				} else {
					$kept[$c] = substr(is_scalar($v) ? (string)$v : json_encode($v), 0, self::LOG_TABLE_MAX_CELL);
				}
			}
			$rows[] = $kept;
		}
		$table = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($data['table'] ?? '')));
		$job->set('mjb_result', json_encode([
			'read'          => true,
			'table'         => substr($table, 0, 64),
			'columns'       => $columns,
			'event'         => $event,
			'kind'          => $kind,
			'hours'         => $hours,
			'older_than_hours' => $older_than,
			'rows_returned' => count($rows),
			'rows'          => $rows,
			'truncated'     => !empty($data['truncated']) || $truncated_here,
		]));
		$job->save();
	}

	/**
	 * Process delete_backup result.
	 */
	private static function process_delete_backup($job) {
		$output = $job->get('mjb_output') ?: '';

		// The primitive reports a structured result; the SSH steps printed
		// marker lines. Read the structure first — a primitive job carries no
		// LOCAL_DELETE_OK, so grepping alone would record a successful delete
		// as a failed one and the tab would keep showing a file that is gone.
		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && array_key_exists('deleted', $data)) {
			$job->set('mjb_result', json_encode([
				// Deleted, or already absent: both mean the file is not there,
				// which is what was asked for. 'deleted' distinguishes them for
				// anyone who cares which happened.
				'local_deleted' => true,
				'was_present'   => (bool)$data['deleted'],
				'filename'      => $data['filename'] ?? null,
				'freed_bytes'   => $data['freed_bytes'] ?? null,
				// The node never deletes a cloud object — that credential stays
				// on this plane, and backup_actions_logic does it in-process
				// before the job is ever created.
				'cloud_deleted' => false,
			]));
			$job->save();
			return;
		}

		$result = [
			'local_deleted' => strpos($output, 'LOCAL_DELETE_OK') !== false,
			'cloud_deleted' => strpos($output, 'CLOUD_DELETE_OK') !== false,
		];

		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * Process recovery_key_report result: fold the node's answer into its stored
	 * status, where RecoveryKeyFleet and every backup builder read it.
	 *
	 * It writes into mgn_last_status_data rather than a column of its own so both
	 * transports leave the same shape: the SSH check_status merges the identical
	 * keys from the identical parser. A reader cannot tell — and should not have
	 * to — which route measured it.
	 */
	private static function process_recovery_key_report($job) {
		$output = $job->get('mjb_output') ?: '';

		// Script primitives return their text inside the agent's JSON envelope,
		// so the RECOVERY_KEY= line is behind escaped newlines that no /m anchor
		// will match. Unwrap before parsing.
		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && isset($data['output'])) {
			$output = (string)$data['output'];
		}

		$recovery = self::parse_recovery_key_token($output);
		if ($recovery !== null) {
			$recovery += self::parse_backup_keys_tokens($output);
		}
		if ($recovery === null) {
			// A node too old to carry the tool, or one that answered something
			// unreadable. Record that we asked and got nothing, and change no
			// stored fact: a silent node is not a node without a key.
			$job->set('mjb_result', json_encode(['measured' => false]));
			$job->save();
			return;
		}

		$node_id = $job->get('mjb_mgn_managed_node_id');
		if ($node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);

				// The third writer of the status blob, and it measures exactly two
				// keys. Through the same fold as the other two: it stamps only what
				// it measured, everything else keeps the stamp it already had, and
				// the recovery keys stop being listed as inherited because this job
				// is the measurement they were waiting for.
				$transport = $job->isPrimitiveJob() ? 'primitive' : 'ssh';
				$status = self::fold_status_data(
					$node->get('mgn_last_status_data'), $recovery, $transport);

				$node->set('mgn_last_status_data', json_encode($status));
				if (isset($recovery['backup_recovery_fpr'])) {
					$node->set('mgn_backup_recovery_fpr', $recovery['backup_recovery_fpr']);
					$node->set('mgn_backup_recovery_public_key', self::recovery_public_key_of($recovery));
				}
				$node->save();
			} catch (Exception $e) {
				// The node record is gone or unreadable; the job result below
				// still records what the node said.
			}
		}

		$job->set('mjb_result', json_encode(array_merge(['measured' => true], $recovery)));
		$job->save();
	}

	/**
	 * A site_census job: the node's count of its rows, files and sealed secrets
	 * (SiteCensus), kept in mjb_result for SiteCensus::compare() against another
	 * node's. It is the node's word about itself, and is only ever compared,
	 * never folded into the node's stored status.
	 *
	 * An answer with no census line (an error, an older node) records that it
	 * was asked and got none, with the script's own error line if it printed one.
	 */
	private static function process_site_census($job) {
		$output = $job->get('mjb_output') ?: '';
		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && isset($data['output'])) {
			$output = (string)$data['output'];
		}
		$census = SiteCensus::parse_output($output);
		if ($census === null) {
			$error = preg_match('/^ERROR: (.{1,500})$/m', $output, $m) ? $m[1] : '';
			$job->set('mjb_result', json_encode(['measured' => false, 'error' => $error]));
		} else {
			$job->set('mjb_result', json_encode(['measured' => true, 'census' => $census]));
		}
		$job->save();
	}

	/**
	 * A copy_export job: the bundle a source sealed to its copy's key and
	 * signed (specs/site_copy.md WP4), kept in mjb_result for the copy's
	 * copy_import, with what it says it holds. This plane cannot open it and
	 * passes it on as it came; the copy refuses it if a byte changed. And where
	 * the source's owner agreed the site may forward its visitors (forward_to).
	 *
	 * An answer with no bundle (a refusal, a decline on the source's own
	 * page, an expired approval) records that none was made.
	 */
	private static function process_copy_export($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$bundle = is_array($data) ? (string)($data['bundle'] ?? '') : '';
		if ($bundle === '' || strlen($bundle) > JobCommandBuilder::COPY_EXPORT_MAX_BUNDLE) {
			$job->set('mjb_result', json_encode(['exported' => false]));
			$job->save();
			return;
		}
		$certificates = array();
		foreach ((array)($data['certificates'] ?? array()) as $name) {
			if (is_string($name) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,252}$/', $name)) {
				$certificates[] = $name;
			}
		}
		$job->set('mjb_result', json_encode([
			'exported'           => true,
			'bundle'             => $bundle,
			'chain_id'           => preg_match('/^chain-[0-9_]{1,58}$/', (string)($data['chain_id'] ?? '')) ? (string)$data['chain_id'] : '',
			'manifest_sha256'    => preg_match('/^[0-9a-f]{64}$/', (string)($data['manifest_sha256'] ?? '')) ? (string)$data['manifest_sha256'] : '',
			'target_fingerprint' => preg_match('/^[0-9a-f]{16}$/', (string)($data['target_fingerprint'] ?? '')) ? (string)$data['target_fingerprint'] : '',
			'certificates'       => array_slice($certificates, 0, 50),
			'dkim_keys'          => max(0, (int)($data['dkim_keys'] ?? 0)),
			'issued'             => substr((string)($data['issued'] ?? ''), 0, 40),
			'forward_to'         => array_slice(array_values(array_filter((array)($data['forward_to'] ?? array()), function ($a) {
				return is_string($a) && filter_var($a, FILTER_VALIDATE_IP) !== false;
			})), 0, 2),
		]));
		$job->save();
	}

	/**
	 * A copy_vouch job: the frozen source's signed vouch for its newest
	 * manifest (specs/site_copy.md B44), kept for the copy's copy_take_vouch.
	 * It carries no secret; the copy refuses it if a byte changed.
	 */
	private static function process_copy_vouch($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$vouch = ((string)$job->get('mjb_status') === 'completed' && is_array($data)) ? (string)($data['vouch'] ?? '') : '';
		if ($vouch === '' || strlen($vouch) > JobCommandBuilder::COPY_VOUCH_MAX) {
			$job->set('mjb_result', json_encode(['vouched' => false]));
			$job->save();
			return;
		}
		$job->set('mjb_result', json_encode([
			'vouched'         => true,
			'vouch'           => $vouch,
			'chain_id'        => preg_match('/^chain-[0-9_]{1,58}$/', (string)($data['chain_id'] ?? '')) ? (string)$data['chain_id'] : '',
			'manifest_sha256' => preg_match('/^[0-9a-f]{64}$/', (string)($data['manifest_sha256'] ?? '')) ? (string)$data['manifest_sha256'] : '',
			'uploaded'        => substr((string)($data['uploaded'] ?? ''), 0, 40),
			'issued'          => substr((string)($data['issued'] ?? ''), 0, 40),
		]));
		$job->save();
	}

	/** The vouch a finished copy_vouch job kept, or null when it made none. */
	public static function vouch_of($job): ?string {
		if ((string)$job->get('mjb_job_type') !== 'copy_vouch') {
			return null;
		}
		$result = json_decode((string)$job->get('mjb_result'), true);
		return (is_array($result) && !empty($result['vouched']) && is_string($result['vouch'] ?? null))
			? $result['vouch'] : null;
	}

	/**
	 * copy_import: what the copy took, and the path that sets its look cookie
	 * (agent 1.50.0+), which the copy page shows the owner as the look link.
	 */
	private static function process_copy_import($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$ok = (string)$job->get('mjb_status') === 'completed' && is_array($data);
		$chains = array();
		foreach ((array)($ok ? ($data['chains'] ?? array()) : array()) as $c) {
			if (is_string($c) && preg_match('/^chain-[0-9_]{1,58}$/', $c)) {
				$chains[] = $c;
			}
		}
		$look = $ok ? (string)($data['look_path'] ?? '') : '';
		$job->set('mjb_result', json_encode([
			'imported'   => $ok,
			'chains'     => array_slice($chains, 0, 20),
			'host_files' => $ok ? max(0, (int)($data['host_files'] ?? 0)) : 0,
			'look_path'  => preg_match('#^/\.joinery-look/[0-9a-f]{32}$#', $look) ? $look : '',
		]));
		$job->save();
	}

	/**
	 * copy_look (site_copy.md WP10): the path that lets the owner past a
	 * dormant copy's quiet state, to the copy's own page.
	 */
	private static function process_copy_look($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$look = ((string)$job->get('mjb_status') === 'completed' && is_array($data)) ? (string)($data['look_path'] ?? '') : '';
		$job->set('mjb_result', json_encode([
			'look_path' => preg_match('#^/\.joinery-look/[0-9a-f]{32}$#', $look) ? $look : '',
		]));
		$job->save();
	}

	/**
	 * copy_take_key (site_copy.md WP10): which chain's key a copy made from
	 * backups took, once its owner opened it on the copy's own page, and when
	 * its storage provider says the backup was stored. Facts only: the key
	 * stays on the copy.
	 */
	private static function process_copy_take_key($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$ok = (string)$job->get('mjb_status') === 'completed' && is_array($data);
		$rfc3339 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';
		$job->set('mjb_result', json_encode([
			'chain_id'             => $ok && preg_match('/^chain-[0-9_]{1,58}$/', (string)($data['chain_id'] ?? '')) ? (string)$data['chain_id'] : '',
			'manifest_sha256'      => $ok && preg_match('/^[0-9a-f]{64}$/', (string)($data['manifest_sha256'] ?? '')) ? (string)$data['manifest_sha256'] : '',
			'recovery_fingerprint' => $ok && preg_match('/^[0-9a-f]{64}$/', (string)($data['recovery_fingerprint'] ?? '')) ? (string)$data['recovery_fingerprint'] : '',
			// What the copy read at the backup's provider (specs/storage_targets.md F7).
			'run_time'             => $ok && preg_match($rfc3339, (string)($data['run_time'] ?? '')) ? (string)$data['run_time'] : '',
			'stored_time'          => $ok && preg_match($rfc3339, (string)($data['stored_time'] ?? '')) ? (string)$data['stored_time'] : '',
			'stored_at'            => $ok ? mb_substr(preg_replace('/[^A-Za-z0-9 ]/', '', (string)($data['stored_at'] ?? '')), 0, 40) : '',
		]));
		$job->save();
	}

	/** The look path a finished copy_import reported, or '' when it reported none. */
	public static function look_path_of($job): string {
		if ((string)$job->get('mjb_job_type') !== 'copy_import') {
			return '';
		}
		$r = json_decode((string)$job->get('mjb_result'), true);
		return is_array($r) ? (string)($r['look_path'] ?? '') : '';
	}

	/**
	 * take_node_id: record what the copy staged. The swap itself is NOT made
	 * here: a processor also runs from page views and sweeps, and a swap the
	 * copy never hears about strands it (it would keep signing as itself
	 * against a row that no longer holds its key). The swap is made only in
	 * the answer to the copy's result, by complete_take_node_id().
	 */
	private static function process_take_node_id($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$staged = (string)$job->get('mjb_status') === 'completed' && is_array($data) && !empty($data['staged']);
		$job->set('mjb_result', json_encode([
			'staged'  => $staged,
			'node_id' => $staged ? (int)($data['node_id'] ?? 0) : 0,
			'taken'   => false,
			'reason'  => $staged ? 'The management node did not answer the result with the swap.'
				: trim((string)$job->get('mjb_error_message')),
		]));
		$job->save();
	}

	/**
	 * The swap a copy's take_node_id result asks for, made while answering that
	 * result (AgentChannelEndpoint::handle_result). Returns the node id the copy
	 * may now take, or 0 when it must stay what it was. The job's result says
	 * which, and why.
	 */
	public static function complete_take_node_id($job): int {
		if ((string)$job->get('mjb_job_type') !== 'take_node_id') {
			return 0;
		}
		$result = json_decode((string)$job->get('mjb_result'), true);
		if (!is_array($result) || empty($result['staged']) || !empty($result['taken'])) {
			return 0;
		}
		$source_id = (int)($result['node_id'] ?? 0);
		try {
			$copy = new ManagedNode((int)$job->get('mjb_mgn_managed_node_id'), TRUE);
			$source = new ManagedNode($source_id, TRUE);
			SiteCopySwap::take_over($source, $copy);
			$result['taken'] = true;
			$result['reason'] = '';
		} catch (Throwable $e) {
			$result['taken'] = false;
			$result['reason'] = mb_substr($e->getMessage(), 0, 500);
		}
		$job->set('mjb_result', json_encode($result));
		$job->save();
		return !empty($result['taken']) ? $source_id : 0;
	}

	/** The bundle a finished copy_export job kept, or null when it made none. */
	public static function bundle_of($job): ?string {
		if ((string)$job->get('mjb_job_type') !== 'copy_export') {
			return null;
		}
		$result = $job->get('mjb_result');
		$result = is_string($result) ? json_decode($result, true) : $result;
		return (is_array($result) && !empty($result['exported']) && is_string($result['bundle'] ?? null))
			? $result['bundle'] : null;
	}

	/** The census a finished site_census job kept, or null when it has none. */
	public static function census_of($job): ?array {
		if ((string)$job->get('mjb_job_type') !== 'site_census') {
			return null;
		}
		$result = json_decode((string)$job->get('mjb_result'), true);
		return (is_array($result) && !empty($result['measured']) && is_array($result['census'] ?? null))
			? $result['census'] : null;
	}

	/**
	 * A host_report job: the machine as its host_report.sh described it.
	 *
	 * The script prints one JSON object; the agent carries it back as the
	 * script primitive's text inside its envelope. It is untrusted input from
	 * the node, so nothing it says is stored as it arrived: sanitise_host_report
	 * rebuilds the object from the keys the plane knows, capping every list and
	 * every string, and anything missing or malformed becomes the string
	 * unknown for that key. The result lands in its own column, never in the
	 * status fold (agent_tier1_recipes.md Q2).
	 *
	 * An answer that is not an object at all — an older script, a refusal, a
	 * node that printed something else — records that it was asked and changes
	 * no stored fact: a silent node is not a node with an empty host.
	 */
	/**
	 * A unit_journal job's result: why one unit is in the state it is in.
	 *
	 * The node printed a bounded JSON object and the agent redacted it before
	 * it left the machine; this keeps the compiled facts as their own kinds
	 * (a state is one of a known set, an exit status is a number) and the
	 * journal as a capped list of capped strings. A hostile node can lie about
	 * its own unit; it cannot put anything but these keys and these kinds of
	 * value on the plane.
	 */
	private static function process_unit_journal($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$decoded = ($text !== '') ? json_decode(trim($text), true) : null;
		if (!is_array($decoded) || !isset($decoded['unit'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}

		$journal = [];
		if (isset($decoded['journal']) && is_array($decoded['journal'])) {
			foreach (array_slice(array_values($decoded['journal']), 0, JobCommandBuilder::LOG_MAX_COUNT) as $line) {
				if (!is_scalar($line)) { continue; }
				$journal[] = substr((string)$line, 0, self::UNIT_JOURNAL_MAX_LINE);
			}
		}

		// A window (unit_journal.sh 1.4): its two ends in seconds and how many
		// lines it holds in all. A count: the marker asked for, from the list,
		// and a number. Anything of another kind is not kept.
		$window = null;
		if (is_array($decoded['window'] ?? null)) {
			$w = $decoded['window'];
			$start = self::host_report_count($w['start_unix'] ?? null);
			$end   = self::host_report_count($w['end_unix'] ?? null);
			if (is_int($start) && is_int($end) && $end >= $start) {
				$window = ['start_unix' => $start, 'end_unix' => $end, 'lines' => self::host_report_count($w['lines'] ?? null)];
			}
		}
		$count = null;
		if (is_array($decoded['count'] ?? null) && is_string($decoded['count']['marker'] ?? null)
				&& array_key_exists($decoded['count']['marker'], JobCommandBuilder::UNIT_JOURNAL_COUNT_MARKERS)) {
			$count = ['marker' => $decoded['count']['marker'], 'matches' => self::host_report_count($decoded['count']['matches'] ?? null)];
		}
		// A node whose release is older than the window answers the newest
		// lines whatever was asked. That is another question's answer, and the
		// result says so instead of showing it as this one's.
		$asked = self::unit_journal_asked($job);
		$not_applied = ($asked['window'] && $window === null) || ($asked['count'] !== null && ($count === null || $count['marker'] !== $asked['count']));
		if ($not_applied) {
			$journal = [];
		}

		$job->set('mjb_result', json_encode([
			'read'           => true,
			'window'         => $window,
			'count'          => $count,
			'window_not_applied' => $not_applied,
			'unit'           => self::host_report_name($decoded['unit'] ?? ''),
			'load_state'     => self::unit_journal_word($decoded['load_state'] ?? ''),
			'active_state'   => self::unit_journal_word($decoded['active_state'] ?? ''),
			'sub_state'      => self::unit_journal_word($decoded['sub_state'] ?? ''),
			'result'         => self::unit_journal_word($decoded['result'] ?? ''),
			'exit_status'    => self::host_report_count($decoded['exit_status'] ?? null),
			'last_run_unix'  => self::host_report_count($decoded['last_run_unix'] ?? null),
			'lines_returned' => count($journal),
			'journal'        => $journal,
		]));
		$job->save();
	}

	/**
	 * What a unit_journal job asked for beyond the newest lines, from the
	 * job's own record: whether a window, and which marker.
	 */
	private static function unit_journal_asked($job) {
		$asked = ['window' => false, 'count' => null];
		foreach (['mjb_commands', 'mjb_parameters'] as $column) {
			$raw = $job->get($column);
			$decoded = is_string($raw) ? json_decode($raw, true) : $raw;
			// mjb_commands holds them under params; mjb_parameters is the params themselves.
			$params = is_array($decoded) ? ($decoded['params'] ?? $decoded) : null;
			if (!is_array($params)) { continue; }
			if (isset($params['ago_minutes']) || isset($params['window_minutes']) || isset($params['count'])) {
				$asked['window'] = true;
			}
			if (is_string($params['count'] ?? null)) {
				$asked['count'] = $params['count'];
			}
		}
		return $asked;
	}

	/**
	 * One of the unit's compiled facts — a state, a result — as the script
	 * bounds it, and the string unknown where the node said nothing usable.
	 * Unknown rather than empty, so the card reads the same way the Host card
	 * reads: a fact nobody could establish says so.
	 */
	private static function unit_journal_word($v) {
		$name = self::host_report_name($v);
		return ($name !== '') ? $name : 'unknown';
	}

	/**
	 * A site_converger job's result: whether one site container's host
	 * converger is running (site_converger.sh). Rebuilt from the keys the plane
	 * knows, each held to its kind, the log as a capped list of capped strings;
	 * a hostile machine can lie about its site, not put anything else here.
	 */
	private static function process_site_converger($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$decoded = ($text !== '') ? json_decode(trim($text), true) : null;
		if (!is_array($decoded) || !isset($decoded['site'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$job->set('mjb_result', json_encode(self::site_converger_result($decoded)));
		$job->save();
	}

	/** The bounded result of site_converger.sh's object (public for its test). */
	public static function site_converger_result(array $o) {
		$obj = function ($v) { return is_array($v) ? $v : []; };
		$bool = function ($v) { return $v === true; };
		$last = $obj($o['last_run'] ?? null);
		$code = $obj($o['code_check'] ?? null);
		$cron = $obj($o['cron'] ?? null);
		$log  = $obj($o['log'] ?? null);
		$lines = [];
		if (isset($log['lines']) && is_array($log['lines'])) {
			foreach (array_slice(array_values($log['lines']), 0, JobCommandBuilder::LOG_MAX_COUNT) as $line) {
				if (!is_scalar($line)) { continue; }
				$lines[] = substr((string)$line, 0, self::UNIT_JOURNAL_MAX_LINE);
			}
		}
		$running = $cron['cron_running'] ?? null;
		return [
			'read'          => true,
			'site'          => self::host_report_name($o['site'] ?? ''),
			'state'         => self::unit_journal_word($o['state'] ?? ''),
			'now_unix'      => self::host_report_count($o['now_unix'] ?? null),
			'last_run'      => [
				'present' => $bool($last['present'] ?? null),
				'at_unix' => self::host_report_count($last['at_unix'] ?? null),
				'outcome' => self::unit_journal_word($last['outcome'] ?? ''),
			],
			'stamp_present' => $bool($o['stamp_present'] ?? null),
			'code_check'    => [
				'state' => in_array($code['state'] ?? null, ['ok', 'failed', 'none'], true) ? $code['state'] : 'unknown',
				'at'    => self::unit_journal_word($code['at'] ?? ''),
			],
			'cron'          => [
				'entry_present'        => $bool($cron['entry_present'] ?? null),
				'entry_runs_this_site' => $bool($cron['entry_runs_this_site'] ?? null),
				'entry_mtime_unix'     => self::host_report_count($cron['entry_mtime_unix'] ?? null),
				'folder_mtime_unix'    => self::host_report_count($cron['folder_mtime_unix'] ?? null),
				'cron_running'         => is_bool($running) ? $running : 'unknown',
			],
			'log'           => [
				'present'        => $bool($log['present'] ?? null),
				'size_bytes'     => self::host_report_count($log['size_bytes'] ?? null),
				'mtime_unix'     => self::host_report_count($log['mtime_unix'] ?? null),
				'lines_returned' => count($lines),
				'lines'          => $lines,
			],
		];
	}

	/**
	 * A reset_failed_unit job's result: the unit's state before and after, and
	 * whether systemd accepted the reset. Compiled facts only, bounded the way
	 * unit_journal's are.
	 *
	 * A reset the node accepted is followed by a host_report, because the
	 * Host card that offered the Clear button is rendered from the last one:
	 * without a fresh report the cleared unit would stay named until the next
	 * scheduled read. Not queued when one is already queued or ran in the
	 * last minute.
	 */
	private static function process_reset_failed_unit($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$decoded = ($text !== '') ? json_decode(trim($text), true) : null;
		if (!is_array($decoded) || !isset($decoded['unit'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$state = function ($v) {
			$v = is_array($v) ? $v : [];
			return [
				'active_state' => self::unit_journal_word($v['active_state'] ?? ''),
				'sub_state'    => self::unit_journal_word($v['sub_state'] ?? ''),
				'result'       => self::unit_journal_word($v['result'] ?? ''),
			];
		};
		$reset = ($decoded['reset'] ?? false) === true;
		$job->set('mjb_result', json_encode([
			'read'   => true,
			'unit'   => self::host_report_name($decoded['unit'] ?? ''),
			'reset'  => $reset,
			'before' => $state($decoded['before'] ?? null),
			'after'  => $state($decoded['after'] ?? null),
		]));
		$job->save();

		$node_id = (int)$job->get('mjb_mgn_managed_node_id');
		if ($reset && $node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				if (JobCommandBuilder::has_primitive($node, 'host_report')
						&& !ManagementJob::activeOrRecentForNode($node_id, 'host_report', 60)) {
					ManagementJob::createFromBuild($node_id, 'host_report',
						JobCommandBuilder::build_host_report($node), null, $job->get('mjb_created_by'));
				}
			} catch (Exception $e) {
				// The reset happened; not being able to re-measure is not a
				// reason to call it anything else.
			}
		}
	}

	/** The outcomes install_security_updates.sh names; anything else reads as unknown. */
	const SECURITY_UPDATES_OUTCOMES = ['installed', 'nothing_to_install', 'failed', 'busy', 'unavailable'];
	/** Packages and services the script lists at most (its MAX_LIST). */
	const SECURITY_UPDATES_MAX_LIST = 200;

	/**
	 * An install_security_updates job's result, held to the script's shape:
	 * the outcome, each package that changed with its old and new version,
	 * whether a reboot is asked for, and the services still running replaced
	 * code. Names and versions keep only the characters a Debian package name
	 * or version can have. Pure; the processor test drives it.
	 */
	public static function sanitise_install_security_updates($d) {
		if (!is_array($d) || !isset($d['outcome'])) {
			return ['read' => false];
		}
		$word = function ($v) { return substr(preg_replace('/[^A-Za-z0-9._@:+~-]/', '', (string)$v), 0, 128); };
		$packages = [];
		$listed = is_array($d['upgraded'] ?? null) ? array_values($d['upgraded']) : [];
		foreach (array_slice($listed, 0, self::SECURITY_UPDATES_MAX_LIST) as $p) {
			if (!is_array($p) || $word($p['package'] ?? '') === '') { continue; }
			$packages[] = ['package' => $word($p['package']), 'from' => $word($p['from'] ?? ''), 'to' => $word($p['to'] ?? '')];
		}
		$services = null;
		if (is_array($d['services_needing_restart'] ?? null)) {
			$services = [];
			foreach (array_slice(array_values($d['services_needing_restart']), 0, self::SECURITY_UPDATES_MAX_LIST) as $sv) {
				if (is_string($sv) && $word($sv) !== '') { $services[] = $word($sv); }
			}
		}
		// The php-fpm binaries reloaded after the run, and those still on old
		// code (install_security_updates.sh 1.2): absent from an older script,
		// kept null, which the page reads as not reported.
		$names = function ($v) use ($word) {
			if (!is_array($v)) { return null; }
			$out = [];
			foreach (array_slice(array_values($v), 0, 8) as $n) {
				if (is_string($n) && $word($n) !== '') { $out[] = $word($n); }
			}
			return $out;
		};
		$outcome = in_array($d['outcome'], self::SECURITY_UPDATES_OUTCOMES, true) ? $d['outcome'] : 'unknown';
		$count = is_int($d['upgraded_count'] ?? null) && $d['upgraded_count'] >= 0 ? $d['upgraded_count'] : count($packages);
		return [
			'read'            => true,
			'outcome'         => $outcome,
			'reason'          => substr(preg_replace('/[^\x20-\x7e]/', '', (string)($d['reason'] ?? '')), 0, 300),
			'apt_update'      => in_array($d['apt_update'] ?? '', ['ok', 'failed', 'skipped'], true) ? $d['apt_update'] : 'unknown',
			'upgrade_exit'    => is_int($d['upgrade_exit'] ?? null) ? $d['upgrade_exit'] : null,
			'upgraded'        => $packages,
			'upgraded_count'  => max($count, count($packages)),
			'truncated'       => ($d['truncated'] ?? null) === true || count($listed) > self::SECURITY_UPDATES_MAX_LIST,
			'reboot_required' => ($d['reboot_required'] ?? null) === true,
			'services_needing_restart' => $services,
			'repaired'          => ($d['repaired'] ?? null) === true,
			'reloaded'          => $names($d['reloaded'] ?? null),
			'still_on_old_code' => $names($d['still_on_old_code'] ?? null),
		];
	}

	/**
	 * An install_security_updates job's result. A run that installed anything
	 * is followed by a host_report, because the Machine card that offered the
	 * button shows the pending reboot and when updates last ran from the last
	 * one. Not queued when one is already queued or ran in the last minute.
	 */
	private static function process_install_security_updates($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$result = self::sanitise_install_security_updates(($text !== '') ? json_decode(trim($text), true) : null);
		$job->set('mjb_result', json_encode($result));
		$job->save();

		$node_id = (int)$job->get('mjb_mgn_managed_node_id');
		if (!empty($result['read']) && $result['upgraded_count'] > 0 && $node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				if (JobCommandBuilder::has_primitive($node, 'host_report')
						&& !ManagementJob::activeOrRecentForNode($node_id, 'host_report', 60)) {
					ManagementJob::createFromBuild($node_id, 'host_report',
						JobCommandBuilder::build_host_report($node), null, $job->get('mjb_created_by'));
				}
			} catch (Exception $e) {
				// The updates are installed; not being able to re-measure is
				// not a reason to call the run anything else.
			}
		}
	}

	/**
	 * A refresh_site_containers job's result: whether the host started its
	 * nightly replacement of its site containers (site_refresh.sh start), and
	 * its one line. The run itself goes on under systemd; what it replaced is
	 * in the host report. A run started, or one already under way, is followed
	 * by a host_report, so the node page shows it running now.
	 */
	private static function process_refresh_site_containers($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$line = substr(preg_replace("#[^A-Za-z0-9 ,.:;/()_'=+@-]#", '', str_replace(array("\r", "\n"), ' ', trim($text))), 0, 300);
		$started = (strpos($line, 'a run has started') !== false || strpos($line, 'already under way') !== false);
		$job->set('mjb_result', json_encode(array('read' => $text !== '', 'started' => $started, 'said' => $line)));
		$job->save();

		$node_id = (int)$job->get('mjb_mgn_managed_node_id');
		if ($started && $node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				if (JobCommandBuilder::has_primitive($node, 'host_report')
						&& !ManagementJob::activeOrRecentForNode($node_id, 'host_report', 60)) {
					ManagementJob::createFromBuild($node_id, 'host_report',
						JobCommandBuilder::build_host_report($node), null, $job->get('mjb_created_by'));
				}
			} catch (Exception $e) {
				// The run has started; the next scheduled report shows it.
			}
		}
	}

	/** One journal line, capped on the plane as the node caps it. */
	const UNIT_JOURNAL_MAX_LINE = 2000;
	/**
	 * A restart_unit job's result: the unit restarted, whether systemd accepted
	 * the restart, and its state before and after. Compiled facts only. A
	 * restart the node accepted is followed by a host_report, as a cleared
	 * failed unit is, so the Host card shows the service as it now stands.
	 */
	private static function process_restart_unit($job) {
		self::process_restart($job, 'unit');
	}

	/**
	 * An unban_address job's result: the jail, the address, whether fail2ban
	 * answered, and how many bans it lifted (0 when the address was not
	 * banned there, which is an answer and not a failure). A node whose
	 * fail2ban is absent or did not answer lifted nothing, and the job fails.
	 * A lifted ban queues a host_report, so the jail counts are re-measured.
	 */
	private static function process_unban_address($job) {
		$d = self::script_json($job);
		if (!is_array($d) || !isset($d['jail'], $d['fail2ban'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$packed = is_string($d['address'] ?? null) ? @inet_pton($d['address']) : false;
		$count = $d['unbanned'] ?? null;
		$result = [
			'read'     => true,
			'jail'     => self::host_report_name($d['jail']),
			'address'  => $packed !== false ? inet_ntop($packed) : '',
			'fail2ban' => in_array($d['fail2ban'], ['answered', 'absent', 'no_answer'], true) ? $d['fail2ban'] : 'no_answer',
			'unbanned' => is_int($count) && $count >= 0 ? $count : 'unknown',
		];
		$job->set('mjb_result', json_encode($result));
		if ($result['unbanned'] === 'unknown' && $job->get('mjb_status') === 'completed') {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message', $result['fail2ban'] === 'absent'
				? 'fail2ban is not installed on this machine'
				: 'fail2ban did not say whether it lifted the ban');
		}
		$job->save();
		$node_id = (int)$job->get('mjb_mgn_managed_node_id');
		if (is_int($result['unbanned']) && $result['unbanned'] > 0 && $node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				if (JobCommandBuilder::has_primitive($node, 'host_report')
						&& !ManagementJob::activeOrRecentForNode($node_id, 'host_report', 60)) {
					ManagementJob::createFromBuild($node_id, 'host_report',
						JobCommandBuilder::build_host_report($node), null, $job->get('mjb_created_by'));
				}
			} catch (Exception $e) {
				// The ban is lifted; not being able to re-measure changes nothing.
			}
		}
	}

	/**
	 * A hold_container job's result (site_copy.md WP14): what became of a
	 * switch-over's old container on its host. Facts only, from the script's
	 * one object: done is true when the container reached the state asked for
	 * (stopped and held, or running with the hold lifted). One that did not is
	 * a failed job, held or not: the hold is written before the stop. So is an
	 * answer that cannot be read.
	 *
	 * What the host said is also its newest word on that container, so it is
	 * written into the host's last report and the site's row follows it now,
	 * not at the next report (multi_tenant_docker_hosts WP7).
	 */
	private static function process_hold_container($job) {
		$o = self::script_json($job);
		$ok = is_array($o) && self::host_report_name($o['container'] ?? '') !== '';
		$result = [
			'container' => $ok ? self::host_report_name($o['container'] ?? '') : '',
			'action'    => $ok && in_array($o['action'] ?? '', ['stop', 'start'], true) ? $o['action'] : '',
			'done'      => $ok && ($o['done'] ?? false) === true,
			'held'      => $ok && ($o['held'] ?? false) === true,
			'state'     => $ok ? self::unit_journal_word($o['state'] ?? '') : '',
		];
		$job->set('mjb_result', json_encode($result));
		if ((string)$job->get('mjb_status') === 'completed' && !$result['done']) {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message', !$ok ? 'the host\'s answer could not be read, so it is not known what became of the container'
				: 'the container was not ' . ($result['action'] === 'start' ? 'started' : 'stopped')
				. ' (it is ' . $result['state'] . ($result['held'] ? ', and held: it will not start again by itself' : '') . ')');
		}
		$job->save();

		if ($result['container'] === '' || !$job->get('mjb_mgn_managed_node_id')) {
			return;
		}
		try {
			$host = new ManagedNode((int)$job->get('mjb_mgn_managed_node_id'), TRUE);
		} catch (Exception $e) {
			return;
		}
		if (!$host->key) {
			return;
		}
		$report = json_decode((string)$host->get('mgn_last_host_report'), true);
		if (is_array($report) && is_array($report['containers'] ?? null)) {
			foreach ($report['containers'] as $i => $c) {
				if (is_array($c) && ($c['name'] ?? '') === $result['container']) {
					$report['containers'][$i]['state'] = $result['state'];
					if ($result['held']) {
						$report['containers'][$i]['held'] = true;
					} else {
						unset($report['containers'][$i]['held']);
					}
					$host->set('mgn_last_host_report', json_encode($report));
					$host->save();
					break;
				}
			}
		}
		ManagedNode::fold_container_holds($host, [$result['container'] => $result['held']]);
	}

	/** What remove_site_certificate.sh says of each part. */
	const CERT_REMOVAL_STATES = ['removed', 'absent', 'failed'];

	/**
	 * A remove_site_certificate job's result: what the host did with the
	 * certificate's Let's Encrypt lineage and its placeholder. A part the
	 * host could not remove fails the job. Either way a status check follows
	 * on the host, so the certificate list the old row's page reads shows the
	 * certificate as it now stands.
	 */
	private static function process_remove_site_certificate($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$decoded = ($text !== '') ? json_decode(trim($text), true) : null;
		$part = function ($v) {
			return in_array($v, self::CERT_REMOVAL_STATES, true) ? $v : 'failed';
		};
		if (is_array($decoded) && isset($decoded['name'])) {
			$result = [
				'read'        => true,
				'name'        => preg_replace('/[^a-z0-9.-]/', '', (string)$decoded['name']),
				'letsencrypt' => $part($decoded['letsencrypt'] ?? ''),
				'placeholder' => $part($decoded['placeholder'] ?? ''),
			];
			if ($job->get('mjb_status') === 'completed'
					&& ($result['letsencrypt'] === 'failed' || $result['placeholder'] === 'failed')) {
				$job->set('mjb_status', 'failed');
				$job->set('mjb_error_message', 'The host could not remove every part of the certificate '
					. "(Let's Encrypt: {$result['letsencrypt']}, placeholder: {$result['placeholder']}).");
			}
		} else {
			$result = ['read' => false];
		}
		$job->set('mjb_result', json_encode($result));
		$job->save();

		$node_id = (int)$job->get('mjb_mgn_managed_node_id');
		if ($node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				if (!ManagementJob::activeOrRecentForNode($node_id, 'check_status', 60)) {
					ManagementJob::createFromBuild($node_id, 'check_status',
						JobCommandBuilder::build_check_status($node), null, $job->get('mjb_created_by'));
				}
			} catch (Exception $e) {
				// The removal is recorded; the list refreshes at the next status check.
			}
		}
	}

	/** Why site_limits.sh left a change unfinished, and what that leaves the site with. */
	const SITE_LIMITS_REASONS = [
		'update_refused'    => 'the container engine did not take the new memory or CPU figure; the figures on record stay as they were',
		'spec_not_written'  => 'the host could not record every new figure, so a rebuild of the site would put an old one back; the site was not restarted',
		'allowance_not_set' => 'the new disk allowance was not set; a memory or CPU figure asked for with it is in force, but the site was not restarted: restart it if its memory changed',
		'restart_failed'    => 'the new figures are in force, but the restart of the site\'s container did not finish: check that the site is up',
	];

	/**
	 * A site_limits job's result (multi_tenant_docker_hosts WP6): the figures
	 * the site's run spec now holds, whether the site was restarted for its
	 * memory, and whether that cut a job of its agent off. The script exits 0
	 * whenever it could say what happened, so a change it did not finish is
	 * told by done, and is a failed job; so is an answer that cannot be read,
	 * since nobody knows then what the site has. Either way a host report
	 * follows, so the Site containers list shows the figures in force.
	 */
	private static function process_site_limits($job) {
		$d = self::script_json($job);
		$completed = $job->get('mjb_status') === 'completed';
		if (!is_array($d) || !isset($d['site'], $d['done'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			if ($completed) {
				$job->set('mjb_status', 'failed');
				$job->set('mjb_error_message', 'the host\'s answer could not be read, so it is not known whether the limits changed');
			}
			$job->save();
			if ($completed) { self::report_after_machine_change($job); }
			return;
		}
		$figure = function ($v) { return is_string($v) && preg_match('/^[0-9.]{1,12}[bkmgt]?\z/i', $v) ? $v : ''; };
		$result = [
			'read'              => true,
			'site'              => self::host_report_name($d['site']),
			'done'              => $d['done'] === true,
			'memory'            => $figure($d['memory'] ?? ''),
			'cpus'              => $figure($d['cpus'] ?? ''),
			'disk'              => $figure($d['disk'] ?? ''),
			'restarted'         => ($d['restarted'] ?? false) === true,
			'reason'            => self::host_report_name($d['reason'] ?? ''),
			'agent_job_cut_off' => ($d['agent_job_cut_off'] ?? false) === true,
		];
		$job->set('mjb_result', json_encode($result));
		if ($completed && !$result['done']) {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message', self::SITE_LIMITS_REASONS[$result['reason']]
				?? 'the host did not finish the change' . ($result['reason'] !== '' ? ' (' . $result['reason'] . ')' : ''));
		}
		$job->save();
		self::report_after_machine_change($job);
	}

	/** A restart_container job's result, the same shape for a container. */
	private static function process_restart_container($job) {
		self::process_restart($job, 'container');
	}

	private static function process_restart($job, $kind) {
		$decoded = self::script_json($job);
		if (!is_array($decoded) || !isset($decoded[$kind])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$state = function ($v) {
			$v = is_array($v) ? $v : [];
			$out = [];
			foreach (['active_state', 'sub_state', 'result', 'state', 'health'] as $k) {
				if (array_key_exists($k, $v)) {
					$out[$k] = self::unit_journal_word($v[$k]);
				}
			}
			return $out;
		};
		$restarted = ($decoded['restarted'] ?? false) === true;
		$job->set('mjb_result', json_encode([
			'read'      => true,
			'kind'      => $kind,
			'target'    => self::host_report_name($decoded[$kind] ?? ''),
			'absent'    => ($decoded['absent'] ?? false) === true,
			'restarted' => $restarted,
			'agent_job_cut_off' => ($decoded['agent_job_cut_off'] ?? false) === true,
			'before'    => $state($decoded['before'] ?? null),
			'after'     => $state($decoded['after'] ?? null),
		]));
		if (!$restarted && $job->get('mjb_status') === 'completed') {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message', ($decoded['absent'] ?? false) === true
				? 'that service is not on this machine'
				: 'the restart was not accepted');
		}
		$job->save();
		$node_id = (int)$job->get('mjb_mgn_managed_node_id');
		if ($restarted && $node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				if (JobCommandBuilder::has_primitive($node, 'host_report')
						&& !ManagementJob::activeOrRecentForNode($node_id, 'host_report', 60)) {
					ManagementJob::createFromBuild($node_id, 'host_report',
						JobCommandBuilder::build_host_report($node), null, $job->get('mjb_created_by'));
				}
			} catch (Exception $e) {
				// The restart happened; not being able to re-measure is not a
				// reason to call it anything else.
			}
		}
	}

	/**
	 * A run_installer job's transcript, read the way host_converge's is: the
	 * runner narrates every path it takes, so the job is green only when the
	 * transcript carries the ok line for the installer that was asked for,
	 * and names why when it does not.
	 */
	private static function process_run_installer($job) {
		$params = json_decode((string)$job->get('mjb_parameters'), true);
		self::read_installer_transcript($job, is_array($params) ? (string)($params['name'] ?? '') : '', []);
	}

	/**
	 * A reclaim_managed_file job: the installer that owns the file, read as
	 * run_installer's transcript is, plus the node's own lines saying what it
	 * moved where and whether the file is the platform's again or was put
	 * back because its owner does not write it on that machine.
	 */
	private static function process_reclaim_managed_file($job) {
		$params = json_decode((string)$job->get('mjb_parameters'), true);
		$file = is_array($params) ? (string)($params['file'] ?? '') : '';
		$owner = JobCommandBuilder::RECLAIM_FILES[$file] ?? '';
		$output = (string)($job->get('mjb_output') ?: '');
		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && isset($data['output'])) {
			$output = (string)$data['output'];
		}
		$reclaim = [];
		if (preg_match_all('/^reclaim: (.+)$/m', $output, $m)) {
			foreach (array_slice($m[1], 0, 5) as $line) { $reclaim[] = substr(trim($line), 0, 300); }
		}
		self::read_installer_transcript($job, $owner, ['file' => $file, 'reclaim' => $reclaim]);
	}

	/** The runner's transcript for one installer: green only on its ok line. */
	private static function read_installer_transcript($job, $name, array $extra) {
		$output = (string)($job->get('mjb_output') ?: '');
		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && isset($data['output'])) {
			$output = (string)$data['output'];
		}
		if (strpos($name, 'plugin:') === 0) {
			$plugin = substr($name, strlen('plugin:'));
			$ok_line = 'plugin installers: ' . $plugin . ': ok';
		} else {
			$ok_line = 'core installers: ' . $name . ': ok';
		}
		$ran = $name !== '' && (bool)preg_match('/^' . preg_quote($ok_line, '/') . '$/m', $output);
		$failures = [];
		if (preg_match_all('/^(?:core|plugin) installers: (WARNING - .+|.+ - skipping|.+ - refused|.+ - host installer skipped.*)$/m', $output, $m)) {
			foreach ($m[1] as $line) { $failures[] = trim($line); }
		}
		if (preg_match_all('/^host installers: (another run holds the lock .+|cannot open .+|--only.+ - refused|--machine .+ - refused)$/m', $output, $m)) {
			foreach ($m[1] as $line) { $failures[] = trim($line); }
		}
		if (preg_match_all('/^installer refused: (.+)$/m', $output, $m)) {
			foreach ($m[1] as $line) { $failures[] = 'installer refused: ' . trim($line); }
		}
		if (trim($output) === '') {
			$failures[] = 'the runner produced no output, so nothing about this run can be confirmed';
		} elseif (!$ran && !$failures) {
			$failures[] = 'the transcript never says ' . $ok_line . ', and gives no reason';
		}
		$job->set('mjb_result', json_encode(array_merge(['name' => $name, 'ran' => $ran, 'failures' => array_slice($failures, 0, 20)], $extra)));
		if (($failures || !$ran) && $job->get('mjb_status') === 'completed') {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message', $name . ' did not complete: ' . implode('; ', array_slice($failures, 0, 3)));
		}
		$job->save();
	}

	/**
	 * A file_head job's result: the node redacted each line by its
	 * configuration shape before it left; kept to the plane's own cap and
	 * pruned on the log-excerpt window like the other reads behind the
	 * owner's switch.
	 */
	private static function process_file_head($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !array_key_exists('text', $data)) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$text = is_string($data['text']) ? $data['text'] : '';
		$truncated_here = strlen($text) > self::LOG_EXCERPT_MAX_BYTES;
		if ($truncated_here) {
			$text = substr($text, 0, self::LOG_EXCERPT_MAX_BYTES);
		}
		$job->set('mjb_result', json_encode([
			'read'           => true,
			'file'           => substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)($data['file'] ?? ''))), 0, 64),
			'path'           => substr(preg_replace('/[^A-Za-z0-9._\/-]/', '', (string)($data['path'] ?? '')), 0, 200),
			'present'        => !empty($data['present']),
			'size_bytes'     => max(0, (int)($data['size_bytes'] ?? 0)),
			'modified_time'  => substr(preg_replace('/[^0-9TZ:\- ]/', '', (string)($data['modified_time'] ?? '')), 0, 32),
			'lines_returned' => max(0, min((int)($data['lines_returned'] ?? 0), JobCommandBuilder::FILE_HEAD_MAX_LINES)),
			'truncated'      => !empty($data['truncated']) || $truncated_here,
			'text'           => $text,
		]));
		$job->save();
	}

	/**
	 * An upgrade_preflight job's result: pass or fail per check with a short
	 * reason, bounded here as well as on the node. The check names are a fixed
	 * set; a reason is text the node composed from its own facts, capped.
	 */
	private static function process_upgrade_preflight($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !array_key_exists('checks', $data) || !is_array($data['checks'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$checks = [];
		foreach ($data['checks'] as $c) {
			if (!is_array($c)) { continue; }
			$checks[] = [
				'check'  => substr(preg_replace('/[^a-z_]/', '', strtolower((string)($c['check'] ?? ''))), 0, 24),
				'ok'     => !empty($c['ok']),
				'reason' => substr(preg_replace('/[^\x20-\x7E]/', '', (string)($c['reason'] ?? '')), 0, 300),
			];
			if (count($checks) >= 12) { break; }
		}
		$job->set('mjb_result', json_encode([
			'read'   => true,
			'ok'     => !empty($data['ok']) && !array_filter($checks, function ($c) { return !$c['ok']; }),
			'checks' => $checks,
		]));
		$job->save();
	}

	/**
	 * A restore_release_file job's result: which file, the release, where the
	 * bytes came from and whether what was replaced was kept. Compiled facts only.
	 */
	private static function process_restore_release_file($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !in_array((string)($data['file'] ?? ''), ReleaseManifestSource::SELF_UPDATE_FILES, true)) {
			$job->set('mjb_result', json_encode(['restored' => false]));
			$job->save();
			return;
		}
		$job->set('mjb_result', json_encode([
			'restored'      => true,
			'file'          => (string)$data['file'],
			'version'       => substr(preg_replace('/[^0-9.]/', '', (string)($data['version'] ?? '')), 0, 24),
			'source'        => in_array((string)($data['source'] ?? ''), ['kept copy', 'management node'], true) ? (string)$data['source'] : '',
			'replaced_kept' => !empty($data['replaced_kept']),
		]));
		$job->save();
	}

	/**
	 * A repair_release_files job's result: each file put back with where its
	 * bytes came from, each that could not be with the node's reason, and the
	 * release. Compiled facts and the node's own refusal text only, bounded.
	 */
	private static function process_repair_release_files($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !isset($data['restored']) || !is_array($data['restored'])) {
			$job->set('mjb_result', json_encode(['repaired' => false]));
			$job->save();
			return;
		}
		$restored = [];
		foreach ($data['restored'] as $r) {
			if (!is_array($r) || !in_array((string)($r['file'] ?? ''), ReleaseManifestSource::SELF_UPDATE_FILES, true)) { continue; }
			$restored[] = [
				'file'          => (string)$r['file'],
				'source'        => in_array((string)($r['source'] ?? ''), ['kept copy', 'management node'], true) ? (string)$r['source'] : '',
				'replaced_kept' => !empty($r['replaced_kept']),
			];
		}
		$failed = [];
		foreach ((is_array($data['failed'] ?? null) ? $data['failed'] : []) as $f) {
			if (!is_array($f) || !in_array((string)($f['file'] ?? ''), ReleaseManifestSource::SELF_UPDATE_FILES, true)) { continue; }
			$failed[] = ['file' => (string)$f['file'], 'reason' => substr((string)($f['reason'] ?? ''), 0, 500)];
		}
		$job->set('mjb_result', json_encode([
			'repaired' => count($restored) > 0 && count($failed) === 0,
			'version'  => substr(preg_replace('/[^0-9.]/', '', (string)($data['version'] ?? '')), 0, 24),
			'restored' => $restored,
			'failed'   => $failed,
		]));
		$job->save();
	}

	/**
	 * A schema_probe job's result: names, types and a count, bounded here as
	 * well as on the node.
	 */
	private static function process_schema_probe($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !array_key_exists('exists', $data)) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$ident = function ($v) { return substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)$v)), 0, 63); };
		$columns = [];
		foreach ((is_array($data['columns'] ?? null) ? $data['columns'] : []) as $c) {
			if (!is_array($c)) { continue; }
			$col = [
				'name'     => $ident($c['name'] ?? ''),
				'type'     => substr(preg_replace('/[^A-Za-z0-9 _()]/', '', (string)($c['type'] ?? '')), 0, 64),
				'nullable' => !empty($c['nullable']),
			];
			if (isset($c['max_length']) && is_int($c['max_length'])) { $col['max_length'] = $c['max_length']; }
			if (isset($c['default']) && is_string($c['default'])) { $col['default'] = substr($c['default'], 0, 128); }
			$columns[] = $col;
			if (count($columns) >= 200) { break; }
		}
		$indexes = [];
		foreach ((is_array($data['indexes'] ?? null) ? $data['indexes'] : []) as $i) {
			if (!is_array($i)) { continue; }
			$indexes[] = ['name' => $ident($i['name'] ?? ''), 'definition' => substr((string)($i['definition'] ?? ''), 0, 512)];
			if (count($indexes) >= 50) { break; }
		}
		$job->set('mjb_result', json_encode([
			'read'            => true,
			'table'           => $ident($data['table'] ?? ''),
			'exists'          => !empty($data['exists']),
			'columns'         => $columns,
			'indexes'         => $indexes,
			'row_count'       => is_int($data['row_count'] ?? null) ? $data['row_count'] : -1,
			'row_count_exact' => !empty($data['row_count_exact']),
		]));
		$job->save();
	}

	/**
	 * A page_probe job's result: facts about one render, bounded here as
	 * well as on the node. Never text: warnings are a type and a file:line,
	 * assets a /theme or /plugins path.
	 */
	/**
	 * A move_to_plane job's result: which management node the machine asked to
	 * adopt it, under what name, and the fingerprint to compare before approving
	 * it there. The word answers these fields itself; only they are kept.
	 */
	private static function process_move_to_plane($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !preg_match('/^[0-9a-f]{16}$/', (string)($data['fingerprint'] ?? ''))) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$url = function ($v) { $v = (string)$v; return preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?/?$#', $v) ? $v : ''; };
		$job->set('mjb_result', json_encode([
			'management_node' => $url($data['management_node'] ?? ''),
			'claimed_name'    => substr(preg_replace('/[^A-Za-z0-9._-]/', '', (string)($data['claimed_name'] ?? '')), 0, 100),
			'fingerprint'     => (string)$data['fingerprint'],
			'status'          => in_array($data['status'] ?? '', ['pending', 'approved', 'rejected', 'expired'], true) ? $data['status'] : '',
			'managed_by'      => $url($data['managed_by'] ?? ''),
		]));
		$job->save();
	}

	/**
	 * data_root_enrol: the slot the node added and the identity it enrolled
	 * (the escrow row itself is written by EscrowEndpoint as it happens).
	 */
	private static function process_data_root_enrol($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		if (!is_array($data) || !is_int($data['slot'] ?? null)) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$job->set('mjb_result', json_encode([
			'slot'               => (int)$data['slot'],
			'unlock_fingerprint' => preg_match('/^[0-9a-f]{16}$/', (string)($data['unlock_fingerprint'] ?? '')) ? $data['unlock_fingerprint'] : '',
		]));
		$job->save();
		self::report_after_machine_change($job);
	}

	/**
	 * The data root words whose job's own output is the whole record: what
	 * they changed shows in the machine's next host report, asked for as they
	 * end (B62). A decryption and a re-key end their job once they
	 * are under way; the report then says how far, and the uptime pass keeps
	 * asking while it does (RunNodeUptimeChecks::data_root_run_under_way).
	 */
	private static function process_data_root_decrypt($job) { self::report_after_machine_change($job); }
	private static function process_data_root_rekey($job) { self::report_after_machine_change($job); }
	private static function process_data_root_migrate($job) { self::report_after_machine_change($job); }
	private static function process_data_root_recipient($job) { self::report_after_machine_change($job); }

	/**
	 * A job that changed what the host report says about a machine ended: a
	 * data root job (the data root, its escrow holder, its sealed copy) or the
	 * PHP fence's switch. The node page, the enrolment (DataRootEscrowSync)
	 * and the address swap's check (IpSwapMove) all read the last host
	 * report. One is queued now, unless one is already on its
	 * way; a report finished before this job ended describes the machine
	 * before it (B62).
	 */
	private static function report_after_machine_change($job) {
		$node_id = (int)$job->get('mjb_mgn_managed_node_id');
		if (!$node_id) {
			return;
		}
		try {
			$node = new ManagedNode($node_id, TRUE);
			if (JobCommandBuilder::has_primitive($node, 'host_report')
					&& !ManagementJob::activeOrRecentForNode($node_id, 'host_report', 0)) {
				ManagementJob::createFromBuild($node_id, 'host_report',
					JobCommandBuilder::build_host_report($node), null, $job->get('mjb_created_by'));
			}
		} catch (Exception $e) {
			// The job's own outcome stands; the uptime pass reads the machine
			// again in its turn.
		}
	}

	/** The JSON object a script word printed, or null. */
	private static function script_json($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		return self::script_json_text($text);
	}

	/**
	 * A script word's answer: its whole output as one JSON object, or else the
	 * last line that is one. A PHP script's error_log() lines go to stderr on
	 * the command line, and the agent hands stdout and stderr back together,
	 * so a send that logged a provider error arrives with those lines ahead of
	 * the answer. Pure; the processor test drives it.
	 */
	public static function script_json_text(string $text) {
		$text = trim($text);
		if ($text === '') {
			return null;
		}
		$decoded = json_decode($text, true);
		if (is_array($decoded)) {
			return $decoded;
		}
		$lines = preg_split('/\r?\n/', $text);
		for ($i = count($lines) - 1; $i >= 0; $i--) {
			$line = trim($lines[$i]);
			if ($line === '' || $line[0] !== '{') {
				continue;
			}
			$decoded = json_decode($line, true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}
		return null;
	}

	/** The listeners listening_sockets.sh lists at most (its MAX_SOCKETS). */
	const LISTENING_SOCKETS_MAX = 100;

	/**
	 * A listening_sockets job's result (agent 1.76.0): the machine's listeners,
	 * each held to its shape. Pure; the processor test drives it.
	 */
	public static function sanitise_listening_sockets($d) {
		if (!is_array($d) || !array_key_exists('sockets', $d)) {
			return ['read' => false];
		}
		if (!is_array($d['sockets'])) {
			return ['read' => true, 'sockets' => 'unknown', 'truncated' => false];
		}
		$out = [];
		foreach (array_slice(array_values($d['sockets']), 0, self::LISTENING_SOCKETS_MAX) as $r) {
			if (!is_array($r)) { continue; }
			$address = (string)($r['address'] ?? '');
			$port = $r['port'] ?? null;
			if (!in_array($r['proto'] ?? '', ['tcp', 'udp'], true) || !is_int($port) || $port < 0 || $port > 65535
					|| ($address !== '*' && filter_var($address, FILTER_VALIDATE_IP) === false)) {
				continue;
			}
			$out[] = [
				'proto'   => $r['proto'],
				'family'  => in_array($r['family'] ?? '', ['ipv4', 'ipv6', 'any'], true) ? $r['family'] : 'unknown',
				'address' => $address,
				'port'    => $port,
				'program' => self::host_report_name($r['program'] ?? ''),
				'unit'    => self::host_report_name($r['unit'] ?? ''),
			];
		}
		return ['read' => true, 'sockets' => $out, 'truncated' => ($d['truncated'] ?? false) === true];
	}

	/**
	 * A kernel_module job's result (agent 1.152.0): whether one named kernel
	 * module is loaded on the machine and what holds it. Every value is yes or
	 * no, a count, or a kernel module's name (letters, digits, _ and -, at most
	 * 64); a holder that is not one is dropped, never escaped, and at most
	 * HOST_REPORT_NEVER_LOAD_MAX_HOLDERS are kept. A node that read nothing
	 * says why with one of two words. Pure; the processor test drives it.
	 */
	public static function sanitise_kernel_module($d) {
		$name = function ($v) { return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $v); };
		if (!is_array($d)) {
			return ['read' => false];
		}
		if (($d['read'] ?? null) === false) {
			return ['read' => false, 'reason' => in_array($d['reason'] ?? null, ['container', 'unreadable'], true) ? $d['reason'] : 'unknown'];
		}
		if (($d['read'] ?? null) !== true || !$name($d['module'] ?? null)) {
			return ['read' => false];
		}
		$holders = [];
		foreach (array_slice(is_array($d['holders'] ?? null) ? array_values($d['holders']) : [], 0, self::HOST_REPORT_NEVER_LOAD_MAX_HOLDERS) as $h) {
			if ($name($h)) { $holders[] = $h; }
		}
		return [
			'read'         => true,
			'module'       => $d['module'],
			'loaded'       => ($d['loaded'] ?? null) === true,
			'built_in'     => ($d['built_in'] ?? null) === true,
			'available'    => ($d['available'] ?? null) === true,
			'holder_count' => self::host_report_count($d['holder_count'] ?? null),
			'holders'      => $holders,
			'more'         => self::host_report_count($d['more'] ?? null),
			'refused'      => ($d['refused'] ?? null) === true,
		];
	}

	private static function process_kernel_module($job) {
		$job->set('mjb_result', json_encode(self::sanitise_kernel_module(self::script_json($job))));
		$job->save();
	}

	/** A top_processes answer keeps this many processes in each list, units and kills. */
	const TOP_PROCESSES_MAX_ROWS = 10;
	const TOP_PROCESSES_MAX_UNITS = 5;
	const TOP_PROCESSES_MAX_KILLS = 10;

	/**
	 * A top_processes job's result (agent 1.153.0): what is using the
	 * machine's processor and memory, and what its kernel killed for memory.
	 * Every value is yes or no, a count, or a name held to the short safe set
	 * the node's script cuts it to: a program's short name, a systemd unit's
	 * name ("-" for none), a system account's name or "uid N". A name that is
	 * not one becomes "?", never escaped; a row that is no object is dropped;
	 * each list is capped. Nothing else the node adds is kept: no command
	 * line, no process number. Pure; the processor test drives it.
	 */
	public static function sanitise_top_processes($d) {
		if (!is_array($d)) {
			return ['read' => false];
		}
		if (($d['read'] ?? null) === false) {
			return ['read' => false, 'reason' => ($d['reason'] ?? null) === 'unreadable' ? 'unreadable' : 'unknown'];
		}
		if (($d['read'] ?? null) !== true) {
			return ['read' => false];
		}
		$count = function ($v) { return self::host_report_count($v); };
		$name = function ($v) { return is_string($v) && preg_match('/^[A-Za-z0-9_.:\/+@?-]{1,16}\z/', $v) ? $v : '?'; };
		$unit = function ($v) { return is_string($v) && preg_match('/^[A-Za-z0-9_.@:?-]{1,80}\z/', $v) ? $v : '?'; };
		$user = function ($v) { return is_string($v) && preg_match('/^(?:[a-z_][a-z0-9_-]{0,31}|uid [0-9]{1,10})\z/', $v) ? $v : '?'; };
		$list = function ($v, $max) {
			$out = [];
			foreach (array_slice(is_array($v) ? array_values($v) : [], 0, $max) as $r) {
				if (is_array($r)) { $out[] = $r; }
			}
			return $out;
		};
		$rows = function ($v) use ($list, $count, $name, $unit, $user) {
			$out = [];
			foreach ($list($v, self::TOP_PROCESSES_MAX_ROWS) as $r) {
				$out[] = [
					'name'        => $name($r['name'] ?? null),
					'user'        => $user($r['user'] ?? null),
					'unit'        => $unit($r['unit'] ?? null),
					'cpu_pct'     => $count($r['cpu_pct'] ?? null),
					'rss_kb'      => $count($r['rss_kb'] ?? null),
					'age_seconds' => $count($r['age_seconds'] ?? null),
				];
			}
			return $out;
		};
		$load = [];
		foreach (array_slice(is_array($d['load'] ?? null) ? array_values($d['load']) : [], 0, 3) as $l) {
			$load[] = ((is_int($l) || is_float($l)) && $l >= 0 && $l < 1000000) ? round((float)$l, 2) : 'unknown';
		}
		$cpu = is_array($d['cpu'] ?? null) ? $d['cpu'] : [];
		$mem = is_array($d['memory'] ?? null) ? $d['memory'] : [];
		$units = [];
		foreach ($list($d['units'] ?? null, self::TOP_PROCESSES_MAX_UNITS) as $u) {
			$units[] = ['unit' => $unit($u['unit'] ?? null), 'cpu_pct' => $count($u['cpu_pct'] ?? null)];
		}
		$oom = ['read' => false];
		if (is_array($d['oom'] ?? null) && ($d['oom']['read'] ?? null) === true) {
			$kills = [];
			foreach ($list($d['oom']['kills'] ?? null, self::TOP_PROCESSES_MAX_KILLS) as $k) {
				$kills[] = [
					'at'     => $count($k['at'] ?? null),
					'name'   => $name($k['name'] ?? null),
					'unit'   => $unit($k['unit'] ?? null),
					'rss_kb' => $count($k['rss_kb'] ?? null),
				];
			}
			$oom = ['read' => true, 'days' => $count($d['oom']['days'] ?? null), 'count' => $count($d['oom']['count'] ?? null), 'kills' => $kills];
		}
		return [
			'read'      => true,
			'container' => ($d['container'] ?? null) === true,
			'cpus'      => $count($d['cpus'] ?? null),
			'load'      => $load,
			'window_ms' => $count($d['window_ms'] ?? null),
			'cpu'       => [
				'user_pct'   => $count($cpu['user_pct'] ?? null),
				'system_pct' => $count($cpu['system_pct'] ?? null),
				'iowait_pct' => $count($cpu['iowait_pct'] ?? null),
				'steal_pct'  => $count($cpu['steal_pct'] ?? null),
				'idle_pct'   => $count($cpu['idle_pct'] ?? null),
			],
			'memory'    => [
				'total_kb'      => $count($mem['total_kb'] ?? null),
				'available_kb'  => $count($mem['available_kb'] ?? null),
				'swap_total_kb' => $count($mem['swap_total_kb'] ?? null),
				'swap_free_kb'  => $count($mem['swap_free_kb'] ?? null),
			],
			'by_cpu'    => $rows($d['by_cpu'] ?? null),
			'by_memory' => $rows($d['by_memory'] ?? null),
			'units'     => $units,
			'oom'       => $oom,
		];
	}

	private static function process_top_processes($job) {
		$job->set('mjb_result', json_encode(self::sanitise_top_processes(self::script_json($job))));
		$job->save();
	}

	/**
	 * A php_sandbox_status job's result (agent 1.155.0),
	 * rebuilt from what a node may say and nothing else: states from fixed
	 * sets, reasons as plain capped text, site names of a safe set, counts.
	 * Anything not its shape is read:false. Pure; the processor test drives it.
	 */
	public static function sanitise_php_sandbox($d) {
		if (!is_array($d) || empty($d['read'])) {
			$reason = is_array($d) && is_string($d['reason'] ?? null)
				? substr(preg_replace('#[^A-Za-z0-9 .,:;()/_|-]#', '', $d['reason']), 0, 200) : '';
			return $reason === '' ? ['read' => false] : ['read' => false, 'reason' => $reason];
		}
		$plain = function ($v, $max = 200) {
			return is_string($v) ? substr(preg_replace('#[^A-Za-z0-9 .,:;()/_=-]#', '', $v), 0, $max) : '';
		};
		$one_of = function ($v, array $set, $else) {
			return in_array($v, $set, true) ? $v : $else;
		};
		$mark = function ($v) use ($plain) {
			return is_array($v) ? ['release' => $plain($v['release'] ?? null, 20), 'reason' => $plain($v['reason'] ?? null)] : null;
		};
		$names = function ($v) {
			$out = [];
			foreach (is_array($v) ? $v : [] as $name) {
				if (is_string($name) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/', $name) && count($out) < 10) {
					$out[] = $name;
				}
			}
			return $out;
		};
		$refusals = [];
		foreach (is_array($d['refusals'] ?? null) ? $d['refusals'] : [] as $row) {
			if (is_array($row) && is_string($row['site'] ?? null) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/', $row['site'])
					&& count($refusals) < 20) {
				$refusals[] = ['site' => $row['site'], 'count' => max(0, (int)($row['count'] ?? 0)), 'capped' => !empty($row['capped'])];
			}
		}
		return [
			'read'           => true,
			'state'          => $one_of($d['state'] ?? null, ['fenced', 'not_fenced', 'none'], 'unknown'),
			'reason'         => $plain($d['reason'] ?? null),
			'binding'        => $one_of($d['binding'] ?? null, ['startup', 'any_page', 'none'], 'unknown'),
			'binding_reason' => $plain($d['binding_reason'] ?? null),
			'off_switch'     => !empty($d['off_switch']),
			'failed'         => $mark($d['failed'] ?? null),
			'binding_failed' => $mark($d['binding_failed'] ?? null),
			'silent'         => $names($d['silent'] ?? null),
			'binding_silent' => $names($d['binding_silent'] ?? null),
			'php_started'    => max(0, (int)($d['php_started'] ?? 0)),
			'refusals'       => $refusals,
			'refusals_sites_capped' => !empty($d['refusals_sites_capped']),
		];
	}

	private static function process_php_sandbox_status($job) {
		$job->set('mjb_result', json_encode(self::sanitise_php_sandbox(self::script_json($job))));
		$job->save();
	}

	/**
	 * A never_do_check job's result (agent 1.106.0): folded into its node by
	 * NeverDoCheck, which keeps the baseline, the alarm and the review list.
	 * The job keeps only counts, and its output is dropped: it runs every five
	 * minutes, and what matters is already on the node row.
	 */
	private static function process_never_do_check($job) {
		$report = NeverDoCheck::sanitise(self::script_json($job));
		$summary = array('read' => $report !== null);
		$node_id = (int)$job->get('mjb_mgn_managed_node_id');
		if ($report !== null && $node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				$state = NeverDoCheck::record($node, $report, time());
				$summary['alarm'] = count($state['alarm']);
				$summary['review'] = count($state['review']);
				$summary['partial'] = $state['partial'];
				foreach (NeverDoCheck::INVENTORY as $k) {
					$summary['counts'][$k] = count($report['inventory'][$k]);
				}
			} catch (\Throwable $e) {
				error_log('[NeverDoCheck] node ' . $node_id . ': ' . $e->getMessage());
				$summary['error'] = 'not recorded';
			}
		}
		$job->set('mjb_result', json_encode($summary));
		$job->set('mjb_output', null);
		$job->save();
	}

	private static function process_listening_sockets($job) {
		$job->set('mjb_result', json_encode(self::sanitise_listening_sockets(self::script_json($job))));
		$job->save();
	}

	/** The counters net_health.sh reports, by name; any other name is dropped. */
	const NET_HEALTH_COUNTERS = [
		'listen_overflows'       => 'new connections dropped: accept queue full',
		'listen_drops'           => 'new connections dropped at the listener',
		'syn_queue_full_drops'   => 'connection attempts dropped: SYN queue full',
		'syn_queue_full_cookies' => 'connection attempts answered with SYN cookies: SYN queue full',
		'backlog_drops'          => 'packets dropped: socket backlog full',
		'timeouts'               => 'TCP retransmission timeouts',
		'abort_on_timeout'       => 'connections given up after timing out',
		'retrans_segs'           => 'segments sent again',
		'attempt_fails'          => 'connection attempts that failed',
		'estab_resets'           => 'established connections reset',
		'softnet_dropped'        => 'packets dropped before TCP saw them (no CPU time)',
		'softnet_time_squeeze'   => 'times the kernel ran out of time taking packets in',
		'rx_dropped'             => 'packets the network interface dropped',
		'rx_missed'              => 'packets the network interface missed',
	];

	/** The counters whose growth means the machine is dropping connections or packets. */
	const NET_HEALTH_DROP_COUNTERS = ['listen_overflows', 'listen_drops', 'syn_queue_full_drops', 'backlog_drops', 'softnet_dropped', 'rx_dropped', 'rx_missed'];

	/**
	 * A net_health job's result (agent 1.93.0): the counters, each a total and
	 * its change over the interval, the connection table, the web ports'
	 * connections by state and the web listeners' queues, held to their shape.
	 * Pure; the processor test drives it.
	 */
	/** The connection table limits net_health 1.1 reports, each a whole number. */
	const NET_HEALTH_CONNTRACK_LIMITS = ['buckets', 'tcp_established_seconds', 'tcp_time_wait_seconds', 'udp_seconds', 'udp_stream_seconds'];

	public static function sanitise_net_health($d) {
		if (!is_array($d)) {
			return ['read' => false];
		}
		if (($d['refused'] ?? '') === 'container') {
			$out = ['read' => true, 'refused' => 'container'];
			$out['verdict'] = self::net_health_verdict($out);
			return $out;
		}
		if (!array_key_exists('counters', $d)) {
			return ['read' => false];
		}
		$nat = function ($v) { return is_int($v) && $v >= 0 ? $v : null; };
		$counters = 'unknown';
		if (is_array($d['counters'])) {
			$counters = [];
			foreach (self::NET_HEALTH_COUNTERS as $k => $label) {
				$c = $d['counters'][$k] ?? null;
				if (is_array($c) && $nat($c['total'] ?? null) !== null && $nat($c['per_interval'] ?? null) !== null) {
					$counters[$k] = ['total' => $c['total'], 'per_interval' => $c['per_interval']];
				}
			}
		}
		$conntrack = 'absent';
		if (is_array($d['conntrack'] ?? null) && $nat($d['conntrack']['count'] ?? null) !== null && $nat($d['conntrack']['max'] ?? null)) {
			$conntrack = ['count' => $d['conntrack']['count'], 'max' => $d['conntrack']['max'],
				'percent' => (int)floor($d['conntrack']['count'] * 100 / $d['conntrack']['max'])];
			// net_health 1.1: the table's limits, and the open TCP connections
			// and UDP sockets beside it. Kept only as whole numbers.
			if (is_array($d['conntrack']['limits'] ?? null)) {
				$limits = [];
				foreach (self::NET_HEALTH_CONNTRACK_LIMITS as $k) {
					if ($nat($d['conntrack']['limits'][$k] ?? null) !== null) {
						$limits[$k] = $d['conntrack']['limits'][$k];
					}
				}
				$conntrack['limits'] = $limits;
			}
			foreach (['tcp_open', 'udp_sockets', 'beyond_sockets'] as $k) {
				if ($nat($d['conntrack'][$k] ?? null) !== null) {
					$conntrack[$k] = $d['conntrack'][$k];
				}
			}
		} elseif (($d['conntrack'] ?? '') === 'unknown') {
			$conntrack = 'unknown';
		}
		$web = 'unknown';
		if (is_array($d['web_connections'] ?? null)) {
			$web = [];
			foreach ($d['web_connections'] as $state => $n) {
				if (is_string($state) && preg_match('/^[a-z0-9-]{1,16}$/', $state) && $nat($n) !== null && count($web) < 16) {
					$web[$state] = $n;
				}
			}
		}
		$queues = 'unknown';
		if (is_array($d['listen_queues'] ?? null)) {
			$queues = [];
			foreach (array_slice(array_values($d['listen_queues']), 0, 16) as $q) {
				if (!is_array($q) || !in_array($q['port'] ?? null, [80, 443], true) || $nat($q['queued'] ?? null) === null || $nat($q['limit'] ?? null) === null) {
					continue;
				}
				$addr = preg_replace('/[^0-9A-Fa-f.:*\[\]]/', '', (string)($q['address'] ?? ''));
				$queues[] = ['address' => substr($addr, 0, 47), 'port' => $q['port'], 'queued' => $q['queued'], 'limit' => $q['limit']];
			}
		}
		$interval = $nat($d['interval_seconds'] ?? null);
		$out = ['read' => true, 'counters' => $counters, 'conntrack' => $conntrack, 'web_connections' => $web,
			'listen_queues' => $queues, 'interval_seconds' => $interval ?: 10, 'uptime_seconds' => $nat($d['uptime_seconds'] ?? null)];
		$out['verdict'] = self::net_health_verdict($out);
		return $out;
	}

	/** One line a person reads first, from a sanitised net_health result. */
	public static function net_health_verdict(array $r) {
		if (($r['refused'] ?? '') === 'container') {
			return 'This is a site container; its network is not where its edge connects. Ask its host node.';
		}
		if (!is_array($r['counters'] ?? null)) {
			return 'The machine could not read its network counters.';
		}
		$secs = (int)($r['interval_seconds'] ?? 10);
		$bad = [];
		foreach (self::NET_HEALTH_DROP_COUNTERS as $k) {
			$n = $r['counters'][$k]['per_interval'] ?? 0;
			if ($n > 0) {
				$bad[] = $n . ' ' . self::NET_HEALTH_COUNTERS[$k];
			}
		}
		if (is_array($r['conntrack'] ?? null) && $r['conntrack']['percent'] >= 90) {
			$ct = $r['conntrack'];
			$line = 'connection table ' . $ct['percent'] . '% full';
			// Most of a full table with nothing open behind it is leftovers (or a
			// site container's traffic), not a crowd of visitors.
			if (isset($ct['beyond_sockets']) && $ct['count'] > 0 && $ct['beyond_sockets'] * 100 >= $ct['count'] * 80) {
				$line .= ', ' . $ct['beyond_sockets'] . ' of its ' . $ct['count'] . ' entries with no open connection here'
					. ' (connections that ended without closing, or a site container\'s traffic)';
			}
			$buckets = $ct['limits']['buckets'] ?? null;
			if (is_int($buckets) && $buckets > 0 && $ct['max'] > $buckets * 8) {
				$line .= '; ' . $ct['max'] . ' entries share ' . $buckets . ' hash buckets, so each lookup is slow';
			}
			$kept = $ct['limits']['tcp_established_seconds'] ?? null;
			if (is_int($kept) && $kept > 86400) {
				$line .= '; an idle open connection is kept ' . round($kept / 86400, 1) . ' days';
			}
			$bad[] = $line;
		}
		if (is_array($r['listen_queues'] ?? null)) {
			foreach ($r['listen_queues'] as $q) {
				if ($q['limit'] > 0 && $q['queued'] * 2 >= $q['limit']) {
					$bad[] = 'port ' . $q['port'] . ' has ' . $q['queued'] . ' of ' . $q['limit'] . ' waiting to be accepted';
				}
			}
		}
		return $bad
			? 'Dropping in the last ' . $secs . ' s: ' . implode('; ', $bad) . '.'
			: 'No packets or connections dropped in the last ' . $secs . ' s.';
	}

	private static function process_net_health($job) {
		$job->set('mjb_result', json_encode(self::sanitise_net_health(self::script_json($job))));
		$job->save();
	}

	/**
	 * A web_workers job's result (agent 1.93.0): Apache's scoreboard and
	 * PHP-FPM's pool, numbers held to their shape, and how often the pool hit
	 * its ceiling in a day. Pure; the processor test drives it.
	 *
	 * apache_modules is the list of module names Apache loads on the machine
	 * (http2, mpm_event, ...), or 'unknown' from a node whose script does not
	 * say; it answers whether a module is on without reading a config file.
	 *
	 * slow_requests is how many requests ran past the pool's slow-request
	 * time (slowlog_seconds) since PHP started; with slowlog_seconds 0 the
	 * pool counts none, so a 0 there says nothing. Both are null from a node
	 * whose script does not say.
	 *
	 * requests_24h is the last day's requests counted from the site's access
	 * log: total, untimed (lines with no duration), and over_1s, over_10s and
	 * over_30s, which nest. A duration runs until the last byte is sent, so
	 * it is every request, a large download included, not PHP's alone. capped
	 * says the node could not read the whole day (a log larger than it reads,
	 * or rotated more than once), so the counts are of the newest part. 'unknown' when the node could not count, or does not say.
	 *
	 * request_terminate_seconds is the pool's kill timeout (0: none). A limit
	 * under WEB_WORKERS_MODEL_CALL_SECONDS kills a worker mid model call, a
	 * paid answer lost (specs/ai_recipes_own_request.md), so the verdict says so.
	 */
	public static function sanitise_web_workers($d) {
		if (!is_array($d) || !array_key_exists('apache', $d) || !array_key_exists('fpm', $d)) {
			return ['read' => false];
		}
		$nat = function ($v) { return is_int($v) && $v >= 0 ? $v : null; };
		$apache = in_array($d['apache'], ['not_reported', 'unknown'], true) ? $d['apache'] : 'unknown';
		if (is_array($d['apache']) && $nat($d['apache']['busy'] ?? null) !== null && $nat($d['apache']['idle'] ?? null) !== null) {
			$sb = [];
			foreach (['waiting', 'starting', 'reading', 'writing', 'keepalive', 'dns', 'closing', 'logging', 'finishing', 'idle_cleanup', 'open_slot'] as $k) {
				$sb[$k] = $nat($d['apache']['scoreboard'][$k] ?? null) ?? 0;
			}
			$apache = ['busy' => $d['apache']['busy'], 'idle' => $d['apache']['idle'],
				'slots' => $nat($d['apache']['slots'] ?? null) ?? 0, 'scoreboard' => $sb];
		}
		$fpm = in_array($d['fpm'], ['not_reported', 'unknown'], true) ? $d['fpm'] : 'unknown';
		if (is_array($d['fpm']) && $nat($d['fpm']['active'] ?? null) !== null) {
			$fpm = [
				'pool'            => substr(preg_replace('/[^A-Za-z0-9._-]/', '', (string)($d['fpm']['pool'] ?? '')), 0, 64),
				'process_manager' => substr(preg_replace('/[^a-z]/', '', (string)($d['fpm']['process_manager'] ?? '')), 0, 16),
			];
			foreach (['active', 'idle', 'total', 'max_active', 'listen_queue', 'max_listen_queue', 'max_children_reached', 'accepted', 'start_since_seconds', 'max_children', 'request_terminate_seconds', 'slow_requests', 'slowlog_seconds'] as $k) {
				$fpm[$k] = $nat($d['fpm'][$k] ?? null);
			}
		}
		$modules = 'unknown';
		if (is_array($d['apache_modules'] ?? null)) {
			$modules = [];
			foreach ($d['apache_modules'] as $m) {
				if (is_string($m) && preg_match('/^[a-z0-9_]{1,64}$/', $m) && count($modules) < 200) {
					$modules[] = $m;
				}
			}
			$modules = array_values(array_unique($modules));
			sort($modules);
		}
		$events = $nat($d['fpm_max_children_events_24h'] ?? null);
		$requests = ($d['requests_24h'] ?? null) === 'not_reported' ? 'not_reported' : 'unknown';
		if (is_array($d['requests_24h'] ?? null)) {
			$rq = [];
			foreach (['total', 'untimed', 'over_1s', 'over_10s', 'over_30s'] as $k) {
				$rq[$k] = $nat($d['requests_24h'][$k] ?? null);
			}
			if (!in_array(null, $rq, true)) {
				$rq['capped'] = ($d['requests_24h']['capped'] ?? null) === true;
				$requests = $rq;
			}
		}
		$out = ['read' => true,
			'site' => substr(preg_replace('/[^A-Za-z0-9.-]/', '', (string)($d['site'] ?? '')), 0, 253),
			'apache' => $apache, 'apache_modules' => $modules, 'fpm' => $fpm,
			'fpm_max_children_events_24h' => $events !== null ? $events : 'unknown',
			'requests_24h' => $requests];
		$out['verdict'] = self::web_workers_verdict($out);
		return $out;
	}

	/**
	 * A PHP-FPM kill timeout shorter than this is plainly too short for an AI
	 * recipe's request. A streamed model call has no total cap (the clients
	 * bound only the silence between tokens: 120 s for Anthropic, 300 s for a
	 * local model), so any kill timeout can cut a long call off; one under
	 * 300 s cuts off ordinary ones, a local model's single pause included.
	 */
	const WEB_WORKERS_MODEL_CALL_SECONDS = 300;

	/** One line a person reads first, from a sanitised web_workers result. */
	public static function web_workers_verdict(array $r) {
		$fpm = $r['fpm'] ?? 'unknown';
		$apache = $r['apache'] ?? 'unknown';
		if ($fpm === 'not_reported' && $apache === 'not_reported') {
			return 'This machine has no site of its own, so it has no web workers to report.';
		}
		$parts = [];
		$saturated = false;
		if (is_array($fpm)) {
			$cap = $fpm['max_children'];
			$parts[] = 'PHP: ' . (int)$fpm['active'] . ($cap !== null ? ' of ' . $cap : '') . ' busy'
				. ((int)$fpm['listen_queue'] > 0 ? ', ' . (int)$fpm['listen_queue'] . ' waiting' : '');
			if ((int)$fpm['listen_queue'] > 0 || ($cap !== null && (int)$fpm['active'] >= $cap)) {
				$saturated = true;
			}
		} else {
			$parts[] = 'PHP: not read';
		}
		if (is_array($apache)) {
			$parts[] = 'Apache: ' . $apache['busy'] . ' busy, ' . $apache['idle'] . ' idle';
			if ($apache['idle'] === 0) {
				$saturated = true;
			}
		}
		$ev = $r['fpm_max_children_events_24h'] ?? 'unknown';
		if (is_int($ev) && $ev > 0) {
			$parts[] = 'PHP hit its ceiling ' . $ev . ' time' . ($ev === 1 ? '' : 's') . ' in the last day';
		}
		$rq = $r['requests_24h'] ?? 'unknown';
		if (is_array($rq) && (int)$rq['over_10s'] > 0) {
			$parts[] = (int)$rq['over_10s'] . ' of ' . (int)$rq['total'] . ' requests ran over 10 seconds in the last day';
		}
		$term = is_array($fpm) ? ($fpm['request_terminate_seconds'] ?? null) : null;
		if (is_int($term) && $term > 0 && $term < self::WEB_WORKERS_MODEL_CALL_SECONDS) {
			$parts[] = 'PHP kills a request after ' . $term . ' s (request_terminate_timeout), which can cut off an AI model call partway; set it to 0 or at least '
				. self::WEB_WORKERS_MODEL_CALL_SECONDS . ' s';
		}
		return ($saturated ? 'Out of workers now. ' : (is_int($ev) && $ev > 0 ? 'Free now, short at times. ' : 'Workers free. '))
			. implode('; ', $parts) . '.';
	}

	/** The signals quiet_check.sh names, in its order. */
	const QUIET_SIGNALS = ['logins', 'signed_in', 'visits', 'writes', 'packages', 'installers', 'site_work', 'db_queries', 'mail_sent'];

	/**
	 * A quiet_check job's result: quiet, the signals that said busy and those
	 * that could not be read, and each signal as a count, 'unknown' or
	 * 'not_reported'. A result that cannot be read is never quiet. Pure.
	 */
	public static function sanitise_quiet_check($d) {
		if (!is_array($d) || !array_key_exists('quiet', $d)) {
			return ['read' => false, 'quiet' => false, 'busy' => [], 'unknown' => []];
		}
		$names = function ($v) {
			return array_values(array_intersect(self::QUIET_SIGNALS, is_array($v) ? $v : []));
		};
		$out = ['read' => true, 'busy' => $names($d['busy'] ?? null), 'unknown' => $names($d['unknown'] ?? null)];
		foreach (self::QUIET_SIGNALS as $k) {
			$v = $d[$k] ?? 'unknown';
			$out[$k] = is_int($v) && $v >= 0 ? $v : (in_array($v, ['unknown', 'not_reported'], true) ? $v : 'unknown');
		}
		// Quiet only as the node says it, and only with no busy signal named.
		$out['quiet'] = ($d['quiet'] ?? null) === true && !$out['busy'];
		return $out;
	}

	/** What kept a machine from being quiet, in words: "signed-in visitors (2), a form sent (1)". */
	public static function quiet_check_words(array $r) {
		if (empty($r['read'])) {
			return 'its answer could not be read';
		}
		$say = ['logins' => 'someone logged in to the machine', 'signed_in' => 'signed-in visitors', 'writes' => 'forms sent from a browser',
			'packages' => 'a package install', 'installers' => 'the installers running', 'site_work' => 'a backup or task run',
			'db_queries' => 'a long database query', 'mail_sent' => 'mail being sent by a person'];
		$parts = [];
		foreach ($r['busy'] as $k) {
			$v = $r[$k] ?? 'unknown';
			$parts[] = ($say[$k] ?? $k) . ($v === 'unknown' ? ' (could not be read)' : (is_int($v) && $v > 1 ? ' (' . $v . ')' : ''));
		}
		return $parts ? implode(', ', $parts) : 'nothing';
	}

	private static function process_quiet_check($job) {
		$job->set('mjb_result', json_encode(self::sanitise_quiet_check(self::script_json($job))));
		$job->save();
	}

	/** A rollout_status job: the node's status word, counts and reason word, each held to its list (RolloutReport). */
	private static function process_rollout_status($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$job->set('mjb_result', json_encode(RolloutReport::from_output($text)));
		$job->save();
	}

	/** A request_publish job: whether the node took the ask, and the release it named. */
	private static function process_request_publish($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$job->set('mjb_result', json_encode(RolloutReport::request_from_output($text)));
		$job->save();
	}

	/** A site_validations job: each check's status, reason and detail words (SiteValidationsResult). */
	private static function process_site_validations($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$job->set('mjb_result', json_encode(SiteValidationsResult::from_output($text)));
		$job->save();
	}

	/**
	 * A vault_unlocker_counts job's result (agent 1.150.4): every value a
	 * whole number or null, under the names the agent sends and no others.
	 * Pure; the processor test drives it.
	 *
	 * vaults: account (the one the server can open), root (the browser-held
	 * one every unlock method opens), content (any other scope) and
	 * content_scopes (how many different ones), held_by_server / _client /
	 * _other, accounts (accounts with any vault, removed ones included). unlock_rows: passkey,
	 * recovery, passphrase, root and app (a phone app's own key; null from an
	 * agent before 1.156.20, which counts it under other) as {live, retired} (recovery also
	 * live_used), other (a type the site does not write) and reserved (rows
	 * a request left unfinished). passphrase_root_with_content: accounts whose
	 * root vault a passphrase still opens while they hold a content vault.
	 * retired_passphrase_unscrubbed: removed passphrase rows that still hold a
	 * wrapped secret.
	 */
	public static function sanitise_vault_unlocker_counts($d) {
		if (!is_array($d) || !is_array($d['vaults'] ?? null) || !is_array($d['unlock_rows'] ?? null)) {
			return ['read' => false];
		}
		$nat = function ($v) { return is_int($v) && $v >= 0 ? $v : null; };
		$vaults = [];
		foreach (['account', 'root', 'content', 'content_scopes', 'held_by_server', 'held_by_client', 'held_by_other', 'accounts'] as $k) {
			$vaults[$k] = $nat($d['vaults'][$k] ?? null);
		}
		$rows = [];
		foreach (['passkey', 'recovery', 'passphrase', 'root', 'app'] as $type) {
			$in = is_array($d['unlock_rows'][$type] ?? null) ? $d['unlock_rows'][$type] : [];
			$rows[$type] = ['live' => $nat($in['live'] ?? null), 'retired' => $nat($in['retired'] ?? null)];
		}
		$rows['recovery']['live_used'] = $nat($d['unlock_rows']['recovery']['live_used'] ?? null);
		$rows['other'] = $nat($d['unlock_rows']['other'] ?? null);
		$rows['reserved'] = $nat($d['unlock_rows']['reserved'] ?? null);
		$out = ['read' => true, 'vaults' => $vaults, 'unlock_rows' => $rows,
			'passphrase_root_with_content'  => $nat($d['passphrase_root_with_content'] ?? null),
			'retired_passphrase_unscrubbed' => $nat($d['retired_passphrase_unscrubbed'] ?? null)];
		$out['verdict'] = self::vault_unlocker_counts_verdict($out);
		return $out;
	}

	/** One line a person reads first, from a sanitised vault_unlocker_counts result. */
	public static function vault_unlocker_counts_verdict(array $r) {
		$root = $r['vaults']['root'] ?? null;
		$open = $r['passphrase_root_with_content'] ?? null;
		$left = $r['retired_passphrase_unscrubbed'] ?? null;
		if ($open === null || $left === null) {
			return 'The counts were not all read.';
		}
		$plural = function ($n, $one, $many) { return $n . ' ' . ($n === 1 ? $one : $many); };
		$parts = [];
		if ($open > 0) {
			$parts[] = $plural($open, 'account holds', 'accounts hold') . ' browser-held content under a vault a passphrase still opens';
		}
		if ($left > 0) {
			$parts[] = $plural($left, 'removed passphrase still holds', 'removed passphrases still hold') . ' a wrapped secret';
		}
		if ($parts) {
			return ucfirst(implode('; ', $parts)) . '.';
		}
		if ($root === 0 && ($r['vaults']['account'] ?? null) === 0) {
			return 'This site has no vaults.';
		}
		return 'No account holds browser-held content under a vault a passphrase opens, and no removed passphrase holds a wrapped secret.';
	}

	/** Named packages kept from a package_signatures answer; the site caps at the same figure. */
	const PACKAGE_SIGNATURES_MAX = 200;

	/** The kept answer of a package_signatures job, from its output text: the last SIGNATURES= line. Pure. */
	public static function package_signatures_from_output(string $text): array {
		$answer = null;
		foreach (array_reverse(preg_split('/\r?\n/', $text)) as $line) {
			$line = trim($line);
			if (strpos($line, 'SIGNATURES=') !== 0) {
				continue;
			}
			$decoded = json_decode(substr($line, strlen('SIGNATURES=')), true);
			if (is_array($decoded)) {
				$answer = $decoded;
				break;
			}
		}
		return self::sanitise_package_signatures($answer);
	}

	/**
	 * A package_signatures answer (agent 1.150.11), held to its shape: a
	 * verdict is a word of PackageSignatureReport::VERDICTS or unknown, a kind
	 * is plugin or theme, a name fits the shape the site may send, and a count
	 * is a whole number. A row that fails any of these is dropped and counted;
	 * nothing else the node sent is kept. Pure; the processor test drives it.
	 */
	public static function sanitise_package_signatures($d) {
		if (!is_array($d) || !isset($d['core']) || !is_array($d['packages'] ?? null)) {
			return ['read' => false];
		}
		$word = function ($v) {
			return is_string($v) && in_array($v, PackageSignatureReport::VERDICTS, true) ? $v : 'unknown';
		};
		$kinds = array_keys(PackageSignatureReport::MANIFESTS);
		$packages = [];
		$dropped = 0;
		foreach (array_values($d['packages']) as $i => $row) {
			if ($i >= self::PACKAGE_SIGNATURES_MAX) { $dropped++; continue; }
			if (!is_array($row) || !in_array($row['kind'] ?? null, $kinds, true)
					|| !is_string($row['name'] ?? null) || !preg_match(PackageSignatureReport::NAME_SHAPE, $row['name'])) {
				$dropped++;
				continue;
			}
			$kept = ['kind' => $row['kind'], 'name' => $row['name'], 'verdict' => $word($row['verdict'] ?? null)];
			if ($kept['verdict'] === PackageSignature::UNKNOWN_KEY) { $kept['retired'] = !empty($row['retired']); }
			if ($kept['kind'] === 'theme' && !empty($row['style'])) { $kept['style'] = true; }
			$packages[] = $kept;
		}
		$unnamed = [];
		foreach (is_array($d['unnamed'] ?? null) ? $d['unnamed'] : [] as $kind => $by_verdict) {
			if (!in_array($kind, $kinds, true) || !is_array($by_verdict)) { continue; }
			foreach ($by_verdict as $verdict => $n) {
				if (is_string($verdict) && in_array($verdict, PackageSignatureReport::VERDICTS, true) && is_int($n) && $n > 0) {
					$unnamed[$kind][$verdict] = $n;
				}
			}
		}
		$out = [
			'read'     => true,
			'core'     => $word($d['core']),
			'packages' => $packages,
			'more'     => (is_int($d['more'] ?? null) && $d['more'] > 0) ? $d['more'] : 0,
			'unnamed'  => $unnamed,
			'dropped'  => $dropped,
		];
		$out['verdict'] = self::package_signatures_verdict($out);
		return $out;
	}

	/** One line a person reads first, from a sanitised package_signatures result. */
	public static function package_signatures_verdict(array $r) {
		$words = array_merge([$r['core']], array_column($r['packages'], 'verdict'));
		if (in_array(PackageSignature::NO_KEYS, $words, true)) {
			return 'This site holds no key to check its code against, so nothing could be judged.';
		}
		$not_signed = 0; $unknown_key = 0; $style = 0;
		foreach ($r['packages'] as $p) {
			if ($p['verdict'] === PackageSignature::SIGNED) { continue; }
			if (!empty($p['style'])) { $style++; continue; }
			$not_signed++;
			if ($p['verdict'] === PackageSignature::UNKNOWN_KEY) { $unknown_key++; }
		}
		$uncounted = 0;
		foreach ($r['unnamed'] as $by_verdict) { $uncounted += array_sum($by_verdict); }
		$parts = [];
		if ($r['core'] !== PackageSignature::SIGNED) { $parts[] = 'core answers ' . $r['core']; }
		if ($not_signed > 0) {
			$parts[] = $not_signed . ' named package' . ($not_signed === 1 ? ' is' : 's are') . ' not signed by a key this site trusts'
				. ($unknown_key > 0 ? ' (' . $unknown_key . ' by a key it does not know)' : '');
		}
		if (!$parts) {
			$line = 'Core and every named package are signed by a key this site trusts.';
		} else {
			$line = ucfirst(implode('; ', $parts)) . '.';
		}
		if ($style > 0) { $line .= ' ' . $style . ' unsigned theme' . ($style === 1 ? ' holds' : 's hold') . ' only styling.'; }
		if ($uncounted > 0) { $line .= ' ' . $uncounted . ' folder' . ($uncounted === 1 ? '' : 's') . ' or file' . ($uncounted === 1 ? '' : 's') . ' the site does not know as a package ' . ($uncounted === 1 ? 'is' : 'are') . ' counted below, not named.'; }
		return $line;
	}

	private static function process_package_signatures($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$job->set('mjb_result', json_encode(self::package_signatures_from_output($text)));
		$job->save();
	}

	private static function process_vault_unlocker_counts($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$job->set('mjb_result', json_encode(self::sanitise_vault_unlocker_counts($data)));
		$job->save();
	}

	private static function process_web_workers($job) {
		$job->set('mjb_result', json_encode(self::sanitise_web_workers(self::script_json($job))));
		$job->save();
	}

	/** The mount types a container_inventory result names; any other is other. */
	const CONTAINER_MOUNT_TYPES = ['volume', 'bind', 'tmpfs', 'npipe', 'cluster', 'image'];
	/** Entries container_inventory.sh lists at most (its MAX_CONTAINERS), and mounts each (its MAX_MOUNTS). */
	const CONTAINER_INVENTORY_MAX = 150;
	const CONTAINER_INVENTORY_MAX_MOUNTS = 32;

	/**
	 * A container_inventory job's result (agent 1.76.0): every container on
	 * the host, held to its shape. install_sh is the node's answer to whether
	 * install.sh made it. Pure; the processor test drives it.
	 */
	public static function sanitise_container_inventory($d) {
		if (!is_array($d) || !array_key_exists('containers', $d)) {
			return ['read' => false];
		}
		$list = $d['containers'];
		// The engine this host's sites run on (Docker, or the site container engine).
		$engine = in_array($d['engine'] ?? '', ['docker', 'podman'], true) ? $d['engine'] : 'unknown';
		if ($list === 'none' || !is_array($list)) {
			return ['read' => true, 'engine' => $engine, 'containers' => ($list === 'none') ? 'none' : 'unknown', 'truncated' => false];
		}
		$out = [];
		// Cut here, by containers or by mounts, it says so as the node does.
		$truncated = ($d['truncated'] ?? false) === true || count($list) > self::CONTAINER_INVENTORY_MAX;
		foreach (array_slice(array_values($list), 0, self::CONTAINER_INVENTORY_MAX) as $c) {
			if (!is_array($c)) { continue; }
			$name = self::host_report_name($c['name'] ?? '');
			if ($name === '') { continue; }
			$image = (string)($c['image'] ?? '');
			$mounts = 'unknown';
			if (is_array($c['mounts'] ?? null)) {
				$mounts = [];
				$truncated = $truncated || count($c['mounts']) > self::CONTAINER_INVENTORY_MAX_MOUNTS;
				foreach (array_slice(array_values($c['mounts']), 0, self::CONTAINER_INVENTORY_MAX_MOUNTS) as $m) {
					if (!is_array($m)) { continue; }
					$mounts[] = [
						'type' => in_array($m['type'] ?? '', self::CONTAINER_MOUNT_TYPES, true) ? $m['type'] : 'other',
						'name' => self::host_report_name($m['name'] ?? ''),
					];
				}
			}
			$out[] = [
				'name'       => $name,
				'install_sh' => ($c['install_sh'] ?? null) === true,
				'image'      => preg_match('#^[A-Za-z0-9._@:/-]{1,128}$#', $image) ? $image : 'unknown',
				'state'      => self::unit_journal_word($c['state'] ?? ''),
				'mounts'     => $mounts,
				'run_spec'   => ($c['run_spec'] ?? null) === true,
				// The security a site of install.sh's was made under (container_inventory 1.3): null for anything else.
				'security'   => self::inventory_security($c['security'] ?? null),
				// What a site of install.sh's runs of the sources a package fix can cover in the
				// base, and the fixes its base took (container_inventory 1.5): null for anything else.
				'packages'   => self::inventory_packages($c['packages'] ?? null),
				'base_fixes' => self::inventory_base_fixes($c['base_fixes'] ?? null),
			];
		}
		return ['read' => true, 'engine' => $engine, 'containers' => $out, 'truncated' => $truncated];
	}

	/** A container's filter (sha256 or null), the capabilities it adds, drop_all, and its image's setuid count. */
	private static function inventory_security($v) {
		if (!is_array($v)) { return null; }
		$caps = [];
		foreach (array_slice(is_array($v['caps'] ?? null) ? array_values($v['caps']) : [], 0, 64) as $cap) {
			if (is_string($cap) && preg_match('/^[A-Z_]{2,40}$/', $cap)) { $caps[] = $cap; }
		}
		$filter = $v['filter'] ?? null;
		return [
			'filter'   => (is_string($filter) && preg_match('/^[0-9a-f]{64}$/', $filter)) ? $filter : null,
			'caps'     => $caps,
			'drop_all' => ($v['drop_all'] ?? null) === true,
			'setuid'   => self::host_report_count($v['setuid'] ?? null),
		];
	}

	/** The base sources a container_inventory entry names a version for. */
	const CONTAINER_PACKAGE_SOURCES = ['php8.5', 'openssl', 'apache2', 'postgresql-18'];

	/** Each base source's installed version (null when not installed); "unknown" while not running; null otherwise. */
	private static function inventory_packages($v) {
		if ($v === 'unknown') { return 'unknown'; }
		if (!is_array($v)) { return null; }
		$out = [];
		foreach (self::CONTAINER_PACKAGE_SOURCES as $src) {
			$ver = $v[$src] ?? null;
			$out[$src] = (is_string($ver) && preg_match('/^[A-Za-z0-9.+~:-]{1,64}$/', $ver)) ? $ver : null;
		}
		return $out;
	}

	/** The base's joinery.package_fixes label: "none", source=version pairs, or null. */
	private static function inventory_base_fixes($v) {
		if (!is_string($v)) { return null; }
		if ($v === 'none') { return 'none'; }
		$pairs = [];
		foreach (array_slice(explode(',', $v), 0, 16) as $pair) {
			if (preg_match('/^([a-z0-9][a-z0-9.+-]{0,63})=([A-Za-z0-9.+~:-]{1,64})$/', $pair, $m)) { $pairs[$m[1]] = $m[2]; }
		}
		return $pairs === [] ? null : $pairs;
	}

	private static function process_container_inventory($job) {
		$job->set('mjb_result', json_encode(self::sanitise_container_inventory(self::script_json($job))));
		$job->save();
	}

	/**
	 * A spam_learning_status job's result (agent 1.76.0): counts, a time and
	 * booleans, each held to its shape, or mailbox inactive. Pure; the
	 * processor test drives it.
	 */
	public static function sanitise_spam_learning_status($d) {
		if (!is_array($d) || !in_array($d['mailbox'] ?? null, ['active', 'inactive'], true)) {
			return ['read' => false];
		}
		if ($d['mailbox'] === 'inactive') {
			return ['read' => true, 'mailbox' => 'inactive'];
		}
		$counts = function ($v, array $keys) {
			$out = [];
			foreach ($keys as $k) {
				$out[$k] = self::host_report_count(is_array($v) ? ($v[$k] ?? null) : null);
			}
			return $out;
		};
		$corpus = is_array($d['corpus'] ?? null) ? $d['corpus'] : [];
		$policy = is_array($d['policy'] ?? null) ? $d['policy'] : [];
		$newest = (string)($corpus['newest_token'] ?? '');
		return [
			'read'        => true,
			'mailbox'     => 'active',
			'window_days' => self::host_report_count($d['window_days'] ?? null),
			'corrections' => $counts($d['corrections'] ?? null, ['recorded', 'taught', 'pending_clear', 'pending_sealed', 'skipped_imap']),
			'corpus'      => $counts($corpus, ['tokens', 'spam_messages', 'ham_messages']) + [
				'newest_token' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $newest) ? $newest : null,
				'trained'      => ($corpus['trained'] ?? null) === true,
			],
			'policy'      => [
				'filtering_enabled' => ($policy['filtering_enabled'] ?? null) === true,
				'learning_enabled'  => ($policy['learning_enabled'] ?? null) === true,
			],
		];
	}

	private static function process_spam_learning_status($job) {
		$job->set('mjb_result', json_encode(self::sanitise_spam_learning_status(self::script_json($job))));
		$job->save();
	}

	/** A domain name as the mailbox_status word reports one, or null. */
	private static function mailbox_domain($v) {
		$v = is_string($v) ? strtolower($v) : '';
		return (strlen($v) <= 253 && preg_match(JobCommandBuilder::MAILBOX_STATUS_DOMAIN_PATTERN, $v)) ? $v : null;
	}

	/** A short compiled word (an id, a path, a reason): letters, digits and ._:- only, or ''. */
	private static function mailbox_word($v, int $max = 80) {
		return (is_string($v) && strlen($v) <= $max && preg_match('/^[A-Za-z0-9_.:-]*$/', $v)) ? $v : '';
	}

	/**
	 * A mailbox_status job's result. With no domain: the spam-learning counts
	 * (sanitise_spam_learning_status, which an older agent's spam_learning_status
	 * job also reaches) and the site's mail domains. With a domain: its Setup
	 * rows (id, status, severity, label), what a read-only run did not ask, its
	 * flags, its DNS side by side and its send outcomes, each held to its shape.
	 * Anything else the node sent is dropped. Pure; the processor test drives it.
	 */
	/** Why one nameserver gave no clean answer (AuthoritativeDns::probe()'s words). */
	const MAILBOX_NS_REASONS = array('no_reply', 'not_response', 'truncated', 'not_authoritative', 'error_code', 'malformed', 'cname');

	/** What a domain does with mail for an address nobody created (InboundEmailDomain::unmatched_policy()'s words), and each in words. */
	const MAILBOX_UNMATCHED = array('store', 'forward', 'forward_unconfirmed', 'refuse', 'drop');
	const MAILBOX_UNMATCHED_WORDS = array(
		'store'               => 'mail for any other address is kept',
		'forward'             => 'mail for any other address is forwarded',
		'forward_unconfirmed' => 'mail for any other address is accepted but not forwarded (the address has not confirmed)',
		'refuse'              => 'mail for any other address is refused',
		'drop'                => 'mail for any other address is accepted and dropped',
	);

	/**
	 * A mailbox_status domain row's arrival counts: non-negative ints, the
	 * minute-cut time, read|unreadable and capped. [] from an older script
	 * that sends none, so the row reads as before.
	 */
	private static function mailbox_domain_arrivals(array $row) {
		if (!array_key_exists('arrivals', $row)) {
			return array();
		}
		$count = function ($v) { return (is_int($v) && $v >= 0) ? $v : null; };
		$time = $row['last_received_time'] ?? null;
		$read = ($row['arrivals'] ?? null) === 'read';
		return array(
			'catch_all'                => ($row['catch_all'] ?? null) === true,
			'unmatched'                => in_array($row['unmatched'] ?? null, self::MAILBOX_UNMATCHED, true) ? $row['unmatched'] : null,
			'mailboxes'                => $count($row['mailboxes'] ?? null),
			'mailboxes_never_received' => $read ? $count($row['mailboxes_never_received'] ?? null) : null,
			'received_7d'              => $read ? $count($row['received_7d'] ?? null) : null,
			'last_received_time'       => ($read && is_string($time) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}Z$/', $time)) ? $time : null,
			'arrivals'                 => $read ? 'read' : 'unreadable',
			'capped'                   => ($row['capped'] ?? null) === true,
		);
	}

	/**
	 * One nameserver row that gave no clean answer, in words: why, how long,
	 * and what TCP 53 said. "nothing came back in 2000 ms (TCP 53 open)",
	 * "refused at once (3 ms)". A row from an older script reads "no clean answer".
	 */
	public static function mailbox_ns_words(array $a) {
		if (($a['status'] ?? '') === 'no_answer') {
			return 'no such record';
		}
		$reason = $a['reason'] ?? null;
		$ms = $a['ms'] ?? null;
		$tcp_words = array('skipped' => 'not tried: an inside-network address', 'unreachable' => 'unreachable: this machine has no route to it');
		$tcp = isset($a['tcp_53']) ? ' (TCP 53 ' . ($tcp_words[$a['tcp_53']] ?? $a['tcp_53']) . ')' : '';
		if (($a['tcp_53'] ?? null) === 'unreachable' && $reason === 'no_reply' && !isset($a['skipped_after'])) {
			return 'this machine has no route to it' . (is_int($ms) ? ' (' . $ms . ' ms)' : '');
		}
		if ($reason === 'no_reply') {
			if (isset($a['skipped_after'])) {
				return 'not asked again: it gave no reply for ' . str_replace('_', ' ', $a['skipped_after']) . $tcp;
			}
			if (is_int($ms) && $ms < 500) {
				return 'failed at once (' . $ms . ' ms)' . $tcp;
			}
			return 'nothing came back' . (is_int($ms) ? ' in ' . $ms . ' ms' : '') . $tcp;
		}
		$words = array(
			'not_response'      => 'sent something that was not a DNS reply',
			'truncated'         => 'its reply was cut short',
			'not_authoritative' => 'answered, but not as the zone\'s own server',
			'error_code'        => 'answered with an error code',
			'malformed'         => 'its reply could not be read',
			'cname'             => 'answered with an alias (CNAME)',
		);
		if (is_string($reason) && isset($words[$reason])) {
			return $words[$reason] . (is_int($ms) ? ' (' . $ms . ' ms)' : '');
		}
		return 'no clean answer';
	}

	/** A mailbox_status domain row's arrival counts in words, '' from an older script. */
	public static function mailbox_arrival_words(array $md) {
		if (!isset($md['arrivals'])) {
			return '';
		}
		if ($md['arrivals'] !== 'read') {
			return '; whether mail has reached its mailboxes could not be read';
		}
		$m = (int)($md['mailboxes'] ?? 0);
		$out = '; ' . number_format($m) . ' mailbox' . ($m === 1 ? '' : 'es') . (!empty($md['capped']) ? ' (only the first 1,000 asked about)' : '');
		if ($m > 0 && (int)$md['mailboxes_never_received'] > 0) {
			$out .= ', no mail has reached ' . number_format((int)$md['mailboxes_never_received']) . ' of ' . number_format($m);
		}
		$out .= '; ' . number_format((int)$md['received_7d']) . ' received by its mailboxes in 7 days';
		$out .= $md['last_received_time'] !== null
			? ', the newest ' . str_replace(array('T', 'Z'), array(' ', ' UTC'), $md['last_received_time'])
			: ', none ever';
		$unmatched = (string)($md['unmatched'] ?? '');
		if (isset(self::MAILBOX_UNMATCHED_WORDS[$unmatched])) {
			$out .= '; ' . self::MAILBOX_UNMATCHED_WORDS[$unmatched]
				. (in_array($unmatched, array('store', 'forward'), true) ? ' and is not counted' : '');
		} elseif (!empty($md['catch_all'])) {
			$out .= ' (it has a catch-all, whose mail is not counted)';
		}
		return $out;
	}

	/**
	 * Why the site could not read a report it filed (DeliverabilityReportIngest,
	 * dvr_unread_reason), and the ones that mean our parser fell short, which the
	 * node page counts; no_parser and junk that only looked like a report are not.
	 */
	const MAILBOX_UNREAD_REASONS = array('no_candidate_part', 'part_empty_or_too_big', 'jail_failed', 'not_extractable',
		'unknown_structure', 'parse_exception', 'no_parser',
		// A row filed before the site recorded a reason (mailbox_status 1.3.0).
		'not_recorded');
	const MAILBOX_UNREAD_FELL_SHORT = array('not_extractable', 'unknown_structure', 'parse_exception', 'jail_failed');
	/** The report kinds the site files (DeliverabilityReport KIND_*); any other reads 'other'. */
	const MAILBOX_REPORT_KINDS = array('dmarc_aggregate', 'tlsrpt', 'arf', 'unknown');

	/**
	 * mailbox_status's unread_reports (specs/agent_words_outbox_email_window.md
	 * WP4): reports the site could not read. Anyone on the internet can file
	 * one, so every value is held to a closed shape again here:
	 *   counts: {hosted domain: {reason word: n >= 0}}, the last 7 days
	 *   newest: up to 5 of {time, kind, reason, sender_domain, payload_name,
	 *           payload_type, payload_size, payload_magic, raw_cut}
	 * An item whose reason is not a compiled word is dropped; a kind, name or
	 * type outside its shape reads 'other'; a sender domain, time, size or
	 * magic outside its shape is left out. null when the section is not an object.
	 */
	public static function mailbox_unread_reports($in) {
		// The node sends {counts: [{domain, reasons: {word: n}}], newest: [...]},
		// or {error: unreadable} when its table cannot be read: nothing to hold.
		// What this returns holds counts as {domain: {word: n}}, and the pages
		// run this again on what was held, so both shapes are read and the
		// answer of a second pass is the first's.
		if (!is_array($in) || isset($in['error'])) { return null; }
		$counts = array();
		$raw = is_array($in['counts'] ?? null) ? $in['counts'] : array();
		$entries = array();
		foreach (array_slice($raw, 0, 100, true) as $key => $entry) {
			if (is_int($key)) {
				// The node's list.
				$entries[] = array(is_array($entry) && is_string($entry['domain'] ?? null) ? $entry['domain'] : null,
					is_array($entry) ? ($entry['reasons'] ?? null) : null);
			} else {
				// What a first pass held.
				$entries[] = array($key, $entry);
			}
		}
		foreach ($entries as $pair) {
			$domain = self::mailbox_domain($pair[0]);
			$by_reason = $pair[1];
			if ($domain === null || !is_array($by_reason)) { continue; }
			$row = array();
			foreach (self::MAILBOX_UNREAD_REASONS as $reason) {
				if (is_int($by_reason[$reason] ?? null) && $by_reason[$reason] >= 0) {
					$row[$reason] = $by_reason[$reason];
				}
			}
			$counts[$domain] = $row;
		}
		$newest = array();
		foreach (array_slice(is_array($in['newest'] ?? null) ? $in['newest'] : array(), 0, 20) as $r) {
			if (count($newest) >= 5) { break; }
			if (!is_array($r) || !in_array($r['reason'] ?? null, self::MAILBOX_UNREAD_REASONS, true)) { continue; }
			$item = array(
				'reason'  => $r['reason'],
				'kind'    => in_array($r['kind'] ?? null, self::MAILBOX_REPORT_KINDS, true) ? $r['kind'] : 'other',
				'raw_cut' => ($r['raw_cut'] ?? null) === true,
			);
			$time = $r['time'] ?? null;
			if (is_string($time) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?Z$/', $time)) {
				$item['time'] = $time;
			}
			$sender = self::mailbox_domain($r['sender_domain'] ?? null);
			if ($sender !== null) {
				$item['sender_domain'] = $sender;
			}
			if (array_key_exists('payload_name', $r) && $r['payload_name'] !== null) {
				$name = $r['payload_name'];
				$item['payload_name'] = (is_string($name) && strlen($name) <= 200
					&& preg_match('/^[A-Za-z0-9._-]+(![A-Za-z0-9._-]+)*$/', $name)) ? $name : 'other';
			}
			if (array_key_exists('payload_type', $r) && $r['payload_type'] !== null) {
				$type = $r['payload_type'];
				$item['payload_type'] = (is_string($type) && strlen($type) <= 100
					&& preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $type)) ? $type : 'other';
			}
			if (is_int($r['payload_size'] ?? null) && $r['payload_size'] >= 0) {
				$item['payload_size'] = $r['payload_size'];
			}
			if (is_string($r['payload_magic'] ?? null) && preg_match('/^[0-9a-f]{8}$/', $r['payload_magic'])) {
				$item['payload_magic'] = $r['payload_magic'];
			}
			$newest[] = $item;
		}
		return array('counts' => $counts, 'newest' => $newest);
	}

	/** How many of a held unread_reports section's reports this week our parser fell short on. */
	public static function mailbox_unread_fell_short(array $u) {
		$n = 0;
		foreach (is_array($u['counts'] ?? null) ? $u['counts'] : array() as $by_reason) {
			foreach (self::MAILBOX_UNREAD_FELL_SHORT as $reason) {
				$n += (is_array($by_reason) && is_int($by_reason[$reason] ?? null)) ? $by_reason[$reason] : 0;
			}
		}
		return $n;
	}

	/** The Mailbox line's words for a held unread_reports section: "3 reports this week could not be read". */
	public static function mailbox_unread_words(array $u) {
		$n = self::mailbox_unread_fell_short($u);
		return number_format($n) . ' report' . ($n === 1 ? '' : 's') . ' this week could not be read';
	}

	public static function sanitise_mailbox_status($d) {
		if (!is_array($d) || !array_key_exists('domain', $d)) {
			$out = self::sanitise_spam_learning_status($d);
			if (!empty($out['read']) && ($out['mailbox'] ?? '') === 'active' && is_array($d['domains'] ?? null)) {
				$out['domains'] = array();
				foreach (array_slice($d['domains'], 0, 100) as $row) {
					$name = is_array($row) ? self::mailbox_domain($row['domain'] ?? null) : null;
					if ($name !== null) {
						$out['domains'][] = array('domain' => $name, 'enabled' => ($row['enabled'] ?? null) === true,
							'protected' => ($row['protected'] ?? null) === true) + self::mailbox_domain_arrivals($row);
					}
				}
			}
			// Reports the site could not read (WP4); absent from an older script.
			if (!empty($out['read']) && ($out['mailbox'] ?? '') === 'active' && is_array($d) && array_key_exists('unread_reports', $d)) {
				$unread = self::mailbox_unread_reports($d['unread_reports']);
				if ($unread !== null) {
					$out['unread_reports'] = $unread;
				}
			}
			return $out;
		}
		$domain = self::mailbox_domain($d['domain']);
		if ($domain === null || ($d['mailbox'] ?? null) !== 'active') {
			return array('read' => false);
		}
		if (isset($d['refused'])) {
			return array('read' => true, 'mailbox' => 'active', 'domain' => $domain,
				'refused' => $d['refused'] === 'not_a_hosted_domain' ? 'not_a_hosted_domain' : 'refused');
		}
		$statuses = array('pass', 'fail', 'warn', 'unknown', 'info', 'optional');
		$checks = array();
		foreach (array_slice(is_array($d['checks'] ?? null) ? $d['checks'] : array(), 0, 80) as $row) {
			if (!is_array($row)) { continue; }
			$checks[] = array(
				'id'       => self::mailbox_word($row['id'] ?? null),
				'status'   => in_array($row['status'] ?? null, $statuses, true) ? $row['status'] : 'unknown',
				'severity' => in_array($row['severity'] ?? null, array('required', 'recommended', 'optional', 'info'), true) ? $row['severity'] : '',
				'label'    => mb_substr(trim(strip_tags((string)($row['label'] ?? ''))), 0, 120),
				// Which kinds of fix Setup offers for the row, words only; null
				// from a node whose script does not say.
				'fix'      => (is_array($row['fix'] ?? null) && array_is_list($row['fix'])
					? array_values(array_intersect(array('none', 'action', 'command', 'dns_record', 'link', 'text'), array_filter($row['fix'], 'is_string'))) : null) ?: null,
				'fix_action' => is_string($row['fix_action'] ?? null) && preg_match('/^[a-z_]{1,40}$/', $row['fix_action']) ? $row['fix_action'] : null,
			);
		}
		$f = is_array($d['flags'] ?? null) ? $d['flags'] : array();
		$flags = array();
		foreach (array('enabled', 'protected', 'send_lock_requested', 'sealed_key_present', 'owner_set', 'owner_has_vault') as $k) {
			$flags[$k] = ($f[$k] ?? null) === true;
		}
		$flags['selector'] = preg_match('/^[a-z0-9-]{1,63}$/', (string)($f['selector'] ?? '')) ? (string)$f['selector'] : '';
		$flags['forwarding_subdomain'] = self::mailbox_domain($f['forwarding_subdomain'] ?? null) ?? '';

		$answers = function ($v) {
			$out = array();
			foreach (array_slice(is_array($v) ? $v : array(), 0, 8) as $a) {
				if (is_string($a)) { $out[] = mb_substr(preg_replace('/[\x00-\x1f\x7f]/', '', $a), 0, 512); }
			}
			return $out;
		};
		$dns = array();
		$records = array('mx', 'spf', 'dmarc', 'dkim_ordinary', 'dkim_sealed', 'forwarding_mx', 'forwarding_spf');
		foreach (array_slice(is_array($d['dns'] ?? null) ? $d['dns'] : array(), 0, 12) as $row) {
			if (!is_array($row) || !in_array($row['record'] ?? null, $records, true)) { continue; }
			$name = (string)($row['name'] ?? '');
			$node = is_array($row['node'] ?? null) ? $row['node'] : array();
			$auth = array();
			foreach (array_slice(is_array($row['authoritative'] ?? null) ? $row['authoritative'] : array(), 0, 6) as $a) {
				if (!is_array($a) || @inet_pton((string)($a['nameserver'] ?? '')) === false) { continue; }
				$ns = array('nameserver' => (string)$a['nameserver'],
					'status' => in_array($a['status'] ?? null, array('answer', 'no_answer', 'no_clean_answer'), true) ? $a['status'] : 'no_clean_answer',
					'answer' => $answers($a['answer'] ?? null));
				// An older script sends none of these; each is kept only in its compiled form.
				if (in_array($a['reason'] ?? null, self::MAILBOX_NS_REASONS, true)) {
					$ns['reason'] = $a['reason'];
				}
				if (array_key_exists('ms', $a)) {
					$ns['ms'] = (is_int($a['ms']) && $a['ms'] >= 0 && $a['ms'] <= 10000) ? $a['ms'] : null;
				}
				if (in_array($a['tcp_53'] ?? null, array('open', 'closed', 'unreachable', 'timeout', 'skipped'), true)) {
					$ns['tcp_53'] = $a['tcp_53'];
				}
				if (in_array($a['skipped_after'] ?? null, $records, true)) {
					$ns['skipped_after'] = $a['skipped_after'];
				}
				$auth[] = $ns;
			}
			$ttl = $node['ttl_left'] ?? null;
			$dns[] = array(
				'record'        => $row['record'],
				'name'          => (strlen($name) <= 253 && preg_match('/^[a-z0-9._-]+$/', $name)) ? $name : '',
				'type'          => in_array($row['type'] ?? null, array('MX', 'TXT'), true) ? $row['type'] : '',
				'node'          => array(
					'status'   => in_array($node['status'] ?? null, array('answer', 'no_answer', 'error'), true) ? $node['status'] : 'error',
					'answer'   => $answers($node['answer'] ?? null),
					'ttl_left' => $ttl === null ? null : self::host_report_count($ttl),
				),
				'authoritative' => $auth,
				'verdict'       => in_array($row['verdict'] ?? null, array('agree', 'node_differs', 'nameservers_disagree', 'zone_unreadable', 'node_error'), true)
					? $row['verdict'] : 'zone_unreadable',
				'setup_reads'   => ($row['setup_reads'] ?? null) === 'node' ? 'node' : 'authoritative',
			);
		}

		$outcomes = null;
		$so = $d['send_outcomes'] ?? null;
		if (is_array($so) && isset($so['error'])) {
			$outcomes = array('error' => 'unreadable');
		} elseif (is_array($so)) {
			$outcomes = array();
			$time = function ($t) { return (is_string($t) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $t)) ? $t : null; };
			foreach (array_slice($so, 0, 20) as $row) {
				if (!is_array($row)) { continue; }
				$outcomes[] = array(
					'path'       => self::mailbox_word($row['path'] ?? null, 40),
					'outcome'    => in_array($row['outcome'] ?? null, array('signed', 'unsigned', 'handed_on'), true) ? $row['outcome'] : self::mailbox_word($row['outcome'] ?? null, 40),
					'selector'   => self::mailbox_word($row['selector'] ?? null, 63),
					'd'          => self::mailbox_domain($row['d'] ?? null) ?? '',
					'reason'     => self::mailbox_word($row['reason'] ?? null, 64),
					'provider'   => self::mailbox_word($row['provider'] ?? null, 120),
					'test_mode'  => ($row['test_mode'] ?? null) === true,
					'count'      => self::host_report_count($row['count'] ?? null),
					'first_time' => $time($row['first_time'] ?? null),
					'last_time'  => $time($row['last_time'] ?? null),
				);
			}
		}

		$checked_at = (string)($d['checked_at'] ?? '');
		return array(
			'read'          => true,
			'mailbox'       => 'active',
			'domain'        => $domain,
			'checked_at'    => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $checked_at) ? $checked_at : null,
			'checks'        => $checks,
			'not_asked'     => array_values(array_intersect(array('fleet', 'provider_api'), is_array($d['not_asked'] ?? null) ? $d['not_asked'] : array())),
			'flags'         => $flags,
			'dns'           => $dns,
			'send_outcomes' => $outcomes,
		);
	}

	/**
	 * A mail_test_send job's result: whether the message went, its token,
	 * sender, recipient and subject (all compiled on the node), or the reason
	 * it was refused. Pure; the processor test drives it.
	 */
	public static function sanitise_mail_test_send($d) {
		if (!is_array($d)) {
			return array('read' => false);
		}
		if (($d['mailbox'] ?? null) === 'inactive') {
			return array('read' => true, 'mailbox' => 'inactive');
		}
		$domain = self::mailbox_domain($d['domain'] ?? null);
		if ($domain === null) {
			return array('read' => false);
		}
		$refusals = array('not_a_hosted_domain', 'protected', 'email_test_mode', 'email_dry_run', 'too_soon', 'busy', 'no_rate_record');
		if (isset($d['refused'])) {
			return array('read' => true, 'domain' => $domain, 'sent' => false,
				'refused' => in_array($d['refused'], $refusals, true) ? $d['refused'] : 'refused',
				'retry_after_seconds' => isset($d['retry_after_seconds']) ? self::host_report_count($d['retry_after_seconds']) : null);
		}
		$email = function ($v) { return (is_string($v) && strlen($v) <= 254 && filter_var($v, FILTER_VALIDATE_EMAIL)) ? $v : ''; };
		$sent = ($d['sent'] ?? null) === true;
		$token = (string)($d['token'] ?? '');
		return array(
			'read'      => true,
			'domain'    => $domain,
			'sent'      => $sent,
			'token'     => $sent && preg_match('/^[0-9a-f]{16}$/', $token) ? $token : null,
			'from'      => $email($d['from'] ?? null),
			'to'        => $email($d['to'] ?? null),
			'subject'   => $sent ? mb_substr(preg_replace('/[\x00-\x1f\x7f]/', '', (string)($d['subject'] ?? '')), 0, 120) : null,
			'transport' => self::mailbox_word($d['transport'] ?? null, 40),
			'error'     => $sent ? null : mb_substr(strip_tags((string)($d['error'] ?? '')), 0, 240),
			'sent_at'   => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string)($d['sent_at'] ?? '')) ? $d['sent_at'] : null,
		);
	}

	private static function process_mail_test_send($job) {
		$job->set('mjb_result', json_encode(self::sanitise_mail_test_send(self::script_json($job))));
		$job->save();
	}

	/** The words a mail_log_summary carries, as the node compiles them. */
	const MAIL_LOG_OUTCOMES = array('delivered', 'deferred', 'handler_refused', 'expired', 'refused');
	const MAIL_LOG_REFUSALS = array('blocklist', 'relay_denied', 'unknown_recipient', 'lookup_failure', 'tls', 'other');
	const MAIL_LOG_BLOCKLIST_MATCHED = array('client', 'helo', 'sender', 'other');
	/** What became of a message a system account on the node handed to its mail server (mail_log_summary.php's MLS_OWN_OUTCOMES). */
	const MAIL_LOG_OWN_OUTCOMES = array('delivered', 'handler_refused', 'deferred', 'expired', 'sent_out', 'refused_out', 'machine_mailbox');
	/**
	 * The only names a mail_log_summary row may carry for a sender or recipient,
	 * and only on a row about a system account's own mail (mail_log_summary.php's
	 * MLS_ROLES; a test holds the two lists equal).
	 */
	const MAIL_LOG_ROLES = array('root', 'www-data', 'postgres', 'postfix', 'nobody', 'daemon', 'mailer-daemon', 'postmaster');
	const MAIL_LOG_OWN_RECENT = 10;

	/**
	 * What a problem row and the queue may say. MIRRORS of MLS_PROBLEM_PROGRAMS,
	 * MLS_PROBLEM_LEVELS, MLS_PROBLEM_REASONS, MLS_QUEUES, MLS_QUEUE_AGE_BANDS
	 * and MLS_QUEUE_REASONS in the node's mail_log_summary.php; the label is
	 * what the job page shows.
	 */
	const MAIL_LOG_PROBLEM_PROGRAMS = array('smtpd', 'smtp', 'qmgr', 'cleanup', 'pickup', 'local', 'pipe', 'bounce', 'trivial-rewrite',
		'master', 'postfix-script', 'tlsmgr', 'anvil', 'other');
	const MAIL_LOG_PROBLEM_LEVELS = array('warning', 'error', 'fatal', 'panic', 'delivery');
	const MAIL_LOG_PROBLEM_REASONS = array(
		'transport_unavailable' => 'a delivery service could not be reached',
		'table_lookup'          => 'a lookup table could not be read',
		'table_stale'           => 'a lookup table is older than its source file',
		'parameter_unknown'     => 'a setting Postfix does not know',
		'permission_denied'     => 'permission denied',
		'no_space'              => 'no space left',
		'tls_library'           => 'a TLS or certificate problem',
		'process_exited'        => 'one of its programs exited or was killed',
		'client_name_mismatch'  => 'a sending server\'s name does not match its address',
		'handler_refused_store' => 'the delivery handler was refused the site\'s shared store',
		'other'                 => 'something else',
	);
	/** The reasons whose row may name what failed, and what kind of name it is. */
	const MAIL_LOG_PROBLEM_SUBJECTS = array('transport_unavailable' => 'service', 'parameter_unknown' => 'setting',
		'table_lookup' => 'table', 'table_stale' => 'table');
	const MAIL_LOG_PROBLEM_MAX_ROWS = 40;
	const MAIL_LOG_QUEUES = array('active', 'deferred', 'hold', 'incoming', 'other');
	const MAIL_LOG_QUEUE_AGE_BANDS = array('under_1h' => 'under an hour', 'under_4h' => 'under four hours',
		'under_1d' => 'under a day', 'over_1d' => 'over a day');
	const MAIL_LOG_QUEUE_REASONS = array(
		'configuration_error'  => 'a configuration error on this server',
		'connection_refused'   => 'the receiving server refused the connection',
		'connection_timed_out' => 'the receiving server could not be reached in time',
		'host_not_found'       => 'the receiving server\'s name was not found',
		'tls_failed'           => 'TLS failed',
		'refused_by_receiver'  => 'the receiving server said try later',
		'greylisted'           => 'the receiving server greylisted it',
		'mailbox_full'         => 'the recipient\'s mailbox is full',
		'handler_failed'       => 'the site\'s delivery handler failed',
		'other'                => 'another reason',
	);

	/**
	 * mail_log_summary's problems, each row rebuilt from the words, numbers and
	 * times this side knows. A subject is kept only on a reason that carries
	 * one and only in the pattern of that kind of name. Null when the node sent
	 * no such section (a release before it).
	 */
	private static function mail_log_problems($p) {
		if (!is_array($p) || !is_array($p['rows'] ?? null)) {
			return null;
		}
		$time = function ($v) { return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}Z$/', $v)) ? $v : null; };
		$rows = array();
		foreach (array_slice(array_values($p['rows']), 0, self::MAIL_LOG_PROBLEM_MAX_ROWS) as $row) {
			if (!is_array($row) || !in_array($row['program'] ?? null, self::MAIL_LOG_PROBLEM_PROGRAMS, true)
					|| !in_array($row['level'] ?? null, self::MAIL_LOG_PROBLEM_LEVELS, true)
					|| !is_string($row['reason'] ?? null) || !isset(self::MAIL_LOG_PROBLEM_REASONS[$row['reason']])
					|| !is_int($row['count'] ?? null) || $row['count'] < 1) {
				continue;
			}
			$subject = null;
			$kind = self::MAIL_LOG_PROBLEM_SUBJECTS[$row['reason']] ?? null;
			if ($kind !== null && is_string($row['subject'] ?? null)
					&& preg_match($kind === 'table' ? '/^[A-Za-z0-9._-]{1,60}\z/' : '/^[a-z0-9_-]{1,40}\z/', $row['subject'])) {
				$subject = $row['subject'];
			}
			$rows[] = array('program' => $row['program'], 'level' => $row['level'], 'reason' => $row['reason'], 'subject' => $subject,
				'count' => $row['count'], 'first' => $time($row['first'] ?? null), 'last' => $time($row['last'] ?? null));
		}
		return array('rows' => $rows, 'more' => (is_int($p['more'] ?? null) && $p['more'] >= 0) ? $p['more'] : 0);
	}

	/**
	 * mail_log_summary's queue: a count per queue, the oldest message's age as
	 * a band, a count per compiled reason. Null when the node sent none (a
	 * release before it, or a queue it could not list).
	 */
	private static function mail_log_queue($q) {
		if (!is_array($q) || !is_array($q['counts'] ?? null)) {
			return null;
		}
		$count = function ($v) { return (is_int($v) && $v >= 0) ? $v : 0; };
		$counts = array();
		foreach (self::MAIL_LOG_QUEUES as $k) {
			$counts[$k] = $count($q['counts'][$k] ?? null);
		}
		$reasons = array();
		$r = is_array($q['deferred_reasons'] ?? null) ? $q['deferred_reasons'] : array();
		foreach (array_keys(self::MAIL_LOG_QUEUE_REASONS) as $k) {
			$reasons[$k] = $count($r[$k] ?? null);
		}
		return array('counts' => $counts,
			'oldest' => (is_string($q['oldest'] ?? null) && isset(self::MAIL_LOG_QUEUE_AGE_BANDS[$q['oldest']])) ? $q['oldest'] : null,
			'deferred_reasons' => $reasons, 'truncated' => ($q['truncated'] ?? null) === true);
	}

	/**
	 * A mail_log_summary answer's own_mail block: what became of mail handed to
	 * the mail server on the machine itself. Counts as non-negative ints; at
	 * most MAIL_LOG_OWN_RECENT rows, each an outcome from its list, a time, a
	 * yes/no, a domain, and a role only from MAIL_LOG_ROLES. Null from a node
	 * whose script sends none.
	 */
	private static function mail_log_own_mail($o) {
		if (!is_array($o)) {
			return null;
		}
		$count = function ($v) { return (is_int($v) && $v >= 0) ? $v : 0; };
		$role = function ($v) { return in_array($v, self::MAIL_LOG_ROLES, true) ? $v : null; };
		$c = is_array($o['counts'] ?? null) ? $o['counts'] : array();
		$counts = array();
		foreach (self::MAIL_LOG_OWN_OUTCOMES as $k) {
			$counts[$k] = $count($c[$k] ?? null);
		}
		$recent = array();
		foreach (array_slice(is_array($o['recent'] ?? null) ? array_values($o['recent']) : array(), 0, self::MAIL_LOG_OWN_RECENT) as $row) {
			$time = is_array($row) ? ($row['time'] ?? null) : null;
			if (!is_array($row) || !in_array($row['outcome'] ?? null, self::MAIL_LOG_OWN_OUTCOMES, true)
					|| !is_string($time) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}Z$/', $time)) {
				continue;
			}
			$recent[] = array(
				'time'      => $time,
				'outcome'   => $row['outcome'],
				'notice'    => ($row['notice'] ?? null) === true,
				'from_role' => $role($row['from_role'] ?? null),
				'to_role'   => $role($row['to_role'] ?? null),
				'to_domain' => self::mailbox_domain($row['to_domain'] ?? null),
			);
		}
		$lc = is_array($o['loopback_counts'] ?? null) ? $o['loopback_counts'] : array();
		$sc = is_array($o['site_counts'] ?? null) ? $o['site_counts'] : array();
		$loop = array();
		$site = array();
		foreach (self::MAIL_LOG_OWN_OUTCOMES as $k) {
			$loop[$k] = $count($lc[$k] ?? null);
			$site[$k] = $count($sc[$k] ?? null);
		}
		return array(
			'submitted'       => $count($o['submitted'] ?? null),
			'site_submitted'  => $count($o['site_submitted'] ?? null),
			'other_submitted' => $count($o['other_submitted'] ?? null),
			'loopback_submitted' => $count($o['loopback_submitted'] ?? null),
			'counts'          => $counts,
			'site_counts'     => $site,
			'loopback_counts' => $loop,
			'recent'          => $recent,
		);
	}

	/**
	 * A mail_log_summary job's result: every field held to its compiled set as
	 * on the node — counts as non-negative ints, times to the minute, outcome
	 * and reason words from their lists, and each domain only when it is a
	 * plain ASCII domain. Anything else the node sent is dropped, a role on a
	 * row about mail from outside among it: a role is kept only in own_mail. Pure; the
	 * processor test drives it.
	 */
	public static function sanitise_mail_log_summary($d) {
		if (!is_array($d)) {
			return array('read' => false);
		}
		$hours = (is_int($d['hours'] ?? null) && $d['hours'] >= 1 && $d['hours'] <= 168) ? $d['hours'] : null;
		if (isset($d['refused'])) {
			return array('read' => true, 'hours' => $hours,
				'refused' => in_array($d['refused'], array('no_postfix', 'journal_unreadable'), true) ? $d['refused'] : 'refused');
		}
		$count = function ($v) { return (is_int($v) && $v >= 0) ? $v : 0; };
		$time = function ($v) { return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}Z$/', $v)) ? $v : null; };
		$domain = function ($v) {
			return (is_string($v) && strlen($v) <= 253 && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $v)) ? $v : null;
		};
		$c = is_array($d['counts'] ?? null) ? $d['counts'] : array();
		$r = is_array($c['refused'] ?? null) ? $c['refused'] : array();
		$refused = array();
		foreach (self::MAIL_LOG_REFUSALS as $k) {
			$refused[$k] = $count($r[$k] ?? null);
		}
		$m = is_array($c['blocklist_matched'] ?? null) ? $c['blocklist_matched'] : array();
		$matched = array();
		foreach (self::MAIL_LOG_BLOCKLIST_MATCHED as $k) {
			$matched[$k] = $count($m[$k] ?? null);
		}
		$recent = array();
		foreach (array_slice(is_array($d['recent'] ?? null) ? $d['recent'] : array(), 0, 20) as $row) {
			if (!is_array($row) || !in_array($row['outcome'] ?? null, self::MAIL_LOG_OUTCOMES, true) || $time($row['time'] ?? null) === null) {
				continue;
			}
			$out = array('time' => $row['time'], 'outcome' => $row['outcome']);
			if ($row['outcome'] === 'refused') {
				$out['reason'] = in_array($row['reason'] ?? null, self::MAIL_LOG_REFUSALS, true) ? $row['reason'] : 'other';
				$out['code'] = in_array($row['code'] ?? null, array('4xx', '5xx'), true) ? $row['code'] : null;
				if ($out['reason'] === 'blocklist') {
					$out['matched'] = in_array($row['matched'] ?? null, self::MAIL_LOG_BLOCKLIST_MATCHED, true) ? $row['matched'] : 'other';
					$out['client_domain'] = $domain($row['client_domain'] ?? null);
				}
			}
			$out['from_domain'] = $domain($row['from_domain'] ?? null);
			$out['to_domain'] = $domain($row['to_domain'] ?? null);
			$recent[] = $out;
		}
		return array(
			'read'                => true,
			'hours'               => $hours,
			'covers_from'         => $time($d['covers_from'] ?? null),
			'covers_window'       => ($d['covers_window'] ?? null) === true,
			'mail_log_from'       => $time($d['mail_log_from'] ?? null),
			'connections'         => $count($d['connections'] ?? null),
			'dropped_connections' => $count($d['dropped_connections'] ?? null),
			'counts'              => array(
				'delivered'       => $count($c['delivered'] ?? null),
				'deferred'        => $count($c['deferred'] ?? null),
				'handler_refused' => $count($c['handler_refused'] ?? null),
				'expired'         => $count($c['expired'] ?? null),
				'refused'         => $refused,
				'blocklist_matched' => $matched,
			),
			'recent'              => $recent,
			'own_mail'            => self::mail_log_own_mail($d['own_mail'] ?? null),
			'problems'            => self::mail_log_problems($d['problems'] ?? null),
			'queue'               => self::mail_log_queue($d['queue'] ?? null),
			'truncated'           => ($d['truncated'] ?? null) === true,
		);
	}

	private static function process_mail_log_summary($job) {
		$job->set('mjb_result', json_encode(self::sanitise_mail_log_summary(self::script_json($job))));
		$job->save();
	}

	private static function process_mailbox_status($job) {
		$job->set('mjb_result', json_encode(self::sanitise_mailbox_status(self::script_json($job))));
		$job->save();
	}

	/**
	 * A relay_status job's result (agent 1.101.0): this site's view of its mail
	 * relay. Every field is held to its shape (a version, a time, a count, a
	 * boolean or a short state word) and anything else the node sent is
	 * dropped. Pure; the processor test drives it.
	 */
	public static function sanitise_relay_status($d) {
		if (!is_array($d) || !in_array($d['mailbox'] ?? null, ['active', 'inactive'], true)) {
			return ['read' => false];
		}
		if ($d['mailbox'] === 'inactive') {
			return ['read' => true, 'mailbox' => 'inactive'];
		}
		$version = function ($v) { $v = (string)$v; return preg_match('/^\d+(\.\d+){0,3}$/', $v) ? $v : ''; };
		$time = function ($v) { $v = (string)$v; return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) ? $v : ''; };
		$word = function ($v) { $v = (string)$v; return preg_match('/^[a-z0-9_-]{1,40}$/', $v) ? $v : ''; };
		$bool = function ($v) { return $v === true; };
		$nbool = function ($v) { return is_bool($v) ? $v : null; };
		$count = function ($v) { return self::host_report_count($v); };
		$part = function ($v) { return is_array($v) ? $v : []; };
		$inbound = $part($d['inbound'] ?? null);
		$out = [
			'read'           => true,
			'mailbox'        => 'active',
			'relays_enabled' => $count($d['relays_enabled'] ?? null),
			'inbound'        => [
				'last_hour'   => $count($inbound['last_hour'] ?? null),
				'last_day'    => $count($inbound['last_day'] ?? null),
				'newest_time' => $time($inbound['newest_time'] ?? ''),
			],
		];
		if (($d['relay'] ?? null) !== 'active') {
			return $out + ['relay' => 'none'];
		}
		$v = $part($d['version'] ?? null);
		$h = $part($d['health'] ?? null);
		$t = $part($d['last_test'] ?? null);
		$m = $part($d['map'] ?? null);
		$p = $part($d['pickup'] ?? null);
		$k = $part($d['transport_key'] ?? null);
		return $out + [
			'relay'         => 'active',
			'relay_id'      => $count($d['relay_id'] ?? null),
			'route'         => in_array($d['route'] ?? null, ['hosted', 'cloud', 'hand'], true) ? $d['route'] : '',
			'version'       => [
				'running'            => $version($v['running'] ?? ''),
				'shipped'            => $version($v['shipped'] ?? ''),
				'standing'           => in_array($v['standing'] ?? null, ['current', 'behind', 'ahead', 'unknown'], true) ? $v['standing'] : '',
				'seals_for_browsers' => $bool($v['seals_for_browsers'] ?? null),
				'seals_post_quantum' => $bool($v['seals_post_quantum'] ?? null),
			],
			'health'        => [
				'state'        => $word($h['state'] ?? ''),
				'reason'       => $word($h['reason'] ?? ''),
				'failure'      => $word($h['failure'] ?? ''),
				'queue'        => $count($h['queue'] ?? null),
				'sole_tenant'  => $nbool($h['sole_tenant'] ?? null),
				'checked_time' => $time($h['checked_time'] ?? ''),
			],
			'last_test'     => [
				'tested_time' => $time($t['tested_time'] ?? ''),
				'probe_state' => $word($t['probe_state'] ?? ''),
				'probe_time'  => $time($t['probe_time'] ?? ''),
			],
			'map'           => [
				'version'        => $count($m['version'] ?? null),
				'last_push_time' => $time($m['last_push_time'] ?? ''),
				'last_attempt_time'   => $time($m['last_attempt_time'] ?? ''),
				'last_attempt_result' => in_array($m['last_attempt_result'] ?? null, ['success', 'skipped', 'error'], true) ? $m['last_attempt_result'] : '',
				'last_attempt_reason' => $word($m['last_attempt_reason'] ?? ''),
			],
			'pickup'        => [
				'last_pull_time'    => $time($p['last_pull_time'] ?? ''),
				'last_drained_time' => $time($p['last_drained_time'] ?? ''),
				'held'              => $count($p['held'] ?? null),
				'alarm_time'        => $time($p['alarm_time'] ?? ''),
			],
			'transport_key' => [
				'kind'          => in_array($k['kind'] ?? null, ['xwing', 'invalid', 'none'], true) ? $k['kind'] : '',
				'generation'    => $count($k['generation'] ?? null),
			],
		];
	}

	private static function process_relay_status($job) {
		$job->set('mjb_result', json_encode(self::sanitise_relay_status(self::script_json($job))));
		$job->save();
	}

	/** The refusal codes reboot_machine.sh gives. */
	const REBOOT_REFUSALS = ['container', 'no_systemd', 'data_root_run', 'no_escrow', 'packages', 'installers'];

	/**
	 * A reboot_machine job's result (agent 1.76.0): whether the reboot was
	 * scheduled, and the boot id it was asked from, which reboot_seen() checks
	 * each later host report against. came_back_at is filled in then. Pure;
	 * the processor test drives it.
	 */
	public static function sanitise_reboot_machine($d) {
		if (!is_array($d) || !array_key_exists('scheduled', $d)) {
			return ['read' => false];
		}
		$refused = in_array($d['refused'] ?? '', self::REBOOT_REFUSALS, true) ? $d['refused'] : '';
		return [
			'read'              => true,
			'scheduled'         => ($d['scheduled'] ?? null) === true && $refused === '',
			'already_scheduled' => ($d['already_scheduled'] ?? null) === true,
			'in_seconds'        => self::host_report_count($d['in_seconds'] ?? null),
			'boot_id_before'    => self::boot_id($d['boot_id_before'] ?? null),
			'refused'           => $refused,
			'reason'            => substr(preg_replace('#[^A-Za-z0-9 ,.:;()/_\'-]#', '', (string)($d['reason'] ?? '')), 0, 300),
			'came_back_at'      => null,
		];
	}

	/**
	 * A reboot_machine job's result. A scheduled reboot leaves the node to come
	 * back; the uptime pass asks it for a host report every
	 * RunNodeUptimeChecks::REBOOT_REFRESH_SECONDS until one carries a new boot
	 * id (reboot_awaited, reboot_seen).
	 */
	private static function process_reboot_machine($job) {
		$job->set('mjb_result', json_encode(self::sanitise_reboot_machine(self::script_json($job))));
		$job->save();
	}

	/** Sites and records each a site_state_report lists at most (the word's stateReportMaxSites and stateReportMaxEntries). */
	const SITE_STATE_MAX_SITES = 100;
	const SITE_STATE_MAX_ENTRIES = 64;

	/** The records whose first line the word prints; any other record is named and sized only. */
	const SITE_STATE_VALUE_RECORDS = ['state', 'copy_of', 'forward', 'quiet', 'idblock'];

	/**
	 * A site_state_report job's result (agent 1.86.0): each site state
	 * directory's records by name, kind, size, mode, owner and time, a plain
	 * record's first line, and the agent's reading of its own site. Each field
	 * is held to the shape the word gives it, and a value is kept only on one
	 * of the plain records, so a node cannot have the job page print a secret
	 * record's contents. Pure; the processor test drives it.
	 */
	public static function sanitise_site_state_report($d) {
		if (!is_array($d) || !is_array($d['sites'] ?? null)) {
			return ['read' => false];
		}
		// A name as the word prints it: plain, or quoted with ASCII escapes.
		$text = function ($v, $max) { return substr(preg_replace('/[^\x20-\x7e]/', '', (string)$v), 0, $max); };
		$out = [
			'read'      => true,
			'sites_dir' => $text($d['sites_dir'] ?? '', 255),
			'exists'    => ($d['exists'] ?? null) === true,
			'sites'     => [],
			'truncated' => ($d['truncated'] ?? null) === true || count($d['sites']) > self::SITE_STATE_MAX_SITES,
		];
		if (is_array($d['reading'] ?? null)) {
			$r = $d['reading'];
			$out['reading'] = [
				'site'    => $text($r['site'] ?? '', 128),
				'reason'  => in_array($r['reason'] ?? '', ['', 'copy', 'switchover'], true) ? $r['reason'] : 'unknown',
				'copy_of' => is_int($r['copy_of'] ?? null) && $r['copy_of'] > 0 ? $r['copy_of'] : 0,
			];
			if (isset($r['error'])) { $out['reading']['error'] = $text($r['error'], 300); }
		}
		foreach (array_slice(array_values($d['sites']), 0, self::SITE_STATE_MAX_SITES) as $s) {
			if (!is_array($s)) { continue; }
			$entries = [];
			$listed = is_array($s['entries'] ?? null) ? array_values($s['entries']) : [];
			if (count($listed) > self::SITE_STATE_MAX_ENTRIES) { $out['truncated'] = true; }
			foreach (array_slice($listed, 0, self::SITE_STATE_MAX_ENTRIES) as $e) {
				if (!is_array($e)) { continue; }
				$name = $text($e['name'] ?? '', 400);
				if (isset($e['error'])) {
					$entries[] = ['name' => $name, 'error' => $text($e['error'], 300)];
					continue;
				}
				$kind = in_array($e['kind'] ?? '', ['file', 'dir', 'symlink', 'other'], true) ? $e['kind'] : 'other';
				$row = [
					'name'     => $name,
					'kind'     => $kind,
					'mode'     => preg_match('/^[0-7]{4}$/', (string)($e['mode'] ?? '')) ? $e['mode'] : '',
					'modified' => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string)($e['modified'] ?? '')) ? $e['modified'] : '',
				];
				if (is_bool($e['root_owned'] ?? null)) { $row['root_owned'] = $e['root_owned']; }
				if ($kind === 'file' && is_int($e['bytes'] ?? null) && $e['bytes'] >= 0) { $row['bytes'] = $e['bytes']; }
				if ($kind === 'file' && in_array($name, self::SITE_STATE_VALUE_RECORDS, true)
						&& is_string($e['value'] ?? null) && preg_match('/^[A-Za-z0-9 ._:-]{0,64}$/', $e['value'])) {
					$row['value'] = $e['value'];
				}
				$entries[] = $row;
			}
			$out['sites'][] = ['site' => $text($s['site'] ?? '', 160), 'entries' => $entries];
		}
		return $out;
	}

	/** A site_state_report job's result: the word answers its fields itself (a Go handler, not a script). */
	private static function process_site_state_report($job) {
		$job->set('mjb_result', json_encode(self::sanitise_site_state_report(self::extract_api_envelope_data($job->get('mjb_output') ?: ''))));
		$job->save();
	}

	/** How long after a reboot was asked for the plane still watches for the machine to come back. */
	const REBOOT_WATCH_HOURS = 24;

	/**
	 * The node's latest reboot_machine job inside REBOOT_WATCH_HOURS, as the
	 * node page and the uptime pass read it: {job, asked_at, scheduled,
	 * boot_id_before, came_back_at}, or null.
	 */
	public static function last_reboot($node) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs
			WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'reboot_machine' AND mjb_delete_time IS NULL
			  AND mjb_create_time > now() AT TIME ZONE 'UTC' - make_interval(hours => ?)
			ORDER BY mjb_management_job_id DESC LIMIT 1");
		$q->execute([(int)$node->key, self::REBOOT_WATCH_HOURS]);
		$id = $q->fetchColumn();
		if (!$id) {
			return null;
		}
		$job = new ManagementJob((int)$id, TRUE);
		$r = json_decode((string)$job->get('mjb_result'), true);
		$r = is_array($r) ? $r : [];
		return [
			'job'            => $job,
			'asked_at'       => (string)$job->get('mjb_create_time'),
			'status'         => (string)$job->get('mjb_status'),
			'scheduled'      => (string)$job->get('mjb_status') === 'completed' && !empty($r['scheduled']),
			'boot_id_before' => (string)($r['boot_id_before'] ?? ''),
			'came_back_at'   => $r['came_back_at'] ?? null,
		];
	}

	/**
	 * The newest answered mailbox_status of the last 8 days that carried
	 * unread_reports, for the node page's Mailbox line: ['job' => ManagementJob,
	 * 'unread' => the held section], or null. Re-held on read, so a row stored
	 * before mailbox_unread_reports existed cannot reach the page unchecked.
	 */
	public static function last_unread_reports($node) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs
			WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'mailbox_status' AND mjb_status = 'completed'
			  AND mjb_delete_time IS NULL AND mjb_create_time > now() AT TIME ZONE 'UTC' - make_interval(days => 8)
			ORDER BY mjb_management_job_id DESC LIMIT 5");
		$q->execute([(int)$node->key]);
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			$job = new ManagementJob((int)$id, TRUE);
			$r = json_decode((string)$job->get('mjb_result'), true);
			if (is_array($r) && array_key_exists('unread_reports', $r)) {
				$unread = self::mailbox_unread_reports($r['unread_reports']);
				return $unread === null ? null : ['job' => $job, 'unread' => $unread];
			}
		}
		return null;
	}

	/** A scheduled reboot not yet seen to have happened: the uptime pass keeps asking for host reports. */
	public static function reboot_awaited($node): bool {
		$last = self::last_reboot($node);
		return $last !== null && $last['scheduled'] && empty($last['came_back_at']);
	}

	/**
	 * A host report from a machine this plane asked to reboot: when its boot id
	 * is not the one the reboot_machine job recorded, the reboot happened, and
	 * the job says when it was seen (came_back_at).
	 */
	private static function reboot_seen($node, array $report, $read_at) {
		$boot = (string)($report['boot_id'] ?? '');
		if ($boot === '' || $boot === 'unknown') {
			return;
		}
		$last = self::last_reboot($node);
		if ($last === null || !$last['scheduled'] || !empty($last['came_back_at'])
				|| $last['boot_id_before'] === '' || $last['boot_id_before'] === 'unknown'
				|| hash_equals($last['boot_id_before'], $boot)) {
			return;
		}
		$job = $last['job'];
		$r = json_decode((string)$job->get('mjb_result'), true);
		$r = is_array($r) ? $r : [];
		$r['came_back_at'] = $read_at;
		$job->set('mjb_result', json_encode($r));
		$job->save();
	}

	private static function process_page_probe($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$d = ($text !== '') ? json_decode(trim($text), true) : null;
		if (!is_array($d) || !isset($d['page'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$int = function ($v) { return is_int($v) ? $v : null; };
		$warnings = [];
		foreach (array_slice((array)($d['warnings'] ?? []), 0, 50) as $w) {
			if (!is_array($w)) { continue; }
			$warnings[] = [
				'type' => in_array($w['type'] ?? '', ['warning', 'notice', 'deprecated', 'error', 'refused_write', 'other'], true) ? $w['type'] : 'other',
				'at'   => substr(preg_replace('#[^A-Za-z0-9._/:\-]#', '', (string)($w['at'] ?? '')), 0, 170),
			];
		}
		$assets = [];
		foreach (array_slice((array)($d['failed_assets'] ?? []), 0, 40) as $a) {
			if (!is_array($a)) { continue; }
			$path = (string)($a['path'] ?? '');
			if (!preg_match('#^/(theme|plugins)/[A-Za-z0-9_./\-]{1,200}$#', $path)) { continue; }
			$assets[] = ['path' => $path, 'status' => (int)($a['status'] ?? 0)];
		}
		$lm = is_array($d['landmarks'] ?? null) ? $d['landmarks'] : [];
		$result = [
			'read'           => true,
			'page'           => substr(preg_replace('#[^a-z0-9_/\-]#', '', (string)$d['page']), 0, 201),
			'viewer'         => in_array($d['viewer'] ?? '', ['anonymous', 'member', 'admin'], true) ? $d['viewer'] : 'unknown',
			'status'         => (int)($d['status'] ?? 0),
			'bytes'          => max(0, (int)($d['bytes'] ?? 0)),
			'render_ms'      => $int($d['render_ms'] ?? null),
			'statements'     => $int($d['statements'] ?? null),
			'peak_memory'    => $int($d['peak_memory'] ?? null),
			'warnings'       => $warnings,
			'failed_assets'  => $assets,
			'failed_assets_unnamed' => max(0, (int)($d['failed_assets_unnamed'] ?? 0)),
			'truncated'      => !empty($d['truncated']),
			'landmarks'      => ['header' => !empty($lm['header']), 'main' => !empty($lm['main']), 'footer' => !empty($lm['footer']),
			                     'forms' => max(0, (int)($lm['forms'] ?? 0))],
			'structure_hash' => preg_match('/^[a-f0-9]{64}$/', (string)($d['structure_hash'] ?? '')) ? $d['structure_hash'] : '',
			'reported'       => !empty($d['reported']),
			'cleanup'        => substr((string)($d['cleanup'] ?? ''), 0, 200),
			// Why the render never happened: the node's own sentence and an
			// exception's class name, never its message.
			'error'          => substr(preg_replace('#[^A-Za-z0-9 _.:\\\\-]#', '', (string)($d['error'] ?? '')), 0, 200),
		];
		$job->set('mjb_result', json_encode($result));
		$problems = [];
		if ($result['error'] !== '') {
			$problems[] = $result['error'];
		}
		if ($result['cleanup'] !== 'done') {
			$problems[] = 'the probe could not clean up after itself: ' . $result['cleanup'];
		}
		if ($problems && $job->get('mjb_status') === 'completed') {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message', implode('; ', $problems));
		}
		$job->save();
	}

	/** Directories reported from a disk_usage walk; the script caps at the same figure. */
	const DISK_USAGE_MAX_ENTRIES = 20;

	/** Machine directories kept from a disk_usage answer: the script's compiled list is twenty-five. */
	const DISK_USAGE_MAX_MACHINE = 40;

	/** The one file a data root's image may be reported as (disk_usage.sh DATA_ROOT_IMAGE). */
	const DISK_USAGE_IMAGE_PATH = '/srv/joinery.img';

	/**
	 * A disk_usage job's result: where the space went.
	 *
	 * Sizes only, and the shape enforces it — every entry is one path and one
	 * byte count, and nothing else the node sent is kept. Paths are reduced to
	 * the same safe set the script already reduced them to, so a directory
	 * named in a way that would break a page cannot.
	 */
	private static function process_disk_usage($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$decoded = ($text !== '') ? json_decode(trim($text), true) : null;
		if (!is_array($decoded) || !isset($decoded['tree'])) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}

		$fs = is_array($decoded['filesystem'] ?? null) ? $decoded['filesystem'] : [];
		$tree = is_array($decoded['tree'] ?? null) ? $decoded['tree'] : [];
		// The data root (disk_usage.sh 1.1): its own figures and tree, where
		// the host has one; null where it has none or the script predates it.
		$dr = is_array($decoded['data_root'] ?? null) ? $decoded['data_root'] : null;

		$job->set('mjb_result', json_encode([
			'read'         => true,
			'filesystem'   => self::disk_usage_filesystem($fs),
			'tree'         => self::disk_usage_tree($tree),
			'data_root'    => $dr === null ? null : [
				'filesystem' => self::disk_usage_filesystem(is_array($dr['filesystem'] ?? null) ? $dr['filesystem'] : []),
				'tree'       => self::disk_usage_tree(is_array($dr['tree'] ?? null) ? $dr['tree'] : []),
				'image'      => self::disk_usage_image($dr['image'] ?? null),
			],
			'machine'      => self::disk_usage_entries($decoded['machine'] ?? null, self::DISK_USAGE_MAX_MACHINE),
			// What /var/lib holds outside the folders the script names
			// (disk_usage.sh 1.4): a byte count, or null where it was not
			// measured or the script predates it.
			'var_lib_other_bytes' => self::host_report_count($decoded['var_lib_other_bytes'] ?? null),
			'generated_at' => self::host_report_count($decoded['generated_at'] ?? null),
		]));
		$job->save();
	}

	/** A disk_usage filesystem object: a path and three byte counts. */
	private static function disk_usage_filesystem(array $fs) {
		return [
			'path'        => self::disk_usage_path($fs['path'] ?? ''),
			'used_bytes'  => self::host_report_count($fs['used_bytes'] ?? null),
			'total_bytes' => self::host_report_count($fs['total_bytes'] ?? null),
			'avail_bytes' => self::host_report_count($fs['avail_bytes'] ?? null),
		];
	}

	/**
	 * A file-backed data root's image (disk_usage.sh 1.4): the space it holds
	 * on the main disk. Kept only for the one compiled path; null for "none",
	 * an older script, or any other path a node names.
	 */
	private static function disk_usage_image($v) {
		if (!is_array($v) || ($v['path'] ?? null) !== self::DISK_USAGE_IMAGE_PATH) { return null; }
		return ['path' => self::DISK_USAGE_IMAGE_PATH, 'allocated_bytes' => self::host_report_count($v['allocated_bytes'] ?? null)];
	}

	/** A disk_usage tree: its root, its total, whether the walk was partial, and its capped entries. */
	private static function disk_usage_tree(array $tree) {
		return [
			'path'        => self::disk_usage_path($tree['path'] ?? ''),
			'total_bytes' => self::host_report_count($tree['total_bytes'] ?? null),
			'partial'     => !empty($tree['partial']),
			'entries'     => self::disk_usage_entries($tree['entries'] ?? null),
		];
	}

	/** A path as the walker bounds it: safe characters, capped, never empty. */
	private static function disk_usage_path($v) {
		if (!is_string($v)) { return 'unknown'; }
		$p = substr(preg_replace('#[^A-Za-z0-9._/@:-]#', '', $v), 0, 200);
		return ($p !== '') ? $p : 'unknown';
	}

	/** A list of {path, bytes}, capped, with anything else in it dropped. */
	private static function disk_usage_entries($in, $max = self::DISK_USAGE_MAX_ENTRIES) {
		if (!is_array($in)) { return []; }
		$out = [];
		foreach (array_slice(array_values($in), 0, $max) as $e) {
			if (!is_array($e)) { continue; }
			$path = self::disk_usage_path($e['path'] ?? '');
			if ($path === 'unknown') { continue; }
			// "absent" is an answer — the directory is not there — and it is
			// the one non-numeric value a size may take.
			$bytes = (isset($e['bytes']) && $e['bytes'] === 'absent')
				? 'absent' : self::host_report_count($e['bytes'] ?? null);
			$out[] = ['path' => $path, 'bytes' => $bytes];
		}
		return $out;
	}

	/** Files reported from a largest_files walk; the script caps at the same figure. */
	const LARGEST_FILES_MAX = 25;

	/**
	 * A largest_files job's result: this site's biggest files. Each file is a
	 * root label (site or data), a path, a byte count and a day, and nothing
	 * else the node sent is kept; paths keep only the characters the script
	 * prints, so a file named to break a page cannot.
	 */
	private static function process_largest_files($job) {
		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$decoded = ($text !== '') ? json_decode(trim($text), true) : null;
		if (!is_array($decoded) || !is_array($decoded['files'] ?? null)) {
			$job->set('mjb_result', json_encode(['read' => false]));
			$job->save();
			return;
		}
		$job->set('mjb_result', json_encode(self::largest_files_result($decoded)));
		$job->save();
	}

	/** largest_files_result(), pure: the script's object in, the kept shape out. */
	public static function largest_files_result(array $decoded): array {
		$path = function ($v) {
			if (!is_string($v)) { return ''; }
			return substr(preg_replace('#[^A-Za-z0-9._/@:+=?*-]#', '', $v), 0, 200);
		};
		$roots = [];
		foreach (array_slice(is_array($decoded['roots'] ?? null) ? $decoded['roots'] : [], 0, 2) as $r) {
			$label = is_array($r) ? (string)($r['label'] ?? '') : '';
			if (in_array($label, ['site', 'data'], true)) {
				$roots[] = ['label' => $label, 'path' => $path($r['path'] ?? '')];
			}
		}
		$files = [];
		foreach (array_slice(array_values($decoded['files']), 0, self::LARGEST_FILES_MAX) as $f) {
			if (!is_array($f)) { continue; }
			$root = (string)($f['root'] ?? '');
			$p = $path($f['path'] ?? '');
			$bytes = self::host_report_count($f['bytes'] ?? null);
			if (!in_array($root, ['site', 'data'], true) || $p === '' || !is_int($bytes)) { continue; }
			$day = (string)($f['modified'] ?? '');
			$files[] = ['root' => $root, 'path' => $p, 'bytes' => $bytes,
				'modified' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : ''];
		}
		return [
			'read'           => true,
			'roots'          => $roots,
			'files'          => $files,
			'files_total'    => self::host_report_count($decoded['files_total'] ?? null),
			'files_over_min' => self::host_report_count($decoded['files_over_min'] ?? null),
			'bytes_total'    => self::host_report_count($decoded['bytes_total'] ?? null),
			'min_bytes'      => self::host_report_count($decoded['min_bytes'] ?? null),
			'partial'        => !empty($decoded['partial']),
			'generated_at'   => self::host_report_count($decoded['generated_at'] ?? null),
		];
	}

	/**
	 * What host_report.sh looks for that an older version of the platform put
	 * on a machine, by its name there: the words the node page shows, then
	 * what removes it and when. A name not on this list is not kept.
	 */
	const INSTALLED_LEFTOVERS = array(
		'sandbox_host_units'             => array('sandboxed-plugin runner service', 'a deploy removes it'),
		'sandbox_host_keepalives'        => array('sandboxed-plugin runner keepalive', 'a deploy removes it'),
		'sandbox_host_supervisors'       => array('sandboxed-plugin runner supervisor script', 'a deploy removes it'),
		'sandbox_host_logs'              => array('sandboxed-plugin runner log', 'a deploy removes it'),
		'sandbox_host_binary'            => array('sandboxed-plugin runner program', 'a deploy removes it once no site has its service'),
		'sandbox_host_user'              => array('sandboxed-plugin runner user', 'a deploy removes it once no site has its service'),
		'agent_run_switch'               => array('the agent\'s old run switch', 'the next agent install removes it'),
		'opendkim_key_folder'            => array('opendkim\'s key folder', 'the mail setup removes it once the spam scanner holds every key in it, so one still here holds a key the scanner does not'),
		'spam_scanner_redis_config'      => array('spam scanner learning config (redis)', 'the mail setup removes it'),
		'spam_scanner_controller_config' => array('spam scanner learning config (controller)', 'the mail setup removes it'),
		'data_root_old_copies'           => array('copies from before a data root move', 'still the fallback: kept until the data root passes check after a reboot'),
		'imagemagick_packages'           => array('ImageMagick or GraphicsMagick package', 'the PHP extension is removed at install and by the host converger, unless that would take other packages with it; its libraries leave with the machine\'s unused-package cleanup; any other is the operator\'s to remove'),
	);


	/**
	 * What an older version left on the machine, from a host report: null
	 * from a node whose script does not say, 'unknown' for any other shape,
	 * else a number from 0 to 999, or 'unknown', for each name on
	 * INSTALLED_LEFTOVERS the node answered about, in this list's order.
	 */
	public static function host_report_installed_leftovers($in) {
		if ($in === null) {
			return null;
		}
		if (!is_array($in)) {
			return 'unknown';
		}
		$out = array();
		foreach (self::INSTALLED_LEFTOVERS as $name => $label) {
			if (array_key_exists($name, $in)) {
				$n = $in[$name];
				$out[$name] = (is_int($n) && $n >= 0 && $n <= 999) ? $n : 'unknown';
			}
		}
		return $out;
	}

	/** The mail plugin's root helpers, as host_report.sh names them. */
	const MAIL_HELPERS = array('joinery-mail-listener', 'joinery-dkim-remove', 'joinery-dkim-add');

	/**
	 * The mail plugin's root helpers and sudoers files from a host report:
	 * 'none' where the machine has neither, null from a node whose script does
	 * not say, 'unknown' for any other shape. Else each helper by its compiled
	 * name (present, root_only, and a version that is N.N, 'none' for one
	 * that is not there, or 'unreadable': the node opens only a helper that is
	 * root's alone) and whether each of the two sudoers files is there.
	 */
	public static function host_report_mail_helpers($in) {
		if ($in === null || $in === 'none') {
			return $in;
		}
		if (!is_array($in) || !is_array($in['helpers'] ?? null)) {
			return 'unknown';
		}
		$by_name = array();
		foreach ($in['helpers'] as $h) {
			if (is_array($h) && in_array($h['name'] ?? null, self::MAIL_HELPERS, true)) {
				$v = $h['version'] ?? null;
				$present = ($h['present'] ?? null) === true;
				$by_name[$h['name']] = array(
					'name'      => $h['name'],
					'present'   => $present,
					'root_only' => ($h['root_only'] ?? null) === true,
					// none is for a helper that is not there, and nothing else.
					'version'   => is_string($v) && preg_match('/^[0-9]{1,4}\.[0-9]{1,4}$/', $v) ? $v : ($v === 'none' && !$present ? 'none' : 'unreadable'),
				);
			}
		}
		$helpers = array();
		foreach (self::MAIL_HELPERS as $name) {
			if (isset($by_name[$name])) {
				$helpers[] = $by_name[$name];
			}
		}
		return array('helpers' => $helpers, 'sudoers' => array(
			'relay'    => ($in['sudoers']['relay'] ?? null) === true,
			'dkim_add' => ($in['sudoers']['dkim_add'] ?? null) === true,
		));
	}

	/**
	 * The machine's own public addresses from a host report: v4 and v6, each a
	 * list of at most 8 addresses that are public and of that family, written
	 * the one way inet_ntop writes them. 'unknown' when the node could not
	 * say; null from a node whose script does not carry them.
	 */
	public static function host_report_addresses($in) {
		if ($in === null) {
			return null;
		}
		if (!is_array($in)) {
			return 'unknown';
		}
		$out = array('v4' => array(), 'v6' => array());
		foreach (array('v4' => 4, 'v6' => 6) as $key => $family) {
			foreach (is_array($in[$key] ?? null) ? $in[$key] : array() as $a) {
				$bin = is_string($a) ? IpAddress::binary(trim($a)) : null;
				if ($bin === null || strlen($bin) !== ($family === 4 ? 4 : 16) || !IpAddress::isPublic(inet_ntop($bin))) {
					continue;
				}
				$a = inet_ntop($bin);
				if (!in_array($a, $out[$key], true) && count($out[$key]) < 8) {
					$out[$key][] = $a;
				}
			}
		}
		return $out;
	}

	private static function process_host_report($job) {
		$output = $job->get('mjb_output') ?: '';
		$data = self::extract_api_envelope_data($output);
		$text = (is_array($data) && isset($data['output'])) ? (string)$data['output'] : '';
		$decoded = ($text !== '') ? json_decode(trim($text), true) : null;

		if (!is_array($decoded) || !isset($decoded['generated_at'])) {
			$job->set('mjb_result', json_encode(['measured' => false]));
			$job->save();
			return;
		}

		$report = self::sanitise_host_report($decoded);
		$read_at = gmdate('Y-m-d H:i:s');

		$node_id = $job->get('mjb_mgn_managed_node_id');
		if ($node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				// Rates need the report this one replaces, so they are worked out here.
				$previous = json_decode((string)$node->get('mgn_last_host_report'), true);
				$report = self::host_report_container_rates($previous, $report);
				// As are the times a service was first seen on replaced code.
				$report = self::host_report_restart_first_seen($previous, $report, time());
				$node->set('mgn_last_host_report', json_encode($report));
				$node->set('mgn_last_host_report_time', $read_at);
				// The node's own addresses follow its report (the edge probe
				// times them). A report naming none changes nothing.
				if (is_array($report['addresses'] ?? null)) {
					$node->record_reported_addresses(array_merge($report['addresses']['v4'], $report['addresses']['v6']));
				}
				$node->save();
				// An encrypted data root: which unlock identity is this node's,
				// and its enrolment here when this plane holds its key.
				if (is_array($report['data_root_encryption'] ?? null)) {
					DataRootEscrowSync::from_host_report($node, $report['data_root_encryption']);
				} elseif (($report['data_root_encryption'] ?? null) === 'none') {
					DataRootEscrowSync::from_plain_report($node, $report['disk_pool'] ?? null);
				}
				// A reboot this plane asked for, seen to have happened: the boot
				// id is not the one the reboot_machine job recorded.
				self::reboot_seen($node, $report, $read_at);
				// A machine not yet named its host record's own agent is named
				// now, from this plane's own records (B26): the host card,
				// holds, the fleet page and its replacement step all go through
				// that link.
				ManagedHost::link_host_node($node);
				// Each site row's held state follows what its host says.
				if (is_array($report['containers'] ?? null)) {
					$held = [];
					foreach ($report['containers'] as $c) {
						$held[$c['name']] = !empty($c['held']);
					}
					ManagedNode::fold_container_holds($node, $held);
				}
			} catch (Exception $e) {
				// The node record is gone or unreadable; the job result below
				// still records what the node said.
			}
		}

		$job->set('mjb_result', json_encode(array_merge(['measured' => true, 'read_at' => $read_at], $report)));
		$job->save();
	}

	/** The unit states host_report.sh may report; anything else is unknown. */
	const HOST_REPORT_UNIT_STATES = ['active', 'inactive', 'failed', 'absent', 'unknown'];
	/** The units host_report.sh always names, in the order the card shows them. */
	const HOST_REPORT_EXPECTED_UNITS = ['fail2ban', 'apache2', 'php-fpm', 'cron', 'postgresql'];
	/** Caps mirroring the script's own (MAX_LIST, MAX_NAME): the plane's copy of the bound. */
	const HOST_REPORT_MAX_LIST = 20;
	const HOST_REPORT_MAX_NAME = 64;
	/** Site containers, and the sites in outbound_limits (the script's MAX_SITES). */
	const HOST_REPORT_MAX_SITES = 100;

	/**
	 * Rebuild a host report from what the node sent, keeping only what the
	 * plane knows and bounding all of it. Pure; the fold test drives it.
	 *
	 * The shape it returns is the shape the Host card renders and the only
	 * shape mgn_last_host_report ever holds: every key present, lists capped at
	 * HOST_REPORT_MAX_LIST (sites at HOST_REPORT_MAX_SITES), names reduced to [A-Za-z0-9._@:-] and capped at
	 * HOST_REPORT_MAX_NAME, numbers non-negative integers, and the string
	 * unknown wherever the node said nothing usable. A hostile node can lie
	 * about its host; it cannot put anything but these keys and these kinds of
	 * value on the plane.
	 */
	public static function sanitise_host_report($in) {
		$in = is_array($in) ? $in : [];

		$units = 'unknown';
		if (isset($in['failed_units']) && is_array($in['failed_units'])) {
			$units = [];
			foreach (array_slice(array_values($in['failed_units']), 0, self::HOST_REPORT_MAX_LIST) as $u) {
				$name = self::host_report_name($u);
				if ($name !== '') { $units[] = $name; }
			}
		}

		$expected = [];
		foreach (self::HOST_REPORT_EXPECTED_UNITS as $unit) {
			$state = (isset($in['expected_units']) && is_array($in['expected_units']) && isset($in['expected_units'][$unit]))
				? $in['expected_units'][$unit] : 'unknown';
			$expected[$unit] = (is_string($state) && in_array($state, self::HOST_REPORT_UNIT_STATES, true)) ? $state : 'unknown';
		}

		$jails = 'unknown';
		if (isset($in['fail2ban_jails']) && is_array($in['fail2ban_jails'])) {
			$jails = [];
			foreach (array_slice(array_values($in['fail2ban_jails']), 0, self::HOST_REPORT_MAX_LIST) as $j) {
				if (!is_array($j)) { continue; }
				$name = self::host_report_name($j['name'] ?? '');
				if ($name === '') { continue; }
				$jails[] = ['name' => $name, 'banned' => self::host_report_count($j['banned'] ?? null)];
			}
		}

		$sshd = ['password_authentication' => 'unknown', 'permit_root_login' => 'unknown'];
		if (isset($in['sshd']) && is_array($in['sshd'])) {
			foreach (array_keys($sshd) as $k) {
				$v = isset($in['sshd'][$k]) && is_string($in['sshd'][$k]) ? preg_replace('/[^a-z-]/', '', strtolower($in['sshd'][$k])) : '';
				$sshd[$k] = ($v !== '') ? substr($v, 0, 32) : 'unknown';
			}
			// The effective settings a lockout turns on (host_report.sh 1.5).
			// Absent from an older node's report: kept absent, which the card
			// reads as "not reported" (rule 11), never as a value.
			foreach (['pubkey_authentication', 'kbd_interactive_authentication'] as $k) {
				if (array_key_exists($k, $in['sshd'])) {
					$v = is_string($in['sshd'][$k]) ? preg_replace('/[^a-z-]/', '', strtolower($in['sshd'][$k])) : '';
					$sshd[$k] = ($v !== '') ? substr($v, 0, 32) : 'unknown';
				}
			}
			if (array_key_exists('max_auth_tries', $in['sshd'])) {
				$sshd['max_auth_tries'] = self::host_report_count($in['sshd']['max_auth_tries']);
			}
			foreach (['ports', 'allow_users', 'allow_groups'] as $k) {
				if (array_key_exists($k, $in['sshd'])) {
					$sshd[$k] = self::host_report_names($in['sshd'][$k]);
				}
			}
			// Who sshd refuses (host_report.sh 1.65). A value that is exactly
			// * means every account, and is kept as it is; any other is a name.
			if (array_key_exists('deny_users', $in['sshd'])) {
				$deny = $in['sshd']['deny_users'];
				if (is_array($deny)) {
					$every = in_array('*', $deny, true);
					$deny = self::host_report_names(array_values(array_filter($deny, function ($n) { return $n !== '*'; })));
					if ($every) { array_unshift($deny, '*'); }
				} else {
					$deny = 'unknown';
				}
				$sshd['deny_users'] = $deny;
			}
		}

		$disk = self::host_report_gauge($in['disk'] ?? null);
		$path = (isset($in['disk']['path']) && is_string($in['disk']['path']))
			? substr(preg_replace('#[^A-Za-z0-9._/-]#', '', $in['disk']['path']), 0, 200) : '';
		// avail is NOT total minus used: a filesystem holds blocks back for
		// root, and the subtraction overstates what a writer can use by exactly
		// the amount that matters when a disk is filling. The node reports the
		// real figure; a node too old to report it says unknown, which reads
		// differently from zero.
		$disk = ['path' => ($path !== '' ? $path : 'unknown')] + $disk + [
			'avail_bytes'     => self::host_report_count($in['disk']['avail_bytes'] ?? null),
			'inodes_used_pct' => self::host_report_percent($in['disk']['inodes_used_pct'] ?? null),
		];

		$reboot = $in['reboot_required'] ?? null;
		$reboot = is_bool($reboot) ? $reboot : 'unknown';

		return [
			'failed_units'                 => $units,
			'expected_units'               => $expected,
			'fail2ban_jails'               => $jails,
			'ssh_auth_failures_24h'        => self::host_report_count($in['ssh_auth_failures_24h'] ?? null),
			'kernel_events_24h'            => self::host_report_kernel_events($in['kernel_events_24h'] ?? null),
			'kernel_event_times_24h'       => self::host_report_kernel_event_times($in['kernel_event_times_24h'] ?? null),
			// The connection table now (host_report 1.47); null from an older node.
			'conntrack'                    => array_key_exists('conntrack', $in) ? self::host_report_conntrack($in['conntrack']) : null,
			'sshd'                         => $sshd,
			// Root's authorized keys, public halves and fingerprints (host_report 1.16); null from an older node.
			'root_ssh'                     => array_key_exists('root_ssh', $in) ? self::host_report_root_ssh($in['root_ssh']) : null,
			'disk'                         => $disk,
			// The host's data root, /srv/joinery on a filesystem of its own
			// (host_report 1.17; a Docker host's disk pool): the root disk
			// never shows it filling.
			'disk_pool'                    => array_key_exists('disk_pool', $in) ? self::host_report_disk_pool($in['disk_pool']) : null,
			'data_root_encryption'         => array_key_exists('data_root_encryption', $in) ? self::host_report_data_root_encryption($in['data_root_encryption']) : null,
			// The data root script's version beside the release's, and each service it orders
			// after the data root (host_report 1.23); null from an older node.
			'data_root_script'             => array_key_exists('data_root_script', $in) ? self::host_report_data_root_script($in['data_root_script']) : null,
			// A data root stopped by hand (host_report 1.28): null while it is not.
			'data_root_stopped'            => self::host_report_data_root_stopped($in['data_root_stopped'] ?? null),
			'memory'                       => self::host_report_gauge($in['memory'] ?? null),
			'swap'                         => self::host_report_gauge($in['swap'] ?? null),
			// Processors, for reading the load average against (host_report 1.6).
			'cpus'                         => self::host_report_count($in['cpus'] ?? null),
			// PHP's worker ceiling and where it came from (host_report 1.39); null from an older node or a
			// machine whose Apache hands PHP to no PHP-FPM.
			'php_workers'                  => self::host_report_php_workers($in['php_workers'] ?? null),
			'reboot_required'              => $reboot,
			// When it was first asked for; a time only while one is pending.
			'reboot_required_since'        => ($reboot === true) ? self::host_report_count($in['reboot_required_since'] ?? null) : null,
			// The kernel's boot id (host_report 1.23): a new one is a reboot that happened.
			'boot_id'                      => array_key_exists('boot_id', $in) ? self::boot_id($in['boot_id']) : null,
			// When the machine booted and how the run before it ended (host_report 1.60); null from an older script.
			'last_boot'                    => self::host_report_last_boot($in['last_boot'] ?? null),
			// The name the machine runs under (host_report 1.46): letters, digits, dots and hyphens, or unknown;
			// null from an older node.
			'hostname'                     => array_key_exists('hostname', $in) ? self::host_report_hostname($in['hostname']) : null,
			'addresses'                    => self::host_report_addresses($in['addresses'] ?? null),
			'mail_helpers'                 => self::host_report_mail_helpers($in['mail_helpers'] ?? null),
			'installed_leftovers'          => self::host_report_installed_leftovers($in['installed_leftovers'] ?? null),
			// The host report script's own version (host_report 1.51): a version number or unknown; null from an older node.
			'script_version'               => array_key_exists('script_version', $in)
				? ((is_string($in['script_version']) && preg_match('/^[0-9]{1,4}\.[0-9]{1,4}$/', $in['script_version'])) ? $in['script_version'] : 'unknown') : null,
			'unattended_upgrades_last_run' => self::host_report_count($in['unattended_upgrades_last_run'] ?? null),
			'os'                           => self::host_report_os($in['os'] ?? null),
			'answers'                      => array_key_exists('answers', $in) ? self::host_report_answers($in['answers']) : null,
			'served_certificates'          => array_key_exists('served_certificates', $in) ? self::host_report_certificates($in['served_certificates']) : null,
			// What the machine refuses its sites (host_report 1.21): name => value, none, or unknown.
			'host_restrictions'            => array_key_exists('host_restrictions', $in) ? self::host_report_restrictions($in['host_restrictions']) : null,
			// Which engine the machine's sites run on (host_report 1.26); null from an older node.
			'site_engine'                  => array_key_exists('site_engine', $in)
				? (in_array($in['site_engine'], array('podman', 'docker', 'none'), true) ? $in['site_engine'] : 'unknown') : null,
			// The pinned kernel and network settings against the running kernel (host_report 1.29); null from an older node.
			// A stored report from an older node holds null here, kept null when it is read back (reviewer2 R5).
			'hardening'                    => (array_key_exists('hardening', $in) && $in['hardening'] !== null) ? self::host_report_hardening($in['hardening']) : null,
			// The modules the machine's kernel never loads, against the machine (host_report 1.66); null from an older node.
			'never_load'                   => (array_key_exists('never_load', $in) && $in['never_load'] !== null) ? self::host_report_never_load($in['never_load']) : null,
			// One run through the parser jail where it is installed (host_report 1.54); null from an older node.
			'parser_jail'                  => (array_key_exists('parser_jail', $in) && $in['parser_jail'] !== null) ? self::host_report_parser_jail($in['parser_jail']) : null,
			// Whether the PHP service runs inside its fence (host_report 1.67); null from an older node.
			'php_sandbox'                  => (array_key_exists('php_sandbox', $in) && $in['php_sandbox'] !== null) ? self::host_report_php_sandbox($in['php_sandbox']) : null,
			'postgresql_sandbox'           => (array_key_exists('postgresql_sandbox', $in) && $in['postgresql_sandbox'] !== null) ? self::host_report_postgresql_sandbox($in['postgresql_sandbox']) : null,
			'containers'                   => array_key_exists('containers', $in) ? self::host_report_containers($in['containers']) : null,
			// The sites in /var/www/html on the machine (host_report 1.32); null from an older node.
			'sites'                        => array_key_exists('sites', $in) ? self::host_report_names($in['sites']) : null,
			// The filter its sites are made under, by its sha256, and the capabilities a site adds (host_report 1.33).
			'site_security'                => array_key_exists('site_security', $in) ? self::host_report_site_security($in['site_security']) : null,
			// The nightly replacement of the host's site containers (host_report 1.31); null from an older node.
			'site_refresh'                 => (array_key_exists('site_refresh', $in) && $in['site_refresh'] !== null) ? self::host_report_site_refresh($in['site_refresh']) : null,
			// The security fixes the machine waits for, from its hourly check, and what still runs code an
			// upgrade replaced (host_report 1.37); null from an older node.
			'security_pending'             => (array_key_exists('security_pending', $in) && $in['security_pending'] !== null) ? self::host_report_security_pending($in['security_pending']) : null,
			// Our own builds of Ubuntu packages the machine takes ahead of Ubuntu (host_report 1.42); null from an older node.
			'package_fixes'                => (array_key_exists('package_fixes', $in) && $in['package_fixes'] !== null) ? self::host_report_package_fixes($in['package_fixes']) : null,
			'services_needing_restart'     => (array_key_exists('services_needing_restart', $in) && $in['services_needing_restart'] !== null) ? self::host_report_services_needing_restart($in['services_needing_restart']) : null,
			// The machine's outbound connection limits (host_report 1.11).
			'outbound_limits'              => array_key_exists('outbound_limits', $in) ? self::host_report_outbound_limits($in['outbound_limits']) : null,
			// The mail apps gateway (host_report 1.20): none where it is not installed.
			'mail_gateway'                 => array_key_exists('mail_gateway', $in) ? self::host_report_mail_gateway($in['mail_gateway']) : null,
			'generated_at'                 => self::host_report_count($in['generated_at'] ?? null),
		];
	}

	/**
	 * Root's SSH keys as the plane keeps them: at most HOST_REPORT_MAX_LIST, each with a SHA256
	 * fingerprint, and the key itself only when it is a bare, well-formed public key (carry true).
	 * A hostile node can name keys; the install step re-checks every line before using it.
	 */
	private static function host_report_root_ssh($v) {
		if (!is_array($v) || !isset($v['keys']) || !is_array($v['keys'])) { return 'unknown'; }
		$types = 'ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com';
		$keys = [];
		foreach (array_slice(array_values($v['keys']), 0, self::HOST_REPORT_MAX_LIST) as $k) {
			if (!is_array($k)) { continue; }
			$fp = (isset($k['fingerprint']) && is_string($k['fingerprint']) && preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/', $k['fingerprint']))
				? $k['fingerprint'] : 'unknown';
			$type = is_string($k['type'] ?? null) ? $k['type'] : '';
			$key = is_string($k['key'] ?? null) ? $k['key'] : '';
			$carry = ($k['carry'] ?? false) === true && $fp !== 'unknown' && strlen($key) <= 2048
				&& preg_match('/^(?:' . $types . ')$/', $type) && preg_match('/^[A-Za-z0-9+\/=]+$/', $key);
			$keys[] = [
				'fingerprint' => $fp,
				'carry'       => (bool)$carry,
				'type'        => $carry ? $type : '',
				'key'         => $carry ? $key : '',
				'comment'     => $carry ? self::host_report_name($k['comment'] ?? '') : '',
			];
		}
		return ['keys' => $keys];
	}

	/** The filter a host's sites are made under (sha256, none or unknown) and the capabilities a site adds. */
	private static function host_report_site_security($v) {
		if (!is_array($v)) { return 'unknown'; }
		$filter = (string)($v['filter'] ?? '');
		$caps = [];
		foreach (array_slice(is_array($v['caps'] ?? null) ? array_values($v['caps']) : [], 0, 64) as $cap) {
			if (is_string($cap) && preg_match('/^[A-Z_]{2,40}$/', $cap)) { $caps[] = $cap; }
		}
		return ['filter' => (preg_match('/^[0-9a-f]{64}$/', $filter) || $filter === 'none') ? $filter : 'unknown', 'caps' => $caps];
	}

	/** A list of names, capped and sanitised, or the string unknown. */
	private static function host_report_names($v) {
		if (!is_array($v)) { return 'unknown'; }
		$out = [];
		foreach (array_slice(array_values($v), 0, self::HOST_REPORT_MAX_LIST) as $n) {
			$name = self::host_report_name($n);
			if ($name !== '') { $out[] = $name; }
		}
		return $out;
	}

	/** The three services' answers: yes, no, quiet or unknown each. */
	private static function host_report_answers($v) {
		$out = [];
		foreach (['apache2', 'php-fpm', 'postgresql'] as $k) {
			$a = (is_array($v) && isset($v[$k]) && is_string($v[$k])) ? $v[$k] : '';
			// quiet: the site's pages are the quiet state's own (host_report 1.6).
			$out[$k] = in_array($a, ['yes', 'no', 'unknown', 'quiet'], true) ? $a : 'unknown';
		}
		return $out;
	}

	/** Served certificates: [{domain, days_left}], or unknown. */
	private static function host_report_certificates($v) {
		if (!is_array($v)) { return 'unknown'; }
		$out = [];
		foreach (array_slice(array_values($v), 0, 10) as $c) {
			if (!is_array($c)) { continue; }
			$domain = self::host_report_name($c['domain'] ?? '');
			if ($domain === '' || !is_int($c['days_left'] ?? null)) { continue; }
			$out[] = ['domain' => $domain, 'days_left' => max(-100000, min(100000, $c['days_left'])),
				'primary' => ($c['primary'] ?? false) === true, 'self_signed' => ($c['self_signed'] ?? false) === true];
		}
		return $out;
	}

	/**
	 * The mail apps gateway: {version, state, restarts, up_seconds, connections,
	 * sites: [{site, name, imap, submission, days_left}]}, none where it is not
	 * installed, or unknown. imap and submission are ok or no_answer: whether a
	 * TLS connection under the site's mail name reached a greeting.
	 */
	private static function host_report_mail_gateway($v) {
		if ($v === 'none') { return 'none'; }
		if (!is_array($v)) { return 'unknown'; }
		$answer = function ($a) {
			return in_array($a, ['ok', 'no_answer'], true) ? $a : 'unknown';
		};
		$sites = [];
		foreach (array_slice(array_values(is_array($v['sites'] ?? null) ? $v['sites'] : []), 0, self::HOST_REPORT_MAX_SITES) as $s) {
			if (!is_array($s)) { continue; }
			$site = self::host_report_name($s['site'] ?? '');
			if ($site === '') { continue; }
			$days = $s['days_left'] ?? null;
			$sites[] = [
				'site'       => $site,
				'name'       => self::host_report_name($s['name'] ?? ''),
				'imap'       => $answer($s['imap'] ?? null),
				'submission' => $answer($s['submission'] ?? null),
				'days_left'  => is_int($days) ? max(-100000, min(100000, $days)) : 'unknown',
			];
		}
		$state = $v['state'] ?? null;
		return [
			'version'     => self::host_report_name($v['version'] ?? '') ?: 'unknown',
			'state'       => in_array($state, self::HOST_REPORT_UNIT_STATES, true) ? $state : 'unknown',
			'restarts'    => self::host_report_count($v['restarts'] ?? null),
			'up_seconds'  => self::host_report_count($v['up_seconds'] ?? null),
			'connections' => self::host_report_count($v['connections'] ?? null),
			'sites'       => $sites,
		];
	}

	/** Site containers: [{name, state, health, answers}], or none, or unknown. */
	private static function host_report_containers($v) {
		if ($v === 'none') { return 'none'; }
		if (!is_array($v)) { return 'unknown'; }
		$out = [];
		foreach (array_slice(array_values($v), 0, self::HOST_REPORT_MAX_SITES) as $c) {
			if (!is_array($c)) { continue; }
			$name = self::host_report_name($c['name'] ?? '');
			if ($name === '') { continue; }
			// quiet: the site's pages are the quiet state's own (host_report 1.27).
			$answers = (isset($c['answers']) && in_array($c['answers'], ['yes', 'no', 'unknown', 'quiet'], true)) ? $c['answers'] : 'unknown';
			$entry = [
				'name'    => $name,
				'state'   => self::unit_journal_word($c['state'] ?? ''),
				'health'  => self::unit_journal_word($c['health'] ?? ''),
				'answers' => $answers,
			];
			// Held stopped by hold_container (host_report 1.10): a switch-over's
			// old container, stopped on purpose until it is removed.
			if (($c['held'] ?? false) === true) {
				$entry['held'] = true;
			}
			// Being replaced by recreate_site (host_report 1.31): down on
			// purpose until its new container answers.
			if (($c['replacing'] ?? false) === true) {
				$entry['replacing'] = true;
			}
			// The site's own figures (host_report 1.7). Absent from an older
			// node's report: kept absent, which the card reads as "not
			// reported", never as a value.
			if (array_key_exists('memory', $c)) {
				$m   = is_array($c['memory']) ? $c['memory'] : [];
				$cpu = (isset($c['cpu']) && is_array($c['cpu'])) ? $c['cpu'] : [];
				$pid = (isset($c['pids']) && is_array($c['pids'])) ? $c['pids'] : [];
				$entry += [
					'started_at'   => self::host_report_count($c['started_at'] ?? null),
					'memory'       => [
						'used_bytes'  => self::host_report_count($m['used_bytes'] ?? null),
						'peak_bytes'  => self::host_report_count($m['peak_bytes'] ?? null),
						'limit_bytes' => self::host_report_limit($m['limit_bytes'] ?? null),
						'oom_kills'   => self::host_report_count($m['oom_kills'] ?? null),
					],
					'cpu'          => [
						'usage_usec'       => self::host_report_count($cpu['usage_usec'] ?? null),
						'limit_millicores' => self::host_report_limit($cpu['limit_millicores'] ?? null),
					],
					'pids'         => [
						'current' => self::host_report_count($pid['current'] ?? null),
						'limit'   => self::host_report_limit($pid['limit'] ?? null),
					],
					'net_tx_bytes' => self::host_report_count($c['net_tx_bytes'] ?? null),
					'disk_bytes'   => self::host_report_count($c['disk_bytes'] ?? null),
				];
				// Packets its outbound limits dropped since they began, or none
				// where it is not limited (host_report 1.11). Absent from an
				// older node's report: kept absent.
				if (array_key_exists('outbound_dropped', $c)) {
					$entry['outbound_dropped'] = self::host_report_limit($c['outbound_dropped']);
				}
				// The plane's own figure (host_report_container_rates), kept
				// when a stored report is read back: three counts or nothing.
				$since = (isset($c['since_last']) && is_array($c['since_last'])) ? $c['since_last'] : [];
				$since = [
					'seconds'        => self::host_report_count($since['seconds'] ?? null),
					'cpu_millicores' => self::host_report_count($since['cpu_millicores'] ?? null),
					'net_tx_bytes'   => self::host_report_count($since['net_tx_bytes'] ?? null),
				];
				if (count(array_filter($since, 'is_int')) === 3) {
					$dropped = $c['since_last']['outbound_dropped'] ?? null;
					if (is_int($dropped) && $dropped >= 0) { $since['outbound_dropped'] = $dropped; }
					$entry['since_last'] = $since;
				}
			}
			// Whether the site's code is what was shipped (host_report 1.21, on a
			// host that refuses unsigned code). Absent from an older node's report:
			// kept absent.
			if (array_key_exists('code_check', $c)) {
				$entry['code_check'] = self::host_report_code_check($c['code_check']);
			}
			$out[] = $entry;
		}
		return $out;
	}

	/** The kinds of package a code check names, and the verdicts it can give (PackageSignature). */
	const HOST_REPORT_CODE_KINDS = ['core', 'plugin', 'theme', 'check'];
	const HOST_REPORT_CODE_VERDICTS = ['unsigned', 'unknown_key', 'no_keys', 'tampered', 'extra_file',
		'missing_file', 'unreadable', 'unlogged', 'unauthorized_keys', 'wrong_release'];

	/**
	 * The release keys a status check says the site and the agent trust (agent 1.81.0,
	 * specs/release_key_rotation.md R6): {site, agent}, each null or {recorded: bool,
	 * release: [name], statement: [name], authority: null | {release: [name], statement:
	 * [name]}, set_by: version | null}, each name the first 12 hex characters of the key's
	 * sha256 (PackageSignature::keyId()). recorded false is a set from the compiled-in keys
	 * or the site's key files, before any release recorded one: its authority is the whole set.
	 * null where the check carries nothing of the shape.
	 */
	public static function status_release_trust($v) {
		if (!is_array($v)) { return null; }
		return ['site' => self::reported_trust($v['site'] ?? null), 'agent' => self::reported_trust($v['agent'] ?? null)];
	}

	/**
	 * check_status's recovery_key, kept only in its own shape: root's record of
	 * the site's recovery key (fingerprint, how and when it was recorded, a
	 * declined change) and the site's proven key, by fingerprint, with whether
	 * they agree. Null for anything else.
	 */
	public static function status_recovery_key($v) {
		if (!is_array($v)) { return null; }
		$fpr = function ($x) { return (is_string($x) && preg_match('/^[0-9a-f]{64}$/', $x)) ? $x : null; };
		$time = function ($x) { return (is_string($x) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $x)) ? $x : null; };
		$how = in_array($v['how'] ?? null, array('first seen', 'confirmed on the site with the previous key',
			'accepted as root at this machine'), true) ? $v['how'] : null;
		return array(
			'recorded'             => ($v['recorded'] ?? null) === true,
			// 'error' as the agent sends it, 'unusable' as it is stored: a stored one is read through here too.
			'unusable'             => isset($v['error']) || ($v['unusable'] ?? null) === true,
			'fingerprint'          => $fpr($v['fingerprint'] ?? null),
			'how'                  => $how,
			'pinned_time'          => $time($v['pinned_time'] ?? null),
			'declined_fingerprint' => $fpr($v['declined_fingerprint'] ?? null),
			'declined_time'        => $time($v['declined_time'] ?? null),
			'site_fingerprint'     => $fpr($v['site_fingerprint'] ?? null),
			'matches'              => is_bool($v['matches'] ?? null) ? $v['matches'] : null,
		);
	}

	/** One side of status_release_trust(). */
	public static function reported_trust($v) {
		if (!is_array($v)) { return null; }
		$names = function ($list) {
			$out = [];
			foreach (array_slice(is_array($list) ? array_values($list) : [], 0, self::HOST_REPORT_MAX_LIST) as $n) {
				if (is_string($n) && preg_match('/^[0-9a-f]{12}$/', $n) && !in_array($n, $out, true)) { $out[] = $n; }
			}
			sort($out);
			return $out;
		};
		$authority = null;
		if (($v['recorded'] ?? null) === true && is_array($v['authority'] ?? null)) {
			$authority = ['release' => $names($v['authority']['release'] ?? null), 'statement' => $names($v['authority']['statement'] ?? null)];
		}
		$set_by = (is_string($v['set_by'] ?? null) && preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/', $v['set_by'])) ? $v['set_by'] : null;
		return [
			'recorded'  => ($v['recorded'] ?? null) === true,
			'release'   => $names($v['release'] ?? null),
			'statement' => $names($v['statement'] ?? null),
			'authority' => $authority,
			'set_by'    => $set_by,
		];
	}

	/**
	 * A site's code check (site_housekeeping.sh's config/code_check, specs/host_restrictions.md D8):
	 * {state ok|failed, at, failures: [{kind, name, verdict, file}]}, or none, or unknown. A failed
	 * check whose failures cannot be read keeps state failed: it is never read as ok. A site that
	 * lists fewer failures than it has (the report shares MAX_LIST among its sites) also carries
	 * omitted, how many it left out, and wrong_release_only, whether all of them are a release
	 * mismatch.
	 */
	private static function host_report_code_check($v) {
		if ($v === 'none') { return 'none'; }
		if (!is_array($v) || !in_array($v['state'] ?? null, ['ok', 'failed'], true)) { return 'unknown'; }
		$at = (is_string($v['at'] ?? null) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/', $v['at']))
			? $v['at'] : 'unknown';
		$failures = [];
		foreach (array_slice(array_values(is_array($v['failures'] ?? null) ? $v['failures'] : []), 0, self::HOST_REPORT_MAX_LIST) as $f) {
			if (!is_array($f)) { continue; }
			$kind = $f['kind'] ?? '';
			$verdict = $f['verdict'] ?? '';
			$file = is_string($f['file'] ?? null) ? substr(preg_replace('/[^A-Za-z0-9._@:\/-]/', '', $f['file']), 0, 200) : '';
			$failures[] = [
				'kind'    => in_array($kind, self::HOST_REPORT_CODE_KINDS, true) ? $kind : 'unknown',
				'name'    => self::host_report_name($f['name'] ?? ''),
				'verdict' => in_array($verdict, self::HOST_REPORT_CODE_VERDICTS, true) ? $verdict : 'unknown',
				'file'    => $file,
			];
		}
		$check = ['state' => $v['state'], 'at' => $at, 'failures' => $failures];
		if (is_int($v['omitted'] ?? null) && $v['omitted'] > 0) {
			$check['omitted'] = min($v['omitted'], 200);
			$check['wrong_release_only'] = ($v['wrong_release_only'] ?? null) === true;
		}
		return $check;
	}

	/** What the machine refuses its sites: name => value (each a short word), none, or unknown. */
	private static function host_report_restrictions($v) {
		if ($v === 'none') { return 'none'; }
		if (!is_array($v)) { return 'unknown'; }
		$out = [];
		foreach (array_slice($v, 0, self::HOST_REPORT_MAX_LIST, true) as $name => $value) {
			if (is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name) && is_string($value)
					&& preg_match('/^[A-Za-z0-9_-]{1,40}$/', $value)) {
				$out[$name] = $value;
			}
		}
		return $out;
	}

	/** The outbound limits a node reports, or unknown. */
	const HOST_REPORT_LIMITS_STATES = ['on', 'off', 'refused', 'absent', 'none', 'unknown'];

	/**
	 * The machine's outbound connection limits (host_report 1.11): their state,
	 * the reason code where they were refused, since when their counters run,
	 * and the web server's user's drops on a bare-metal machine. While on, the
	 * figures in force (host_report 1.12): the machine's (figures), the web
	 * server's user's ceiling, and each limited site's, each with set_by
	 * (host_report 1.14); while off, the same figures as what turning them on
	 * brings back. The plane's own figure,
	 * dropped_since_last, is kept when a stored report is read back.
	 */
	private static function host_report_outbound_limits($v) {
		if (!is_array($v)) { return 'unknown'; }
		$state = (isset($v['state']) && in_array($v['state'], self::HOST_REPORT_LIMITS_STATES, true)) ? $v['state'] : 'unknown';
		// A reason says why they are not in force (refused), or, beside on, that
		// the last change was refused and the table before it still holds.
		$reason = null;
		if ($state === 'refused' || $state === 'on') {
			$reason = self::host_report_name(($v['reason'] ?? '') === 'none' ? '' : ($v['reason'] ?? ''));
			$reason = ($reason !== '') ? $reason : (($state === 'refused') ? 'unknown' : null);
		}
		$out = [
			'state'            => $state,
			'reason'           => $reason,
			'since'            => ($state === 'on') ? self::host_report_count($v['since'] ?? null) : null,
			'web_user_dropped' => self::host_report_limit($v['web_user_dropped'] ?? null),
		];
		if (($state === 'on' || $state === 'off') && is_array($v['figures'] ?? null)) {
			$out['figures'] = self::host_report_limit_figures($v['figures']);
			$out['web_ceiling_mbit'] = self::host_report_limit($v['web_ceiling_mbit'] ?? null);
			$out['sites'] = [];
			foreach (array_slice((array)($v['sites'] ?? []), 0, self::HOST_REPORT_MAX_SITES, true) as $site => $f) {
				$name = self::host_report_name((string)$site);
				if ($name !== '' && is_array($f)) { $out['sites'][$name] = self::host_report_limit_figures($f); }
			}
		}
		if (is_int($v['dropped_since_last'] ?? null) && $v['dropped_since_last'] >= 0) {
			$out['dropped_since_last'] = $v['dropped_since_last'];
		}
		return $out;
	}

	/** One sender's outbound figures: a ceiling in Mbit/s (or none), the three connection figures, and who set them (plane or ''). */
	private static function host_report_limit_figures(array $f) {
		return [
			'ceiling_mbit' => self::host_report_limit($f['ceiling_mbit'] ?? null),
			'conn_rate'    => self::host_report_count($f['conn_rate'] ?? null),
			'conn_burst'   => self::host_report_count($f['conn_burst'] ?? null),
			'open_conns'   => self::host_report_count($f['open_conns'] ?? null),
			'set_by'       => (($f['set_by'] ?? '') === 'plane') ? 'plane' : '',
		];
	}

	/** A ceiling: a count, the string none (no ceiling set), or unknown. */
	private static function host_report_limit($v) {
		return ($v === 'none') ? 'none' : self::host_report_count($v);
	}

	/**
	 * Each site container's CPU and outbound traffic between two host reports.
	 * Pure; the fold test drives it.
	 *
	 * The node reports counters that run from the container's start
	 * (started_at), so one report says nothing about now. Two do: the
	 * difference over the seconds between them. A container that restarted
	 * since the previous report has counters covering only the time since it
	 * started, which is then the interval. Where neither report can say (the
	 * first report, an older node, a counter that went backwards) the
	 * container gets no since_last at all, which the card shows as not yet
	 * measured.
	 *
	 * since_last: seconds, cpu_millicores (thousandths of a core, averaged),
	 * net_tx_bytes (sent in the interval), and outbound_dropped (packets the
	 * site's outbound limits dropped in it) where that can be said.
	 *
	 * The drop counters belong to the machine's limits, not to the container:
	 * they run from outbound_limits.since, through container restarts, and
	 * start again from zero when the machine reboots. The same since in both
	 * reports: the difference. A since between the two: the count is the
	 * interval. Otherwise nothing. The bare-metal web server's user's drops
	 * land in outbound_limits.dropped_since_last by the same rule.
	 */
	public static function host_report_container_rates($previous, array $report): array {
		if (!is_int($report['generated_at'] ?? null)) {
			return $report;
		}
		$now = $report['generated_at'];
		$prev_at = (is_array($previous) && is_int($previous['generated_at'] ?? null)) ? $previous['generated_at'] : null;

		$drops_run = null;
		$limits_now = is_array($report['outbound_limits'] ?? null) ? $report['outbound_limits'] : null;
		$limits_prev = (is_array($previous) && is_array($previous['outbound_limits'] ?? null)) ? $previous['outbound_limits'] : null;
		$since_now = $limits_now['since'] ?? null;
		if (is_int($since_now) && $prev_at !== null && $prev_at < $now) {
			if (($limits_prev['since'] ?? null) === $since_now) {
				$drops_run = 'same';
			} elseif ($since_now > $prev_at && $since_now <= $now) {
				$drops_run = 'new';
			}
		}
		$dropped = function ($cur, $was) use ($drops_run) {
			if (!is_int($cur)) { return null; }
			if ($drops_run === 'new') { return $cur; }
			if ($drops_run === 'same' && is_int($was) && $cur >= $was) { return $cur - $was; }
			return null;
		};
		if ($limits_now !== null) {
			unset($report['outbound_limits']['dropped_since_last']);
			$d = $dropped($limits_now['web_user_dropped'] ?? null, $limits_prev['web_user_dropped'] ?? null);
			if ($d !== null) { $report['outbound_limits']['dropped_since_last'] = $d; }
		}

		if (!is_array($report['containers'] ?? null)) {
			return $report;
		}
		$before = [];
		if ($prev_at !== null && is_array($previous['containers'] ?? null)) {
			foreach ($previous['containers'] as $pc) {
				if (is_array($pc) && isset($pc['name'])) { $before[$pc['name']] = $pc; }
			}
		}
		foreach ($report['containers'] as $i => $c) {
			// Only the plane says how much happened between two reports.
			unset($report['containers'][$i]['since_last']);
			$started = $c['started_at'] ?? null;
			$usec = $c['cpu']['usage_usec'] ?? null;
			$tx = $c['net_tx_bytes'] ?? null;
			if (!is_int($started) || !is_int($usec) || !is_int($tx)) { continue; }
			$p = $before[$c['name']] ?? null;
			if ($p !== null && ($p['started_at'] ?? null) === $started && $prev_at < $now
					&& is_int($p['cpu']['usage_usec'] ?? null) && is_int($p['net_tx_bytes'] ?? null)) {
				$seconds = $now - $prev_at;
				$d_usec = $usec - $p['cpu']['usage_usec'];
				$d_tx = $tx - $p['net_tx_bytes'];
			} elseif ($prev_at !== null && $started > $prev_at && $started < $now) {
				// Restarted between the two reports: its counters are the interval.
				$seconds = $now - $started;
				$d_usec = $usec;
				$d_tx = $tx;
			} else {
				continue;
			}
			if ($seconds <= 0 || $d_usec < 0 || $d_tx < 0) { continue; }
			$report['containers'][$i]['since_last'] = [
				'seconds'        => $seconds,
				'cpu_millicores' => (int)round($d_usec / $seconds / 1000),
				'net_tx_bytes'   => $d_tx,
			];
			$d = $dropped($c['outbound_dropped'] ?? null, $p['outbound_dropped'] ?? null);
			if ($d !== null) { $report['containers'][$i]['since_last']['outbound_dropped'] = $d; }
		}
		return $report;
	}

	/**
	 * A percentage as the script bounds it: 0..100, or unknown. A filesystem
	 * that does not count inodes (btrfs, zfs) has no figure at all, which is
	 * unknown and not zero.
	 */
	private static function host_report_percent($v) {
		if (!is_int($v) && !(is_string($v) && ctype_digit($v))) { return 'unknown'; }
		$n = (int)$v;
		return ($n >= 0 && $n <= 100) ? $n : 'unknown';
	}

	/**
	 * The kernel-event counts, or the string unknown for the whole
	 * object. COUNTS ONLY — the node counts the matching journal lines and
	 * discards them, so there is no text here to bound, only three numbers.
	 *
	 * A machine with no kernel journal (a container) answers unknown, which is
	 * the honest answer and reads differently from three zeros.
	 */
	/**
	 * The connection table: {count, max, percent} as whole numbers with count
	 * no more than max, or absent (no table) or unknown (a container, or a
	 * shape that is not that).
	 */
	private static function host_report_conntrack($in) {
		if ($in === 'absent') {
			return 'absent';
		}
		if (!is_array($in) || !is_int($in['count'] ?? null) || !is_int($in['max'] ?? null)
				|| $in['max'] <= 0 || $in['count'] < 0 || $in['count'] > $in['max'] * 2) {
			return 'unknown';
		}
		$out = ['count' => $in['count'], 'max' => $in['max'], 'percent' => (int)floor($in['count'] * 100 / $in['max'])];
		// What the converger holds, each kept only as a whole number.
		// up_seconds: how long the machine has been up (host_report 1.53).
		foreach (['buckets', 'tcp_established_seconds', 'tcp_loose', 'up_seconds'] as $k) {
			if (is_int($in[$k] ?? null) && $in[$k] >= 0) {
				$out[$k] = $in[$k];
			}
		}
		return $out;
	}

	private static function host_report_kernel_events($in) {
		if (!is_array($in)) { return 'unknown'; }
		$out = [];
		foreach (['oom', 'enospc', 'io_error', 'kernel_warning'] as $k) {
			$out[$k] = self::host_report_count($in[$k] ?? null);
		}
		// The kernel dropping connections (host_report 1.38). Not reported by an
		// older script, and kept absent then: missing is "not reported", never 0.
		foreach (['conntrack_full', 'syn_flood'] as $k) {
			if (array_key_exists($k, $in)) {
				$out[$k] = self::host_report_count($in[$k]);
			}
		}
		return $out;
	}

	/** How a machine's previous run ended, as host_report's last_boot words it, in plain words. */
	const BOOT_END_WORDS = [
		'power_key' => 'the power button was pressed',
		'reboot'    => 'a restart was asked for',
		'poweroff'  => 'a power-off was asked for',
		'none'      => 'no shutdown was recorded, as after a crash, a reset or a power cut',
		'unknown'   => 'not known',
	];

	/**
	 * last_boot (host_report 1.60): {booted_at, previous_end}. booted_at is a
	 * whole number of seconds since 1970 or unknown; previous_end one of
	 * BOOT_END_WORDS' keys, anything else unknown. Null when the script
	 * reports none.
	 */
	private static function host_report_last_boot($in) {
		if (!is_array($in)) { return null; }
		$end = $in['previous_end'] ?? null;
		return [
			'booted_at'    => (is_int($in['booted_at'] ?? null) && $in['booted_at'] > 0) ? $in['booted_at'] : 'unknown',
			'previous_end' => (is_string($end) && isset(self::BOOT_END_WORDS[$end])) ? $end : 'unknown',
		];
	}

	/**
	 * A sentence saying this node's machine, or the server its container runs
	 * on, booted between $since and $until (seconds since 1970: a job's start
	 * and its end), from each one's last host report; null when neither report
	 * says so. For a job lost to a restart: the report has to be one taken
	 * after the machine came back, and a boot after the job had ended is not
	 * the job's.
	 */
	public static function restart_since(ManagedNode $node, int $since, int $until): ?string {
		$machines = [[$node, 'This node\'s machine']];
		if ((int)$node->get('mgn_mgh_managed_host_id')) {
			try {
				$host = (new ManagedHost((int)$node->get('mgn_mgh_managed_host_id'), TRUE))->host_node();
				if ($host && (int)$host->key !== (int)$node->key) {
					$machines[] = [$host, 'The server this site runs on (' . (string)$host->get('mgn_name') . ')'];
				}
			} catch (\Exception $e) {
				// A site with no readable server row: its own report still counts.
			}
		}
		foreach ($machines as [$machine, $label]) {
			$report = $machine->get('mgn_last_host_report');
			if (is_string($report)) { $report = json_decode($report, true); }
			$boot = is_array($report) ? self::host_report_last_boot($report['last_boot'] ?? null) : null;
			if (!is_array($boot) || !is_int($boot['booted_at']) || $boot['booted_at'] <= $since || $boot['booted_at'] > $until) { continue; }
			return $label . ' booted at ' . gmdate('M j H:i', $boot['booted_at']) . ' UTC, while this job was running. How the run before it ended: '
				. self::BOOT_END_WORDS[$boot['previous_end']] . '.';
		}
		return null;
	}

	/**
	 * When each kind of kernel event first and last appeared in the day
	 * (host_report 1.59): {kind: {first, last}} in seconds since 1970, for the
	 * kinds the report timed. A kind whose times are not two whole numbers in
	 * order is dropped, as is a kind this release does not know; null when the
	 * script reports none.
	 */
	private static function host_report_kernel_event_times($in) {
		if (!is_array($in)) { return null; }
		$out = [];
		foreach (['oom', 'enospc', 'io_error', 'kernel_warning', 'conntrack_full', 'syn_flood'] as $k) {
			$t = $in[$k] ?? null;
			if (!is_array($t) || !is_int($t['first'] ?? null) || !is_int($t['last'] ?? null)) { continue; }
			if ($t['first'] <= 0 || $t['last'] < $t['first']) { continue; }
			$out[$k] = ['first' => $t['first'], 'last' => $t['last']];
		}
		return $out;
	}

	/**
	 * The kernel and network settings the machine pins, against its running
	 * kernel (host_report 1.29; specs/multi_tenant_host_hardening.md D1):
	 * {state ok|drift, pinned, unread, drift: [{key, live, want}]}, or unknown
	 * (a container, whose kernel is its host's, or a report that could not
	 * read them). A key is a dotted sysctl name, a value a short word; anything
	 * else is dropped, and a drift list the node sent empty or unreadable while
	 * saying drift is still drift.
	 */
	public static function host_report_hardening($in) {
		if (!is_array($in) || !in_array($in['state'] ?? null, array('ok', 'drift'), true)) {
			return 'unknown';
		}
		$drift = array();
		foreach (array_slice(is_array($in['drift'] ?? null) ? $in['drift'] : array(), 0, self::HOST_REPORT_MAX_LIST) as $d) {
			if (is_array($d) && is_string($d['key'] ?? null) && preg_match('#^[a-z0-9_]+(\.[A-Za-z0-9_/-]+){1,8}$#', $d['key'])   // an interface's name is part of a key (net.ipv4.conf.eth0/100.send_redirects)
					&& strlen($d['key']) <= 80) {
				$word = function ($v) {
					return (is_string($v) && preg_match('/^[A-Za-z0-9_.:-]{1,40}$/', $v)) ? $v : 'unknown';
				};
				$drift[] = array('key' => $d['key'], 'live' => $word($d['live'] ?? null), 'want' => $word($d['want'] ?? null));
			}
		}
		return array(
			'state'  => $in['state'],
			'pinned' => self::host_report_count($in['pinned'] ?? null),
			'unread' => self::host_report_count($in['unread'] ?? null),
			'drift'  => $drift,
		);
	}

	/** A never_load module holder list is kept this long; the node counts the rest in more. */
	const HOST_REPORT_NEVER_LOAD_MAX_HOLDERS = 16;

	/**
	 * The modules a machine's kernel never loads, against the machine
	 * (host_report 1.66), as the plane keeps it: unknown for anything not its
	 * shape (a container, whose kernel is its host's). A name is a kernel
	 * module's, letters, digits, _ and - and at most 64 long; anything else is
	 * dropped, never escaped. loaded names the list's entries the kernel has
	 * loaded anyway, missing those the machine's file does not refuse, held an
	 * entry left off because a loaded module is built on it, extra how many
	 * modules the file refuses beyond the list. A node that says drift while
	 * naming nothing is still drift.
	 */
	public static function host_report_never_load($in) {
		if (!is_array($in) || !in_array($in['state'] ?? null, array('ok', 'drift'), true)) {
			return 'unknown';
		}
		$names = function ($v, $max) {
			$out = array();
			foreach (array_slice(is_array($v) ? array_values($v) : array(), 0, $max) as $n) {
				if (is_string($n) && preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $n)) { $out[] = $n; }
			}
			return $out;
		};
		$held = array();
		foreach (array_slice(is_array($in['held'] ?? null) ? array_values($in['held']) : array(), 0, self::HOST_REPORT_MAX_LIST) as $h) {
			if (is_array($h) && is_string($h['name'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $h['name'])) {
				$held[] = array(
					'name'    => $h['name'],
					'holders' => $names($h['holders'] ?? null, self::HOST_REPORT_NEVER_LOAD_MAX_HOLDERS),
					'more'    => self::host_report_count($h['more'] ?? null),
				);
			}
		}
		return array(
			'state'         => $in['state'],
			'listed'        => self::host_report_count($in['listed'] ?? null),
			'loaded'        => $names($in['loaded'] ?? null, self::HOST_REPORT_MAX_LIST),
			'loaded_count'  => self::host_report_count($in['loaded_count'] ?? null),
			'missing'       => $names($in['missing'] ?? null, self::HOST_REPORT_MAX_LIST),
			'missing_count' => self::host_report_count($in['missing_count'] ?? null),
			'held'          => $held,
			'extra'         => self::host_report_count($in['extra'] ?? null),
		);
	}

	/**
	 * One run of a harmless command through the parser jail (host_report 1.54):
	 * none where the machine has no launcher (a site container host: its sites'
	 * own reports carry it), unknown for anything not its shape, else ok, or
	 * refused with the launcher's last line, reduced to plain text and capped.
	 */
	public static function host_report_parser_jail($in) {
		if ($in === 'none') {
			return 'none';
		}
		if (!is_array($in) || !in_array($in['state'] ?? null, array('ok', 'refused'), true)) {
			return 'unknown';
		}
		if ($in['state'] === 'ok') {
			return array('state' => 'ok');
		}
		$reason = is_string($in['reason'] ?? null) ? substr(preg_replace('#[^A-Za-z0-9 .,:;()/_-]#', '', $in['reason']), 0, 160) : '';
		return array('state' => 'refused', 'reason' => $reason);
	}

	/**
	 * The PHP service's fence (host_report 1.67): none where the machine has
	 * no PHP service of its own to fence (a container, a machine without PHP),
	 * unknown for anything not its shape, else fenced, or not_fenced with the
	 * one-line reason the machine left, reduced to plain text and capped; and
	 * binding, whether web PHP binds system libraries only at start-up.
	 */
	public static function host_report_postgresql_sandbox($in) {
		if ($in === 'none') {
			return 'none';
		}
		if (!is_array($in) || !in_array($in['state'] ?? null, array('fenced', 'not_fenced'), true)) {
			return 'unknown';
		}
		if ($in['state'] === 'fenced') {
			return array('state' => 'fenced');
		}
		$reason = is_string($in['reason'] ?? null) ? substr(preg_replace('#[^A-Za-z0-9 .,:;()/_-]#', '', $in['reason']), 0, 200) : '';
		return array('state' => 'not_fenced', 'reason' => $reason);
	}

	/**
	 * host_report's php_sandbox (the PHP fence and start-up binding), and
	 * above it postgresql_sandbox (the database's fence, host_report 1.68):
	 * none, unknown for anything not its shape, fenced, or not_fenced with
	 * the machine's one-line reason as plain capped text.
	 */
	public static function host_report_php_sandbox($in) {
		if ($in === 'none') {
			return 'none';
		}
		if (!is_array($in) || !in_array($in['state'] ?? null, array('fenced', 'not_fenced'), true)) {
			return 'unknown';
		}
		$plain = function ($v) {
			return is_string($v) ? substr(preg_replace('#[^A-Za-z0-9 .,:;()/_-]#', '', $v), 0, 200) : '';
		};
		$out = array('state' => $in['state']);
		if ($in['state'] === 'not_fenced') {
			$out['reason'] = $plain($in['reason'] ?? null);
		}
		// How web PHP binds system libraries: startup, any_page with the
		// machine's reason, or unknown for any other word.
		$binding = $in['binding'] ?? null;
		$out['binding'] = in_array($binding, array('startup', 'any_page'), true) ? $binding : 'unknown';
		if ($out['binding'] === 'any_page') {
			$out['binding_reason'] = $plain($in['binding_reason'] ?? null);
		}
		return $out;
	}

	/**
	 * The nightly replacement of the host's site containers (host_report 1.31;
	 * specs/multi_tenant_host_hardening.md D9): none where it has never run,
	 * unknown for anything that is not its shape, else its last check (what
	 * Ubuntu had pending for the base, the base's id and build time, whether
	 * the base was due) and last run (its outcome, the sites replaced with
	 * their seconds down, those passed over), each site's hold (a replacement
	 * rolled back, or one that left the site down) and whether its timer is on. Every
	 * value is a word from its own list, a time, a count or plain text; a
	 * stored report reads back the same.
	 */
	public static function host_report_site_refresh($in) {
		if ($in === 'none') { return 'none'; }
		if (!is_array($in)) { return 'unknown'; }
		$time = function ($v) {
			return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $v)) ? $v : '';
		};
		$one_of = function ($v, array $words) {
			return (is_string($v) && in_array($v, $words, true)) ? $v : '';
		};
		$text = function ($v) {
			return is_string($v) ? substr(preg_replace("#[^A-Za-z0-9 ,.:;/()_'=+@-]#", '', $v), 0, 300) : '';
		};
		$hex = function ($v) {
			return (is_string($v) && preg_match('/^[0-9a-f]{12}$/', $v)) ? $v : '';
		};
		// A site's name exactly, as recreate_site.sh takes it; anything else is not one.
		$site = function ($v) {
			return (is_string($v) && preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $v)) ? $v : '';
		};
		$packages = array();
		foreach (array_slice(is_array($in['security_packages'] ?? null) ? $in['security_packages'] : array(), 0, 20) as $p) {
			if (is_string($p) && preg_match('/^[a-z0-9][a-z0-9.+-]{0,62}$/', $p)) { $packages[] = $p; }
		}
		$replaced = array();
		foreach (array_slice(is_array($in['replaced'] ?? null) ? $in['replaced'] : array(), 0, self::HOST_REPORT_MAX_SITES) as $r) {
			$name = is_array($r) ? $site($r['site'] ?? null) : '';
			if ($name === '') { continue; }
			$down = $r['down_seconds'] ?? null;
			$replaced[] = array('site' => $name, 'down_seconds' => (is_int($down) || is_float($down)) && $down >= 0 && $down < 100000 ? round((float)$down, 1) : null);
		}
		$passed = array();
		foreach (array_slice(is_array($in['passed_over'] ?? null) ? $in['passed_over'] : array(), 0, self::HOST_REPORT_MAX_SITES) as $r) {
			$name = is_array($r) ? $site($r['site'] ?? null) : '';
			if ($name === '') { continue; }
			$passed[] = array('site' => $name, 'why' => $one_of($r['why'] ?? null, array('busy', 'refused', 'timed_out')) ?: 'refused');
		}
		$holds = array();
		foreach (array_slice(is_array($in['holds'] ?? null) ? $in['holds'] : array(), 0, self::HOST_REPORT_MAX_SITES) as $h) {
			if (!is_array($h) || $site($h['site'] ?? null) === '') { continue; }
			$holds[] = array(
				'site'    => $site($h['site']),
				'outcome' => $one_of($h['outcome'] ?? null, array('rolled_back', 'down')) ?: 'rolled_back',
				'reason'  => $text($h['reason'] ?? null),
				'at'      => $time($h['at'] ?? null),
				'base'    => $hex($h['base'] ?? null),
			);
		}
		return array(
			'installed_at'      => $time($in['installed_at'] ?? null),
			'checked_at'        => $time($in['checked_at'] ?? null),
			'checked_ok_at'     => $time($in['checked_ok_at'] ?? null),
			'check'             => $one_of($in['check'] ?? null, array('ok', 'failed')),
			'check_error'       => $text($in['check_error'] ?? null),
			'pending'           => self::host_report_count($in['pending'] ?? null),
			'pending_security'  => self::host_report_count($in['pending_security'] ?? null),
			'security_packages' => $packages,
			'base_version'      => (is_string($in['base_version'] ?? null) && preg_match('/^[0-9]{1,3}(\.[0-9]{1,3}){0,2}$/', $in['base_version'])) ? $in['base_version'] : '',
			'base_id'           => $hex($in['base_id'] ?? null),
			'base_built_at'     => $time($in['base_built_at'] ?? null),
			'base_due'          => $one_of($in['base_due'] ?? null, array('no', 'fix', 'setup_changed', 'missing')),
			'ran_at'            => $time($in['ran_at'] ?? null),
			'run'               => $one_of($in['run'] ?? null, array('nothing_due', 'replaced', 'held', 'incomplete', 'base_failed')),
			'run_error'         => $text($in['run_error'] ?? null),
			'replaced'          => $replaced,
			'passed_over'       => $passed,
			'sites'             => self::host_report_count($in['sites'] ?? null),
			'sites_due'         => self::host_report_count($in['sites_due'] ?? null),
			'holds'             => $holds,
			'scheduled'         => ($in['scheduled'] ?? false) === true,
			'running'           => ($in['running'] ?? false) === true,
		);
	}

	/** A package's name or version as Debian allows it, else empty. */
	private static function package_word($v) {
		return (is_string($v) && preg_match('/^[A-Za-z0-9.+:~-]{1,128}$/', $v)) ? $v : '';
	}

	/**
	 * The security fixes a machine waits for, from its hourly check
	 * (security_check.sh, host_report 1.37; fleet_security_patching WP1):
	 * "none" where no check has run, "unknown" for anything not its shape.
	 */
	public static function host_report_security_pending($in) {
		if ($in === 'none') { return 'none'; }
		if (!is_array($in)) { return 'unknown'; }
		$time = function ($v) {
			return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $v)) ? $v : '';
		};
		$text = function ($v) {
			return is_string($v) ? substr(preg_replace("#[^A-Za-z0-9 ,.:;/()_'=+@-]#", '', $v), 0, 300) : '';
		};
		$packages = array();
		foreach (array_slice(is_array($in['packages'] ?? null) ? $in['packages'] : array(), 0, 200) as $p) {
			if (!is_array($p) || self::package_word($p['package'] ?? null) === '') { continue; }
			$packages[] = array(
				'package'    => self::package_word($p['package']),
				'installed'  => self::package_word($p['installed'] ?? null),
				'candidate'  => self::package_word($p['candidate'] ?? null),
				'critical'   => ($p['critical'] ?? false) === true,
				'first_seen' => $time($p['first_seen'] ?? null),
			);
		}
		return array(
			'installed_at'  => $time($in['installed_at'] ?? null),
			'checked_at'    => $time($in['checked_at'] ?? null),
			'checked_ok_at' => $time($in['checked_ok_at'] ?? null),
			'check'         => (is_string($in['check'] ?? null) && in_array($in['check'], array('ok', 'failed'), true)) ? $in['check'] : '',
			'check_error'   => $text($in['check_error'] ?? null),
			'lists_at'      => $time($in['lists_at'] ?? null),
			'lists_error'   => $text($in['lists_error'] ?? null),
			// Since when no refresh reached every list (host_report 1.71); lists_at is when one last did.
			'lists_failing_since' => $time($in['lists_failing_since'] ?? null),
			// The at-once install of a critical fix (Q2), and a container host's
			// replacement started for one: when, and the install's outcome.
			'at_once_at'         => $time($in['at_once_at'] ?? null),
			'at_once_outcome'    => (is_string($in['at_once_outcome'] ?? null) && preg_match('/^[a-z_]{1,32}$/', $in['at_once_outcome'])) ? $in['at_once_outcome'] : '',
			'at_once_refresh_at' => $time($in['at_once_refresh_at'] ?? null),
			'pending'       => self::host_report_count($in['pending'] ?? null),
			'critical'      => self::host_report_count($in['critical'] ?? null),
			'packages'      => $packages,
			// A newer Docker release series than the one installed, which
			// automatic updates never take (host_report 1.55): null where none.
			'docker_series' => (is_array($in['docker_series'] ?? null) && self::package_word($in['docker_series']['installed'] ?? null) !== '' && self::package_word($in['docker_series']['newest'] ?? null) !== '')
				? array(
					'installed'  => self::package_word($in['docker_series']['installed']),
					'newest'     => self::package_word($in['docker_series']['newest']),
					'first_seen' => $time($in['docker_series']['first_seen'] ?? null),
				)
				: null,
			'scheduled'     => ($in['scheduled'] ?? false) === true,
		);
	}

	/**
	 * Our own builds of Ubuntu packages a machine takes ahead of Ubuntu
	 * (install_package_fixes.sh, host_report 1.42; specs/package_fixes_ahead_of_ubuntu.md
	 * WP3): "none" where none has been looked at, "unknown" for anything not its shape.
	 * Each fix: its source and version, whether it is installed, and whether it
	 * was handed back to Ubuntu's build, Ubuntu's newer build lacks a CVE of it,
	 * the machine is already on a newer Ubuntu build, or apt refused its source.
	 */
	public static function host_report_package_fixes($in) {
		if ($in === 'none') { return 'none'; }
		if (!is_array($in)) { return 'unknown'; }
		$fixes = array();
		foreach (array_slice(is_array($in['fixes'] ?? null) ? $in['fixes'] : array(), 0, 50) as $f) {
			if (!is_array($f) || self::package_word($f['source'] ?? null) === '' || self::package_word($f['version'] ?? null) === '') { continue; }
			$lacks = null;
			if (is_array($f['ubuntu_lacks'] ?? null) && self::package_word($f['ubuntu_lacks']['version'] ?? null) !== '') {
				$cves = array();
				// The node sends them comma-joined; a stored report holds them as a list.
				$raw = $f['ubuntu_lacks']['cves'] ?? null;
				foreach (array_slice(is_array($raw) ? $raw : explode(',', is_string($raw) ? $raw : ''), 0, 100) as $c) {
					if (is_string($c) && preg_match('/^CVE-\d{4}-\d{4,}$/', $c)) { $cves[] = $c; }
				}
				$lacks = array('version' => self::package_word($f['ubuntu_lacks']['version']), 'cves' => $cves);
			}
			$fixes[] = array(
				'source'         => self::package_word($f['source']),
				'version'        => self::package_word($f['version']),
				'installed'      => ($f['installed'] ?? false) === true,
				'handed_back'    => self::package_word($f['handed_back'] ?? null) !== '' ? self::package_word($f['handed_back']) : null,
				'ubuntu_lacks'   => $lacks,
				'ahead_of_build' => self::package_word($f['ahead_of_build'] ?? null) !== '' ? self::package_word($f['ahead_of_build']) : null,
				'source_refused' => ($f['source_refused'] ?? false) === true,
				// Its archive could not be downloaded (host_report 1.44): waiting, not apt refusing it.
				'fetch_failed'   => ($f['fetch_failed'] ?? false) === true,
				// A container host taking it only for its site containers' base.
				'for_base'       => ($f['for_base'] ?? false) === true,
				// Ubuntu's build whose changelog could not be read; ours stays.
				'unreadable'     => self::package_word($f['unreadable'] ?? null) !== '' ? self::package_word($f['unreadable']) : null,
			);
		}
		$updated = $in['updated'] ?? null;
		$channel = $in['channel'] ?? null;
		return array(
			'updated' => (is_string($updated) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $updated)) ? $updated : '',
			// The package fix channel serial the machine took (host_report 1.43); null before it took one.
			'channel' => (is_int($channel) && $channel > 0) ? $channel : null,
			// The Ubuntu this machine runs when it is not the one our fixes are
			// built for, so it takes none (host_report 1.45); null otherwise.
			'other_release' => (is_string($in['other_release'] ?? null) && preg_match('/^[a-z]{1,20}$/', $in['other_release'])) ? $in['other_release'] : null,
			// A newer fix channel was offered and did not verify here (host_report 1.45): fixes have stopped.
			'channel_refused' => (is_int($in['channel_refused'] ?? null) && $in['channel_refused'] > 0) ? $in['channel_refused'] : null,
			// The box takes only its own served copy of the fix channel (host_report 1.57): it holds a
			// signing key (issuer) or passes on releases it received (mirror).
			'channel_role' => in_array($in['channel_role'] ?? null, array('issuer', 'mirror'), true) ? $in['channel_role'] : null,
			'fixes'   => $fixes,
		);
	}

	/**
	 * What still runs code an upgrade replaced on disk (host_report 1.37):
	 * needrestart's services, or the binaries /proc names "(deleted)".
	 */
	public static function host_report_services_needing_restart($in) {
		if (!is_array($in)) { return 'unknown'; }
		$source = (is_string($in['source'] ?? null) && in_array($in['source'], array('needrestart', 'proc'), true)) ? $in['source'] : 'unknown';
		$services = array();
		foreach (array_slice(is_array($in['services'] ?? null) ? $in['services'] : array(), 0, self::HOST_REPORT_MAX_LIST) as $v) {
			if (is_string($v) && preg_match('#^[A-Za-z0-9._@:/-]{1,200}$#', $v)) { $services[] = $v; }
		}
		// When each was first seen on old code: this plane's own record
		// (host_report_restart_first_seen), kept only for a service listed.
		$first_seen = array();
		if (is_array($in['first_seen'] ?? null)) {
			foreach ($services as $v) {
				if (is_int($in['first_seen'][$v] ?? null) && $in['first_seen'][$v] > 0) { $first_seen[$v] = $in['first_seen'][$v]; }
			}
		}
		return array('source' => $source, 'services' => $services, 'first_seen' => $first_seen);
	}

	/**
	 * When each service a host report lists on replaced code was first seen
	 * there: its time in the report this one replaces where that report listed
	 * it too, else $now. A service that left the list and came back starts
	 * again. The report does not say this itself; the reboot it owes is judged
	 * from it (RebootWhenQuietRunner::owed_since).
	 */
	public static function host_report_restart_first_seen($previous, array $report, int $now): array {
		$snr = $report['services_needing_restart'] ?? null;
		if (!is_array($snr)) { return $report; }
		$prev = is_array($previous) && is_array($previous['services_needing_restart'] ?? null) ? $previous['services_needing_restart'] : array();
		$prev_listed = is_array($prev['services'] ?? null) ? $prev['services'] : array();
		$prev_seen = is_array($prev['first_seen'] ?? null) ? $prev['first_seen'] : array();
		$first_seen = array();
		foreach ($snr['services'] as $svc) {
			$t = $prev_seen[$svc] ?? null;
			$first_seen[$svc] = (in_array($svc, $prev_listed, true) && is_int($t) && $t > 0 && $t <= $now) ? $t : $now;
		}
		$report['services_needing_restart']['first_seen'] = $first_seen;
		return $report;
	}

	/** The email providers a site may send through (includes/email_providers/), as check_status names them. */
	const EMAIL_SERVICES = array('brevo', 'connected_account', 'joinery_services', 'mailgun', 'mailjet', 'postfix',
		'postmark', 'resend', 'sendgrid', 'ses', 'smtp2go', 'smtp');

	/**
	 * check_status's email (agent 1.139.0; specs/agent_words_outbox_email_window.md
	 * WP3): the site's sending settings, configuration only. Each key is kept only
	 * in its shape: a provider word from EMAIL_SERVICES or 'other', a hostname,
	 * the word 'ip' for an SMTP host given as an address, a port, a boolean.
	 * Anything else is dropped; null when the section is not an object.
	 */
	public static function status_email($in) {
		if (!is_array($in)) { return null; }
		$host = function ($v) {
			return (is_string($v) && preg_match('/^[A-Za-z0-9.-]{1,253}$/', $v)) ? strtolower($v) : null;
		};
		$out = array();
		foreach (array('service', 'fallback_service') as $k) {
			if (is_string($in[$k] ?? null) && ($in[$k] === 'other' || in_array($in[$k], self::EMAIL_SERVICES, true))) {
				$out[$k] = $in[$k];
			}
		}
		// 'active' (agent 1.139.0) is emails_active, the email lists plugin's
		// "Email campaigns active": it says nothing about whether the site
		// sends, so it is not kept.
		foreach (array('included_mail', 'credentials_set', 'test_mode', 'dry_run') as $k) {
			if (is_bool($in[$k] ?? null)) {
				$out[$k] = $in[$k];
			}
		}
		foreach (array('from_domain', 'envelope_domain', 'sending_domain', 'smtp_host') as $k) {
			$h = $host($in[$k] ?? null);
			if ($h !== null) {
				$out[$k] = $h;
			}
		}
		$port = $in['smtp_port'] ?? null;
		if (is_string($port) && preg_match('/^[0-9]{1,5}$/', $port)) { $port = (int)$port; }
		if (is_int($port) && $port >= 1 && $port <= 65535) {
			$out['smtp_port'] = $port;
		}
		return $out;
	}

	/**
	 * The settings check_status reports and the shape each arrives in. A MIRROR
	 * of statusSettings in the agent's observe_check_status_settings.go, which
	 * reduces each stored value to its shape on the node; held to the same
	 * shape again here, because a node can send anything.
	 *
	 * flag: true, false. number: an integer. host: a hostname, or the word ip.
	 * default_or_custom: one of those two words. zone: a time zone this
	 * server knows. theme: a theme named in the same answer's themes list.
	 * choice: one of the words listed. Every shape may also be 'unset' (no
	 * row) or 'other' (a value of no shape, which the node does not send).
	 */
	const STATUS_SETTINGS = array(
		'upgrade_source'                 => array('host', 'Takes releases from'),
		'problem_reports_send'           => array('flag', 'Problem reports can be sent'),
		'problem_reports_auto_send'      => array('flag', 'Problem reports are sent without asking'),
		'problem_reports_retention_days' => array('number', 'Problem reports kept (days)'),
		'composerAutoLoad'               => array('default_or_custom', 'PHP libraries folder'),
		'debug'                          => array('flag', 'Debug mode'),
		'show_errors'                    => array('flag', 'Errors shown on screen'),
		'force_https'                    => array('flag', 'HTTPS forced'),
		'passkeys_enabled'               => array('flag', 'Passkeys'),
		'sandboxed_plugins_enabled'      => array('flag', 'Sandboxed plugins'),
		'cloud_storage_enabled'          => array('flag', 'Cloud storage'),
		'default_timezone'               => array('zone', 'Time zone'),
		'joinery_ai_selection_policy'    => array('choice', 'AI model choice', array('prefer_local', 'cheapest', 'best')),
		'theme_template'                 => array('theme', 'Theme'),
	);

	/**
	 * check_status's settings, each key kept only in its shape (STATUS_SETTINGS).
	 * A key not on the list, or a value of any other shape, is dropped; null
	 * when the section is not an object.
	 *
	 * @param mixed $in     the settings section as the node sent it
	 * @param mixed $themes the themes list of the same answer, or null
	 */
	public static function status_settings($in, $themes = null) {
		if (!is_array($in)) { return null; }
		$theme_names = array();
		foreach (is_array($themes) ? $themes : array() as $t) {
			if (is_array($t) && is_string($t['name'] ?? null) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $t['name'])) {
				$theme_names[$t['name']] = true;
			}
		}
		$out = array();
		foreach (self::STATUS_SETTINGS as $name => $spec) {
			if (!array_key_exists($name, $in)) { continue; }
			$v = $in[$name];
			if ($v === 'unset' || $v === 'other') {
				$out[$name] = $v;
				continue;
			}
			switch ($spec[0]) {
				case 'flag':
					if (is_bool($v)) { $out[$name] = $v; }
					break;
				case 'number':
					if (is_int($v) && $v >= 0 && $v <= 999999999) { $out[$name] = $v; }
					break;
				case 'host':
					if ($v === 'ip') {
						$out[$name] = 'ip';
					} elseif (is_string($v) && preg_match('/^[A-Za-z0-9.-]{1,253}$/', $v) && !preg_match('/^[0-9.]+$/', $v)) {
						$out[$name] = strtolower($v);
					}
					break;
				case 'default_or_custom':
					if ($v === 'default' || $v === 'custom') { $out[$name] = $v; }
					break;
				case 'zone':
					$zone = LibraryFunctions::time_zone_name($v);
					if ($zone !== '') { $out[$name] = $zone; }
					break;
				case 'theme':
					if (is_string($v) && isset($theme_names[$v])) { $out[$name] = $v; }
					break;
				case 'choice':
					if (is_string($v) && in_array($v, $spec[2], true)) { $out[$name] = $v; }
					break;
			}
		}
		return $out;
	}

	/**
	 * One held setting as the Overview words it, plain text (the caller escapes it).
	 */
	public static function status_setting_words($name, $value) {
		if ($value === 'unset') { return 'not set'; }
		if ($value === 'other') { return 'a value of its own'; }
		if (is_bool($value)) { return $value ? 'on' : 'off'; }
		if ($value === 'ip') { return 'an IP address'; }
		return (string)$value;
	}

	/**
	 * The Overview's Email line from a held status_email() section, plain text
	 * (the caller escapes it): "Sends through smtp (mail.smtp2go.com:2525,
	 * included mail) as @getjoinery.com, envelope @getjoinery.com; test mode off".
	 */
	public static function email_status_words(array $e) {
		$e = self::status_email($e) ?? array();
		// No service in a section the node sent means none is set (reviewer2 B5).
		$out = isset($e['service']) ? 'Sends through ' . $e['service'] : 'No email service is set';
		$inside = array();
		if (isset($e['smtp_host'])) {
			$inside[] = ($e['smtp_host'] === 'ip' ? 'an IP address' : $e['smtp_host']) . (isset($e['smtp_port']) ? ':' . $e['smtp_port'] : '');
		}
		if (isset($e['sending_domain'])) {
			$inside[] = 'domain ' . $e['sending_domain'];
		}
		if (!empty($e['included_mail'])) {
			$inside[] = 'included mail';
		}
		if (($e['credentials_set'] ?? null) === false && empty($e['included_mail'])) {
			$inside[] = 'no credentials set';
		}
		if ($inside) {
			$out .= ' (' . implode(', ', $inside) . ')';
		}
		if (isset($e['fallback_service'])) {
			$out .= ', falling back to ' . $e['fallback_service'];
		}
		if (isset($e['from_domain'])) {
			$out .= ' as @' . $e['from_domain'];
		}
		if (isset($e['envelope_domain'])) {
			$out .= ', envelope @' . $e['envelope_domain'];
		}
		$modes = array();
		if (isset($e['test_mode'])) {
			$modes[] = 'test mode ' . ($e['test_mode'] ? 'on' : 'off');
		}
		if (!empty($e['dry_run'])) {
			$modes[] = 'dry run on: nothing is sent';
		}
		if ($modes) {
			$out .= '; ' . implode(', ', $modes);
		}
		return $out;
	}

	/**
	 * check_status's php (agent 1.88.0; fleet_security_patching WP1): the PHP
	 * packages installed and each php-fpm master, whether it runs the binary
	 * installed. running_current is null where the node could not tell.
	 */
	public static function status_php($in) {
		if (!is_array($in)) { return null; }
		$packages = array();
		foreach (array_slice(is_array($in['packages'] ?? null) ? $in['packages'] : array(), 0, 20) as $p) {
			if (!is_array($p) || self::package_word($p['name'] ?? null) === '') { continue; }
			$packages[] = array('name' => self::package_word($p['name']), 'version' => self::package_word($p['version'] ?? null),
				'installed_at' => self::host_report_count($p['installed_at'] ?? null));
		}
		$fpm = array();
		foreach (array_slice(is_array($in['fpm'] ?? null) ? $in['fpm'] : array(), 0, 8) as $m) {
			if (!is_array($m)) { continue; }
			$current = $m['running_current'] ?? null;
			$fpm[] = array(
				'binary'                   => (is_string($m['binary'] ?? null) && preg_match('#^[A-Za-z0-9._/-]{1,200}$#', $m['binary'])) ? $m['binary'] : '',
				'running_current'          => is_bool($current) ? $current : null,
				'started_at'               => self::host_report_count($m['started_at'] ?? null),
				'oldest_worker_started_at' => self::host_report_count($m['oldest_worker_started_at'] ?? null),
			);
		}
		return array('packages' => $packages, 'fpm' => $fpm);
	}

	/** The states dpkg --audit lists, and reinstreq, as check_status names them. */
	const DPKG_UNFINISHED_STATES = array('unpacked', 'half-configured', 'half-installed', 'triggers-awaiting', 'triggers-pending', 'reinstreq');

	/**
	 * check_status's dpkg_unfinished (agent 1.90.0; fleet_security_patching
	 * B17): how many packages are half done, and the first 20 by name with
	 * dpkg's state; whether a package run holds apt's or dpkg's lock now
	 * (in_progress, null where the node could not tell), and when its holder
	 * started (since, null where unknown). null for anything not its shape.
	 */
	public static function status_dpkg_unfinished($in) {
		if (!is_array($in) || !is_int($in['count'] ?? null) || $in['count'] < 0) { return null; }
		$packages = array();
		foreach (array_slice(is_array($in['packages'] ?? null) ? $in['packages'] : array(), 0, 20) as $p) {
			if (!is_array($p) || self::package_word($p['name'] ?? null) === '') { continue; }
			$state = $p['state'] ?? null;
			$packages[] = array('name' => $p['name'], 'state' => in_array($state, self::DPKG_UNFINISHED_STATES, true) ? $state : 'unknown');
		}
		$in_progress = $in['in_progress'] ?? null;
		$since = $in['since'] ?? null;
		return array('count' => max($in['count'], count($packages)), 'packages' => $packages,
			'in_progress' => is_bool($in_progress) ? $in_progress : null,
			'since' => (is_int($since) && $since > 0) ? $since : null);
	}

	/**
	 * The operating system and the release upgrade offered to it, or the
	 * string unknown for the whole object from a node too old to say.
	 *
	 * id and codename are lowercase words; version and offered are dotted
	 * digits (offered may also be none: the node's check ran and found no
	 * release). checked_at is when the node's own check last ran, which is
	 * only when someone logged in, so the reader needs it to judge the answer.
	 */
	private static function host_report_os($in) {
		if (!is_array($in)) { return 'unknown'; }
		$word = function ($v) {
			$v = is_string($v) ? substr(preg_replace('/[^a-z0-9._-]/', '', strtolower($v)), 0, 32) : '';
			return ($v !== '') ? $v : 'unknown';
		};
		$dotted = function ($v) {
			return (is_string($v) && preg_match('/^[0-9]{1,4}(\.[0-9]{1,4}){0,3}$/', $v)) ? $v : 'unknown';
		};
		$ru = (isset($in['release_upgrade']) && is_array($in['release_upgrade'])) ? $in['release_upgrade'] : [];
		$offered = $ru['offered'] ?? null;
		return [
			'id'              => $word($in['id'] ?? null),
			'version'         => $dotted($in['version'] ?? null),
			'codename'        => $word($in['codename'] ?? null),
			// The running kernel, and whether the report came from inside a
			// container (the kernel is then its host's). unknown from a
			// script older than 1.58.
			'kernel'          => (is_string($in['kernel'] ?? null) && preg_match('/^[A-Za-z0-9._+~-]{1,64}$/', $in['kernel'])) ? $in['kernel'] : 'unknown',
			'container'       => is_bool($in['container'] ?? null) ? $in['container'] : 'unknown',
			'release_upgrade' => [
				'offered'    => ($offered === 'none') ? 'none' : $dotted($offered),
				'checked_at' => self::host_report_count($ru['checked_at'] ?? null),
			],
		];
	}

	/** A machine's hostname as the script bounds it: letters, digits, dots and hyphens, capped; else unknown. */
	private static function host_report_hostname($v) {
		$v = is_string($v) ? substr(preg_replace('/[^A-Za-z0-9.-]/', '', $v), 0, self::HOST_REPORT_MAX_NAME) : '';
		return ($v !== '') ? $v : 'unknown';
	}

	/** A unit or jail name as the script bounds it: safe characters, capped. */
	private static function host_report_name($v) {
		if (!is_string($v)) { return ''; }
		return substr(preg_replace('/[^A-Za-z0-9._@:-]/', '', $v), 0, self::HOST_REPORT_MAX_NAME);
	}

	/**
	 * PHP's workers (host_report 1.39): the [www] pool's max_children, plan or
	 * packaged, the plan's budget, source, host reserve and CPUs, what the
	 * machine's other processes hold, and PostgreSQL's settings pending a
	 * restart. source is plan, overridden (a later pool file set another
	 * figure) or packaged. Null when absent or not an object.
	 */
	public static function host_report_php_workers($v) {
		if (!is_array($v)) { return null; }
		$cpus = (is_string($v['cpus'] ?? null) && preg_match('/^[0-9]{1,4}(\.[0-9]{1,3})?$/', $v['cpus'])) ? $v['cpus'] : 'unknown';
		$pending = 'unknown';
		if (is_array($v['pg_pending_restart'] ?? null)) {
			$pending = array();
			foreach (array_slice(array_values($v['pg_pending_restart']), 0, self::HOST_REPORT_MAX_LIST) as $n) {
				$n = self::host_report_name($n);
				if ($n !== '') { $pending[] = $n; }
			}
		}
		return array(
			'version'            => (is_string($v['version'] ?? null) && preg_match('/^[0-9]{1,2}\.[0-9]{1,2}$/', $v['version'])) ? $v['version'] : 'unknown',
			'max_children'       => self::host_report_count($v['max_children'] ?? null),
			'source'             => in_array($v['source'] ?? null, array('plan', 'overridden', 'packaged'), true) ? $v['source'] : 'unknown',
			'budget_mb'          => self::host_report_count($v['budget_mb'] ?? null),
			'plan_source'        => in_array($v['plan_source'] ?? null, array('MemTotal', 'cgroup_limit', '--ram-mb'), true) ? $v['plan_source'] : 'unknown',
			'reserve_mb'         => self::host_report_count($v['reserve_mb'] ?? null),
			'cpus'               => $cpus,
			'non_site_rss_mb'    => ($v['non_site_rss_mb'] ?? null) === null ? null : self::host_report_count($v['non_site_rss_mb']),
			'pg_pending_restart' => $pending,
		);
	}

	/** A non-negative integer, or unknown. A JSON number arrives as int or float; a digit string counts too. */
	private static function host_report_count($v) {
		if (is_int($v) && $v >= 0) { return $v; }
		if (is_float($v) && $v >= 0 && $v == floor($v) && $v < PHP_INT_MAX) { return (int)$v; }
		if (is_string($v) && preg_match('/^[0-9]{1,18}$/', $v)) { return (int)$v; }
		return 'unknown';
	}

	/** {used_bytes, total_bytes}, each a count or unknown. */
	/** A disk pool's figures, the string none, or unknown. */
	/**
	 * An encrypted data root's state (host_report 1.19): "none", or what the
	 * node says of it, each field held to its shape. Public material only: the
	 * unlock identity's public half and the sealed break-glass box.
	 */
	public static function host_report_data_root_encryption($v) {
		if ($v === 'none') { return 'none'; }
		if (!is_array($v)) { return 'unknown'; }
		$b64 = function ($s, $len) { $s = (string)$s; return (preg_match('#^[A-Za-z0-9+/=]+$#', $s) && strlen($s) <= $len) ? $s : ''; };
		$identity = $b64($v['identity'] ?? '', 64);
		if ($identity !== '' && strlen((string)base64_decode($identity, true)) !== 32) { $identity = ''; }
		$holder = (string)($v['holder'] ?? '');
		return [
			'backing'               => in_array($v['backing'] ?? '', ['luks-file', 'luks-device'], true) ? $v['backing'] : 'unknown',
			'open'                  => ($v['open'] ?? null) === true,
			'opened_by'             => substr(preg_replace('#[^A-Za-z0-9 ,.:/-]#', '', (string)($v['opened_by'] ?? '')), 0, 200),
			'identity'              => $identity,
			'holder'                => preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?/?$#', $holder) ? rtrim($holder, '/') : '',
			'slot'                  => is_int($v['slot'] ?? null) && $v['slot'] >= 0 && $v['slot'] < 32 ? $v['slot'] : null,
			'recipient_fingerprint' => preg_match('/^[0-9a-f]{64}$/', (string)($v['recipient_fingerprint'] ?? '')) ? $v['recipient_fingerprint'] : '',
			// Who named that key (host_report 1.35): '' from an older report.
			'recipient_set_by'      => in_array($v['recipient_set_by'] ?? '', ['site', 'operator', 'install'], true) ? $v['recipient_set_by'] : '',
			'box_fingerprint'       => preg_match('/^[0-9a-f]{64}$/', (string)($v['box_fingerprint'] ?? '')) ? $v['box_fingerprint'] : '',
			'box_sealed'            => $b64($v['box_sealed'] ?? '', 4096),
			// An encryption or its undo running (D5), and how far.
			'reencrypt'             => in_array($v['reencrypt'] ?? '', ['encrypt', 'decrypt', 'reencrypt'], true) ? $v['reencrypt'] : '',
			'reencrypt_percent'     => preg_match('/^\d{1,3}(\.\d)?$/', (string)($v['reencrypt_percent'] ?? '')) ? (string)$v['reencrypt_percent'] : '',
			// "<epoch> <why>": a reboot an update asked for, held back (D4).
			'reboot_held'           => substr(preg_replace('#[^A-Za-z0-9 ,.:/()_-]#', '', (string)($v['reboot_held'] ?? '')), 0, 400),
		];
	}

	/**
	 * A data root stopped by hand (host_report 1.28, joinery_data_root.sh
	 * stop): {at: 'YYYY-MM-DD HH:MM:SS' UTC, services: [unit]}, or null while
	 * it is not stopped, the host declares no data root, or the report is
	 * older than the field. 'at' arrives from the agent as ISO 8601 UTC
	 * ('...T...Z') and is stored as 'YYYY-MM-DD HH:MM:SS'; both are read, so a
	 * stored report read back through here keeps its stop.
	 */
	public static function host_report_data_root_stopped($v) {
		if (!is_array($v) || !is_string($v['at'] ?? null)
				|| !preg_match('/^(\d{4}-\d{2}-\d{2})(?:T(\d{2}:\d{2}:\d{2})Z| (\d{2}:\d{2}:\d{2}))$/', $v['at'], $m)) {
			return null;
		}
		$services = array();
		foreach (array_slice(is_array($v['services'] ?? null) ? array_values($v['services']) : array(), 0, self::HOST_REPORT_MAX_LIST) as $u) {
			if (is_string($u) && preg_match('/^[a-z0-9@._-]{1,60}\.(service|socket|mount|target)$/', $u)) {
				$services[] = $u;
			}
		}
		return array('at' => $m[1] . ' ' . ($m[2] !== '' ? $m[2] : $m[3]), 'services' => $services);
	}

	/**
	 * The data root's own script (host_report 1.23): "none" where the host
	 * declares no data root, or {installed_version, release_version,
	 * consumers: [{unit, drop_in, installed}]}. installed_version is none
	 * where no copy is installed (a data root never encrypted). mountpoint
	 * (host_report 1.61) is one of DATA_ROOT_MOUNTPOINT_WORDS: how the data
	 * root's own mount point stands underneath it, none where the host timer
	 * has not looked this boot, unknown from an older report.
	 */
	const DATA_ROOT_MOUNTPOINT_WORDS = array('locked', 'mode-only', 'holds-files', 'failed', 'unreachable', 'none');

	public static function host_report_data_root_script($v) {
		if ($v === 'none') { return 'none'; }
		if (!is_array($v)) { return 'unknown'; }
		$version = function ($x, $missing) {
			if ($x === $missing) { return $missing; }
			return (is_string($x) && preg_match('/^[0-9]{1,4}(\.[0-9]{1,4}){0,3}$/', $x)) ? $x : 'unknown';
		};
		$consumers = [];
		foreach (array_slice(array_values(is_array($v['consumers'] ?? null) ? $v['consumers'] : []), 0, self::HOST_REPORT_MAX_LIST) as $c) {
			if (!is_array($c)) { continue; }
			$unit = self::host_report_name($c['unit'] ?? '');
			if (!preg_match('/^[a-z0-9@._-]{1,60}\.service$/', $unit)) { continue; }
			$consumers[] = ['unit' => $unit, 'drop_in' => ($c['drop_in'] ?? null) === true, 'installed' => ($c['installed'] ?? null) === true];
		}
		return [
			'installed_version' => $version($v['installed_version'] ?? null, 'none'),
			'release_version'   => $version($v['release_version'] ?? null, 'unknown'),
			'mountpoint'        => in_array($v['mountpoint'] ?? null, self::DATA_ROOT_MOUNTPOINT_WORDS, true) ? $v['mountpoint'] : 'unknown',
			'consumers'         => $consumers,
		];
	}

	/** A kernel boot id (a UUID), or unknown. */
	public static function boot_id($v) {
		return (is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v)) ? $v : 'unknown';
	}

	private static function host_report_disk_pool($v) {
		if ($v === 'none' || $v === 'not_mounted') { return $v; }
		if (!is_array($v)) { return 'unknown'; }
		$device = (string)($v['device'] ?? '');
		return self::host_report_gauge($v) + [
			'avail_bytes' => self::host_report_count($v['avail_bytes'] ?? null),
			'prjquota'    => ($v['prjquota'] ?? null) === true,
			// On a device (a Block Storage volume), which one (host_report 1.22).
			'device'      => preg_match('#^/dev/[A-Za-z0-9._/:-]{1,200}$#', $device) ? $device : '',
			// What the root disk keeps beside a server's data root (host_report 1.56); 0 where none is recorded.
			'root_keeps_bytes' => is_int($keeps = self::host_report_count($v['root_keeps_bytes'] ?? null)) ? $keeps : 0,
		];
	}

	private static function host_report_gauge($v) {
		$v = is_array($v) ? $v : [];
		return [
			'used_bytes'  => self::host_report_count($v['used_bytes'] ?? null),
			'total_bytes' => self::host_report_count($v['total_bytes'] ?? null),
		];
	}

	/**
	 * Process upload_backup result.
	 *
	 * The primitive invokes a shipped script, so what comes back is text rather
	 * than fields: the script prints contract lines the plane parses. Read those
	 * rather than the human sentence above them — the sentence is for a person
	 * reading the job, the lines are the interface.
	 */
	private static function process_upload_backup($job) {
		$output = $job->get('mjb_output') ?: '';

		// A script primitive's text arrives INSIDE the agent's JSON envelope, so
		// the contract lines are separated by escaped \n rather than real
		// newlines and a /m anchor matches none of them. Unwrap first, then
		// parse. Caught only by running it: the upload succeeded, both objects
		// landed, and the recorded result said uploaded=false.
		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && isset($data['output'])) {
			$output = (string)$data['output'];
		}

		$grab = function ($key) use ($output) {
			return preg_match('/^' . $key . '=(.+)$/m', $output, $m) ? trim($m[1]) : null;
		};

		$retries = [];
		if (preg_match_all('/^RETRY: (.+)$/m', $output, $m)) {
			$retries = array_map('trim', $m[1]);
		}

		// The envelope's own outcome. 'absent' and 'failed' are deliberately
		// different: absent means the node knew the key was not there and
		// uploaded the archive anyway, on an operator's override; failed means
		// the envelope upload was attempted, stopped, and NOTHING landed. The
		// envelope goes first precisely so a partial failure leaves an orphan
		// key rather than an archive nobody can open.
		$envelope = $grab('UPLOAD_ENVELOPE');

		$job->set('mjb_result', json_encode([
			'uploaded'          => $grab('UPLOAD_RESULT') === 'ok',
			'envelope'          => $envelope,
			'envelope_key'      => $grab('ENVELOPE_KEY'),
			// The one an operator has to be told about: the cloud copy exists
			// and cannot be decrypted from itself.
			'unrecoverable'     => ($envelope === 'absent'),
			'key'       => $grab('UPLOAD_KEY'),
			'bytes'     => ($v = $grab('UPLOAD_BYTES')) !== null ? (int)$v : null,
			'attempts'  => ($a = $grab('UPLOAD_ATTEMPTS')) !== null ? (int)$a : null,
			// Kept because a transfer that succeeded on the fourth attempt is a
			// working upload and a sick link, and only one of those is visible
			// from the green.
			'retries'   => $retries,
			'failure'   => preg_match('/^UPLOAD_FAIL: (.+)$/m', $output, $f) ? trim($f[1]) : null,
		]));
		$job->save();
	}

	/**
	 * Finalize a permanent node deletion once the host teardown is verified.
	 *
	 * Only a completed job whose output carries DECOMMISSION_VERIFIED (and NOT
	 * DECOMMISSION_FAILED_VERIFY) finalizes the record — the site is genuinely gone
	 * from the host. The verdict is composed on the host by the self-verifying
	 * remove_account.sh and travels inside the primitive's result envelope, so the
	 * envelope is unwrapped first (the known class of envelope bug). A failed,
	 * refused or unverified job leaves the node intact and enabled so the operator
	 * can retry; we never leave a half-deleted record pointing at a live site.
	 *
	 * THE JOB'S SUBJECT IS THE HOST'S NODE — the machine that ran the teardown —
	 * and the record to finalize is the VICTIM, carried in the job params
	 * (victim_node_id). The pre-primitive shape had the victim as subject; that is
	 * kept as the fallback so any old job row still finalizes correctly.
	 *
	 * The record is soft-deleted, not hard-deleted: the port reservation, the job
	 * history, and the backup-key escrow rows all survive (the escrow FK is SET NULL and
	 * soft-delete triggers no cascade), so the node's offsite backups stay recoverable.
	 */
	private static function process_decommission_node($job) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));

		$output = (string)($job->get('mjb_output') ?: '');
		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && isset($data['output'])) {
			$output = (string)$data['output'];
		}
		$status = (string)$job->get('mjb_status');
		$verified = strpos($output, 'DECOMMISSION_VERIFIED') !== false
			&& strpos($output, 'DECOMMISSION_FAILED_VERIFY') === false;

		$params = $job->get('mjb_parameters');
		if (is_string($params)) { $params = json_decode($params, true); }
		$victim_id = (int)(is_array($params) ? ($params['victim_node_id'] ?? 0) : 0);

		if ($status === 'completed' && $verified) {
			$soft_deleted = false;
			$also = [];
			$node_id = $victim_id;
			if (!$node_id) {
				// Legacy shape: pre-primitive jobs carried the victim as the
				// SUBJECT. The fallback applies only when the subject actually
				// looks like a site (container name or web root) — a job whose
				// subject is a HOST node and whose params name no victim is a
				// build defect, and finalizing the host's record for it is the
				// one wrong answer.
				$subject = new ManagedNode($job->get('mjb_mgn_managed_node_id'), TRUE);
				if ($subject->key && (trim((string)$subject->get('mgn_container_name')) !== ''
						|| trim((string)$subject->get('mgn_web_root')) !== '')) {
					$node_id = $subject->key;
				}
			}
			if ($node_id) {
				$node = new ManagedNode($node_id, TRUE);
				if ($node->key && JobCommandBuilder::decommission_is_moved($node)) {
					// The old machine of a switch-over is already removed from
					// the dashboard; what changed is that its container is gone.
					self::record_moved_check($node, 'absent',
						'Its container was removed from the host (job ' . (int)$job->key . ').');
				}
				if ($node->key && !$node->get('mgn_delete_time')
						&& (string)(is_array($params) ? ($params['held_removal'] ?? '') : '') === '1') {
					// A held customer site: its mail account and suspension go
					// while its records are still live (HostedHeldRemoval).
					$also = HostedHeldRemoval::finish($node);
				}
				if ($node->key) {
					// The fact Remove Permanently waits for: the host saw the container gone.
					$node->set('mgn_site_removed_time', gmdate('Y-m-d H:i:s'));
					if (!$node->get('mgn_delete_time')) {
						$node->soft_delete();
						$soft_deleted = true;
						$also = array_merge($also, $node->removal_notes());
					} else {
						$node->save();
					}
				}
			}
			$job->set('mjb_result', json_encode([
				'status' => 'completed',
				'decommissioned' => true,
				'node_soft_deleted' => $soft_deleted,
				'also' => $also,
			]));
			$job->save();
			return;
		}

		$note = $status !== 'completed'
			? 'Host teardown did not complete; node left intact.'
			: 'Teardown ran but the site could not be verified gone; node left intact.';
		$job->set('mjb_result', json_encode([
			'status' => $status,
			'decommissioned' => false,
			'note' => $note,
		]));
		$job->save();
	}

	/** What moved_site_check may report (see moved_site.go on the agent). */
	const MOVED_CHECK_STATES = ['moved', 'here', 'unsure', 'absent'];

	/**
	 * moved_site_check: the host's answer to "does the old machine of this
	 * switch-over still hold its domain?", folded onto that machine's row.
	 * A job that could not run records 'failed' with its reason, so the page
	 * says why it does not know rather than showing an older answer as current.
	 */
	private static function process_moved_site_check($job) {
		$params = $job->get('mjb_parameters');
		if (is_string($params)) { $params = json_decode($params, true); }
		$victim_id = (int)(is_array($params) ? ($params['victim_node_id'] ?? 0) : 0);

		$data = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$state = ((string)$job->get('mjb_status') === 'completed' && is_array($data)) ? (string)($data['state'] ?? '') : '';
		if (in_array($state, self::MOVED_CHECK_STATES, true)) {
			$detail = (string)($data['detail'] ?? '');
			$names = array_values(array_filter((array)($data['names'] ?? []), function ($n) {
				return is_string($n) && preg_match('/^[a-z0-9.-]{1,253}$/', $n);
			}));
		} else {
			$state = 'failed';
			$detail = trim((string)$job->get('mjb_error_message')) ?: 'The check did not finish.';
			$names = [];
		}
		$result = ['state' => $state, 'detail' => '', 'names' => $names];
		// Since when the host holds the container stopped; '' when it does not.
		// An agent that does not say leaves it out.
		if ($state !== 'failed' && is_string($data['held_since'] ?? null)) {
			$result['held_since'] = preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $data['held_since']) ? $data['held_since'] : '';
		}
		$detail = substr(preg_replace('/[\x00-\x1f]/', ' ', $detail), 0, 500);
		$result['detail'] = $detail;

		if ($victim_id) {
			try {
				$node = new ManagedNode($victim_id, TRUE);
				if ($node->key) {
					self::record_moved_check($node, $state, $detail);
				}
			} catch (Exception $e) {
				// The row is gone; the job keeps the answer.
			}
		}
		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * moved_site_reach: the probe is on the new server of a switch-over;
	 * MovedSiteCheck fetches it over the domain and folds the answer onto the
	 * old machine's row.
	 */
	private static function process_moved_site_reach($job) {
		// The agent's result and a page poll often fold the same job at the
		// same moment. Folding has side effects (a fetch, a clear job), so
		// whoever claims the empty result runs it; the other returns.
		$db = DbConnector::get_instance()->get_db_link();
		$claim = $db->prepare("UPDATE mjb_management_jobs SET mjb_result = ?
			WHERE mjb_management_job_id = ? AND mjb_result IS NULL");
		$claim->execute([json_encode(['state' => 'checking']), (int)$job->key]);
		if ($claim->rowCount() === 0) {
			$job->load();
			return;
		}
		$job->set('mjb_result', json_encode(MovedSiteCheck::finish_reach($job)));
		$job->save();
	}

	private static function record_moved_check($node, string $state, string $detail): void {
		$node->set('mgn_moved_check_state', $state);
		$node->set('mgn_moved_check_detail', $detail);
		$node->set('mgn_moved_check_time', gmdate('Y-m-d H:i:s'));
		$node->save();
	}

	/**
	 * Read what the plugin-installer runner actually did.
	 *
	 * The runner is deliberately fail-safe: it exits 0 whether it ran every
	 * installer or none of them, because it also runs at container start and a
	 * broken plugin installer must never stop a site from booting. That is the
	 * right call there and a lie here — the exit code is all the job has, so
	 * "run the installers" came back green on nodes where nothing ran at all,
	 * and the builder's own docblock told operators to read the output instead
	 * of trusting the colour. This makes the colour worth trusting.
	 *
	 * Three things it says, in its own vocabulary:
	 *   "<name>: ok"                    an installer ran and succeeded
	 *   "WARNING - ... failed"          an installer ran and failed
	 *   "... - skipping" / "- refused"  an installer that should have run did not
	 *
	 * A missing declared extension is reported separately: it degrades a plugin
	 * without stopping its installer, so it is worth surfacing and not worth
	 * failing the job over. "no active plugins - nothing to run" is a complete,
	 * successful answer and stays green.
	 */
	private static function process_run_plugin_installers($job) {
		$output = (string)($job->get('mjb_output') ?: '');

		// Script primitives return their text inside the agent's JSON envelope,
		// where the lines are separated by escaped \n that no /m anchor matches.
		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && isset($data['output'])) {
			$output = (string)$data['output'];
		}

		$failures = [];
		$warnings = [];
		$ran      = [];

		if (preg_match_all('/^(?:core|plugin) installers: WARNING - (.+)$/m', $output, $m)) {
			foreach ($m[1] as $line) {
				$line = trim($line);
				// The extension installer's own warning; every other WARNING the
				// runner emits is an installer that failed.
				if (strpos($line, 'could not install ') === 0) {
					$warnings[] = $line;
				} else {
					$failures[] = $line;
				}
			}
		}
		if (preg_match_all('/^(?:core|plugin) installers: (.+ - (?:skipping|refused))$/m', $output, $m)) {
			foreach ($m[1] as $line) {
				$failures[] = trim($line);
			}
		}
		// The host's data root is declared and not mounted: the runner ran
		// nothing, and says why (specs/one_data_root.md D3).
		if (preg_match_all('/^host installers: (the data root is not ready .+)$/m', $output, $m)) {
			foreach ($m[1] as $line) {
				$failures[] = trim($line);
			}
		}
		if (preg_match_all('/^(?:core|plugin) installers: (.+): ok$/m', $output, $m)) {
			foreach ($m[1] as $name) {
				$ran[] = trim($name);
			}
		}

		$nothing_to_run = (strpos($output, 'no active plugins - nothing to run') !== false);

		// A run that printed nothing is not a run that went well. The runner
		// narrates every path it takes, including the ones where it does nothing,
		// so silence means the output never reached us — and a green job whose
		// output we do not have is the exact thing this handler exists to stop.
		$silent = (trim($output) === '');
		if ($silent) {
			$failures[] = 'the runner produced no output, so nothing about this run can be confirmed';
		}

		$result = [
			'installers_run' => $ran,
			'failures'       => $failures,
			'warnings'       => $warnings,
			'nothing_to_run' => $nothing_to_run,
		];

		if ($failures && $job->get('mjb_status') === 'completed') {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message',
				count($failures) . ' installer step'
				. (count($failures) === 1 ? '' : 's')
				. ' did not complete: ' . implode('; ', array_slice($failures, 0, 3)));
		}

		$job->set('mjb_result', json_encode($result));
		$job->save();
	}

	/**
	 * A host_converge job: host_housekeeping.sh, run through the host runner's
	 * single-installer mode. Read the way process_run_plugin_installers reads
	 * the full run, and for the same reason: the runner exits 0 on every path,
	 * including the ones where nothing ran, so the transcript is the only
	 * verdict there is.
	 *
	 * Green is one line: "core installers: host_housekeeping.sh: ok". On a
	 * container node the installer prints that fail2ban is the host's and
	 * does nothing, and that is a complete, green answer — the machine in
	 * front of the container runs its own housekeeping.
	 *
	 * Red is everything else the runner can say instead, each with its reason
	 * kept: the installer failed (WARNING), was missing (skipping), was refused
	 * as untrusted (installer refused: ... owned by ... mode ...), the runner
	 * could not take or open its lock (another run holds the lock / refusing
	 * to run unlocked), the runner refused the mode itself (--only ... refused,
	 * exit 2, which the channel has already failed), or it said nothing at all.
	 *
	 * A run that completed queues one host_report for the node, so the Host
	 * card shows the machine after the run rather than before it. One: a
	 * report already pending or running for the node is left to answer.
	 */
	private static function process_host_converge($job) {
		$output = (string)($job->get('mjb_output') ?: '');

		// Script primitives return their text inside the agent's JSON envelope,
		// where the lines are separated by escaped \n that no /m anchor matches.
		$data = self::extract_api_envelope_data($output);
		if (is_array($data) && isset($data['output'])) {
			$output = (string)$data['output'];
		}

		$failures = [];
		$ran      = (bool)preg_match('/^core installers: host_housekeeping\.sh: ok$/m', $output);

		if (preg_match_all('/^core installers: WARNING - (.+)$/m', $output, $m)) {
			foreach ($m[1] as $line) {
				$failures[] = trim($line);
			}
		}
		if (preg_match_all('/^core installers: (.+ - skipping)$/m', $output, $m)) {
			foreach ($m[1] as $line) {
				$failures[] = trim($line);
			}
		}
		if (preg_match_all('/^installer refused: (.+)$/m', $output, $m)) {
			foreach ($m[1] as $line) {
				$failures[] = 'installer refused: ' . trim($line);
			}
		}
		if (preg_match_all('/^host installers: (another run holds the lock .+|cannot open .+ - refusing to run unlocked|--only=.+ - refused|--only and --when-changed .+ - refused|the data root is not ready .+)$/m', $output, $m)) {
			foreach ($m[1] as $line) {
				$failures[] = trim($line);
			}
		}
		if (preg_match_all('/^plugin installers: (_tree_trust\.sh missing .+)$/m', $output, $m)) {
			foreach ($m[1] as $line) {
				$failures[] = trim($line);
			}
		}

		// The runner narrates every path it takes, including the ones where it
		// does nothing, so silence means the output never reached us — and a
		// green job whose output we do not have is the thing this handler
		// exists to stop.
		if (trim($output) === '') {
			$failures[] = 'the runner produced no output, so nothing about this run can be confirmed';
		} elseif (!$ran && !$failures) {
			$failures[] = 'the transcript never says host_housekeeping.sh: ok, and gives no reason';
		}

		$result = [
			'ran'      => $ran,
			'failures' => $failures,
		];

		if ($failures && $job->get('mjb_status') === 'completed') {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message',
				'host housekeeping did not complete: ' . implode('; ', array_slice($failures, 0, 3)));
		}

		$job->set('mjb_result', json_encode($result));
		$job->save();

		// The machine after the run. Queued rather than read inline because
		// reading it means running a script on the node, which is a job, not a
		// page render; and once, because a report already on its way will
		// describe the same machine.
		$node_id = $job->get('mjb_mgn_managed_node_id');
		if ($job->get('mjb_status') === 'completed' && $node_id) {
			try {
				$node = new ManagedNode($node_id, TRUE);
				if (JobCommandBuilder::has_primitive($node, 'host_report')
						&& !ManagementJob::activeOrRecentForNode($node->key, 'host_report', 0)) {
					$built = JobCommandBuilder::build_host_report($node);
					ManagementJob::createFromBuild($node->key, 'host_report', $built, null,
						$job->get('mjb_created_by'));
				}
			} catch (Exception $e) {
				// Not being able to ask for the report is not a reason to fail
				// the housekeeping run that just completed.
			}
		}
	}

	/**
	 * follow_plane_upgrade_source: the node's answer (previous, upgrade_source,
	 * changed, offered) says where its site takes releases from now. That host
	 * goes into the settings its last status check reported, which is what
	 * reported_upgrade_source() reads; a refusal is the job's status and
	 * changes nothing.
	 */
	private static function process_follow_plane_upgrade_source($job) {
		if ((string)$job->get('mjb_status') !== 'completed' || !$job->get('mjb_mgn_managed_node_id')) {
			return;
		}
		$answer = self::extract_api_envelope_data($job->get('mjb_output') ?: '');
		$host = (string)parse_url((string)(is_array($answer) ? ($answer['upgrade_source'] ?? '') : ''), PHP_URL_HOST);
		$host = (string)(self::status_settings(array('upgrade_source' => $host), null)['upgrade_source'] ?? '');
		if ($host === '') {
			return;
		}
		try {
			$node = new ManagedNode((int)$job->get('mjb_mgn_managed_node_id'), TRUE);
		} catch (Exception $e) {
			return;
		}
		$data = $node->get('mgn_last_status_data');
		$data = is_string($data) ? json_decode($data, true) : $data;
		// With no status yet there is nothing to correct; the first check says it.
		if (!is_array($data) || !is_array($data['settings'] ?? null)) {
			return;
		}
		$data['settings']['upgrade_source'] = $host;
		$node->set('mgn_last_status_data', json_encode($data));
		$node->save();
	}

	/**
	 * restart_agent: intentionally thin.
	 *
	 * It is here so processable_types() lists restart_agent deliberately rather
	 * than by omission — without a handler the dashboard sweep skips the type
	 * entirely and a terminal restart job keeps mjb_result NULL forever, which is
	 * how the sweep re-processes a job on every render.
	 *
	 * There is nothing to fold beyond that. The node's answer to "restart" is the
	 * job's own terminal status: it restarts only when it can prove something will
	 * start it again, and when it will not, it REFUSES — which the channel records
	 * as a refusal on the job, not as text in the output for anyone to parse. So
	 * process()'s backstop recording the status is the whole result, and inventing
	 * a richer one here would mean asserting something the output does not say.
	 */
	private static function process_restart_agent($job) {
		// Deliberately empty: see the docblock. The backstop in process() records
		// the terminal status, which is the entire fact this job produces.
	}

	/**
	 * build_own_agent: intentionally thin, as restart_agent is and for its
	 * reason. What the agent built and installed is the job's own output, read
	 * by a person on the job's page; the version it then runs arrives with its
	 * next poll, like any agent's.
	 */
	private static function process_build_own_agent($job) {
		// Deliberately empty: see the docblock.
	}

	/**
	 * Format bytes into human-readable size. Public so the Host card shows a
	 * report's byte figures the way the backup listing shows a file's.
	 */
	public static function format_size($bytes) {
		if ($bytes >= 1073741824) return round($bytes / 1073741824, 1) . 'G';
		if ($bytes >= 1048576) return round($bytes / 1048576, 1) . 'M';
		if ($bytes >= 1024) return round($bytes / 1024, 1) . 'K';
		return $bytes . 'B';
	}
}
?>
