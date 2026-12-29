<?php
/**
 * ManagedNode - A remote Joinery server or container managed by the management node.
 *
 * @version 1.100 - moved_address(): the address a site's own machine reports now when the recorded one is not its any
 *                more; address_is_anothers(): whether this management node knows an address as another machine's
 * @version 1.99 - mgn_agent_update_since: since when the node's agent has been trying to take an update
 * @version 1.98 - while an API key is stored, where it is sent changes only at the key's level (authenticate_columns)
 * @version 1.97.1 - a slug is judged among live nodes only: a hidden node whose name a newer one took can still be saved
 * @version 1.97 - whether a site's hosting still bills is asked of the line that pays for it now, which a plan change moves
 * @version 1.96 - mgn_backups_resumed_time: when backups of this node last became possible again
 * @version 1.95 - probe_joinery_version() is gone: the node's agent reports the release at every check-in
 * @version 1.94 - quiet_in_site_copy(): the dormant copy, a source switching over, the server left behind
 * @version 1.93 - agent_connection(): the agent's state in words, which is Not connected without a pairing however
 *                recent its last check-in; agent_being_deleted()
 * @version 1.92 - mgn_agent_left_unasked and agent_left_unasked(): the agent's goodbye was not one this management
 *                 node asked for, and no person has said it was theirs (plane:agent_left_unasked)
 * @version 1.91 - mgn_hosted_at_stated_time: when a person chose Hosted at (CloudAccounts::hosted_at_known())
 * @version 1.90 - mgn_agent_root_access is gone: no root password is kept (specs/remove_emergency_root_access.md)
 * @version 1.89 - removing a host's own machine removes its emptied host record even when the machine was not placed on it
 * @version 1.88 - the folder rule reads the Joinery checks: a node with them off can never back up
 *                (FleetBackupPolicy::is_eligible), agent or not, so it is given no folder; switching them on gives one
 * @version 1.87 - is_watched_only(): a node only watched from outside is given no backup storage space;
 *                one is opened when an agent joins it
 * @version 1.86 - adopt_reported_site_domain(): the first address a joined node reports turns its uptime
 *                monitoring on, so a joined site that stops answering opens an incident
 * @version 1.85 - site_domain_refusal() shared by the empty-address fill and the node page's Update the address;
 *                reported_site_domain_mismatch(): the agent's domain when it differs from the address on record
 * @version 1.84 - mgn_setup_progress: the site's setup wizard progress as its agent last reported it
 * @version 1.82 - mgn_auto_reboot: when the Reboot When Quiet task may reboot the machine (specs/automatic_reboot_when_quiet.md WP4)
 * @version 1.81 - mgn_uptime_down_answered: whether a down site's machine answered at all
 * @version 1.80 - self_node() and is_self() match this site's address on either scheme and in any letter case
 *                (package_fixes_automatic.md B1, reviewer2 B17)
 * @version 1.79 - holds_site_address(): a row with no agent key that was let go or whose agent left holds its site address against nobody (adopt_reported_site_domain, ManagedSiteDraft::serves_already)
 * @version 1.78 - mgn_owner_usr_user_id: the account a server its owner added is listed under (JoinedServers)
 * @version 1.77 - hosting_billing_refusal(): a site whose hosting subscription still bills is not hidden or removed (hosting_after_purchase B10); reads the paying line through CustomerCloudProvision::local_order_item(), never another store's id (hosting_after_purchase B11)
 * @version 1.76 - prepare() lets an empty SSH user through to the column's default (root): a node made
 *                 without one (agent join, site copy, provisioning) logged a model-rule refusal on every save
 * @version 1.75 - prepare() refuses an SSH user that is not a plain account name and a host that is not a
 *                 hostname or IP address: both reach ssh as user@host, and a leading dash is an ssh option
 *                 (specs/shell_command_audit.md U2); is_ssh_user() / is_ssh_host() are the one definition
 * @version 1.74 - mgn_agent_unseal_daemon: the site's unseal daemon in one word as the agent last reported it at poll
 *                (specs/unseal_daemon.md WP3); a degraded one is an incident (IncidentSourceUnsealDaemon)
 * @version 1.73 - mgn_agent_quiet_time means a node this plane is deleting; no agent says it is switched off
 * @version 1.72 - mgn_never_do / mgn_never_do_time: the never-do check's baseline, the items it holds unexplained
 *                 and when the machine last answered (NeverDoCheck)
 * @version 1.71 - mgn_agent_kem_public_key and mgn_agent_kem_signature: the node's own X-Wing key, signed by its agent key
 * @version 1.70 - mgn_backup_recovery_public_key is text: an X-Wing recovery key is 1624 base64 characters
 * @version 1.69 - mgn_agent_test_build also marks the site copy live test's nodes (SiteCopyLiveRun): the test cloud's
 *                cleanup takes them with their servers when a run is killed before its teardown
 * @version 1.68 - mgn_api_secret_key is stored sealed (API_SECRET_LOCATOR): api_secret_key() opens it,
 *                 set_api_secret_key() seals it
 * @version 1.67 - mgn_agent_root_access: the owner's emergency root access answer as the node last reported it at
 *                 poll (on|off), shown to the holder of a kept root password (specs/implemented/beta_break_glass_root_access.md 5.1)
 * @version 1.67 - mgn_rollout_order: a node's place in a rollout; mgn_rollout_first is no longer read
 * @version 1.66 - mgn_addresses: the machine's own addresses, IPv4 and IPv6, as its agent last reported them (its
 *                 join, or an escrow state post), for the edge-versus-origin probe to time each one
 *                 (specs/slow_request_diagnosis_words.md WP4)
 * @version 1.66 - reported_upgrade_source(), source_elsewhere(): where a node says it takes releases from
 * @version 1.65 - mgn_rollout_first: Deploy to all managed nodes tests a release on the nodes marked so first
 * @version 1.64 - adopt_reported_container() places a container node named before placement existed, with no live
 *                placement, on the record for its address (fleet_security_patching B26)
 * @version 1.63 - hiding a container site keeps its server on record on its Docker host's node (an adopted record is
 *                a whole machine, so on the site's it was refused and hiding failed); soft_delete() is one transaction
 * @version 1.62 - mgn_agent_test_build: the node runs a live-proof test build, trusting only its run's throwaway key,
 *                and is offered none of this plane's agents or bundles (fleet_security_patching WP7, Q8)
 * @version 1.61 - mgn_agent_left_time / mgn_agent_left_to and agent_moved_away(): the node's agent said goodbye,
 *                and to which management node it moved; nothing here reaches the machine after that
 * @version 1.60 - mgn_backup_recovery_public_key: a proven recovery key's public half (specs/site_copy_final_test.md E1)
 * @version 1.59 - a host whose agent this node was is retired even with Enable automated provisioning checked
 *                (ManagedHost 1.7; owner 2026-10-16)
 * @version 1.58 - removing a node for good also retires the host records it was the agent of, and its own
 *                placement, once nothing is left on them (ManagedHost::retire_if_empty): a host's agent is linked
 *                from the host's side, so its record stayed with no agent and was offered in every Copy tab's
 *                host list (site_container_engine B34)
 * @version 1.57 - hiding keeps the node's cloud server recorded: the order's provisioning record still goes, and an
 *                 adopted record of the same server is left in its place (keep_server_link()), so Restore to Dashboard
 *                 finds escrow Tier 2, reverse DNS and an address swap as they were; an adopted record is kept as it
 *                 is (B71). Remove Permanently lets both go, as before
 * @version 1.56 - removing a node permanently gives up the data root keys this holder kept for its machine
 *                 (DataRootEscrowSync::let_go): no longer managed here, it is no longer opened from here (B69).
 *                 Hiding it keeps them, as it keeps every record, so Restore to Dashboard finds it as it was
 * @version 1.55 - mgn_alerts / sends_alerts(): whether this node's incidents notify anyone; a box in our test
 *                cloud account does not unless someone turns its alerts on
 * @version 1.54 - probe_joinery_version(): the release the node's site says it runs, read now
 * @version 1.53 - mgn_uptime_locked_since: an encrypted data root answering locked
 * @version 1.52 - soft_delete() retires an emptied Docker host record; undelete() places a container site back on one
 * @version 1.51 - adopt_reported_container(): a node whose agent says it runs in a container is named and placed as one
 * @version 1.50 - mgn_cloud_account is where the node is hosted (CloudAccounts::HOSTED_AT); mgn_site_removed_time, when
 *                its host verified the site's container gone; undelete() (Restore to Dashboard) gives back the
 *                space its removal drained; remove_permanently(); mgn_copy_of_node_id is registered for deletion
 * @version 1.49 - mgn_cloud_account: which cloud account a machine not placed on a host is in; stamped when first saved
 * @version 1.48 - removing a node drains its active storage space: it takes no new backups and keeps what it holds
 * @version 1.47 - mgn_agent_bundle_state: a siteless machine's verdict on the support bundle on offer
 * @version 1.46 - mgn_bkt_backup_target_id is gone: a node's backups go to its active storage space
 *                (backup_space(), open_default_backup_space()) (specs/storage_targets.md WP4)
 * @version 1.45 - assign_default_backup_target(): a new node is given the target Where new backups go names
 * @version 1.44 - mgn_agent_update_state / mgn_agent_update_offered: where the agent's own self-update
 *                 stands, as it reported on its last poll (spec release_transparency, O7)
 * @version 1.43 - is_fixture_name(): a node a test made, which the scheduled incident pass leaves alone; outside a
 *                 test process no node is created or renamed with that name (the harness reclaims such rows)
 * @version 1.42 - install state 'held' (Held stopped) and fold_container_holds(): a container site held stopped
 *                 on its host is left alone by automation, as its host's report says (multi_tenant_docker_hosts WP7)
 * @version 1.41 - unpublished_file also covers a file in this management node's checkout the web server cannot write
 * @version 1.40 - mgn_moved_reach_*: whether the old machine of a switch-over's domain reaches the new server,
 *                 as this management node last proved it
 * @version 1.39 - mgn_mtr_machine_transfer_id: the cloud machine the node runs on, as the daily transfer read
 *                matched it (specs/node_outbound_and_transfer.md WP1)
 * @version 1.39 - mgn_script_trust_files: the deployment files the node reported as differing from its release
 * @version 1.38 - mgn_script_trust may read unpublished_file (this management node's own commit, not yet published)
 * @version 1.37 - mgn_moved_check_*: where the old machine of a switch-over's domain goes, as its host last
 *                 checked (moved_site_check), shown beside its site
 * @version 1.36 - removing a node, either way, cancels its unfinished jobs (withdraw_open_jobs): its agent is
 *                 refused once the node is gone, so nothing else would ever end them
 * @version 1.35 - mgn_backup_verify_recovery_fpr: the recovery key on record when this node's last verify was
 *                 sent, so the first backup under a rotated key is verified without waiting for the interval
 * @version 1.34 - permanent_delete() takes the incident pass's lock, so a pass never opens an incident on
 *                 a node being deleted under it (site_copy.md B41)
 * @version 1.33 - valid_site_domain() and adopt_reported_site_domain(): a status check fills an empty
 *                mgn_site_url from the domain the node's agent reports (site_copy.md B38)
 * @version 1.32 - the reports_failed_units, reports_failed_backup and reports_failing_recipe options are gone with
 *                the fleet banners that used them (incident_triage.md WP3)
 * @version 1.31 - mgn_cert_problem: the served certificate's current problem, read by the certificate incident;
 *                mgn_cert_alerted_ts retired with the certificate mail (incident_triage.md WP3)
 * @version 1.30 - mgn_uptime_down_reason: what the check saw while a site is down (incident_triage.md WP2)
 * @version 1.29 - mgn_copy_of_node_id and backup_node_of(): a dormant copy reads its source's backup storage, so
 *                the chain download builders serve a copy without learning that copies exist (site_copy.md WP4)
 * @version 1.28 - is_operational() and INSTALL_STATES: every install state (installing, install_failed,
 *                and the site copy's copy, switching and retired) is a node no automation acts on; one list,
 *                asked by the fleet backups, rollouts, pruning, uptime checks and notices (site_copy.md WP5)
 * @version 1.27 - soft_delete() releases the site's records: its provisioning record and hosted trial go,
 *                a domain still being bought or wired up is parked for a person, and a subscription still
 *                billing is named (release_site_records(), removal_notes())
 * @version 1.26 - valid_web_root() and adopt_reported_web_root(): a web root the node's agent reports fills
 *                an empty mgn_web_root and never replaces a set one; a mismatch is logged
 * @version 1.25 - mgn_backup_keep_days: the site's own retention window, reported by its backup runs
 * @version 1.24 - MultiManagedNode option reports_failed_backup: the nodes whose last scheduled
 *                (manager-profile) backup is recorded as failed
 * @version 1.23 - mgn_agent_server_manager: whether Server Manager is active on the node as its agent
 *                last reported at poll (active|inactive); is_management_node() reads it first, the
 *                check_status blob second, because nothing runs check_status routinely
 * @version 1.22 - is_management_node(): the node's own report that Server Manager is active there
 *                (check_status server_manager_active), which is what makes it a node that publishes
 * @version 1.21 - mgn_agent_log_access: the owner's log-access switch as the node last reported it at
 *                poll (on|off), so the Logs action can show the reason before a job is queued
 *                (specs/agent_log_access.md §1)
 * @version 1.20 - MultiManagedNode option reports_failing_recipe: the nodes whose stored recipe list
 *                 says a recipe's check last failed (an entry ending :fail), answered by the database
 * @version 1.19 - MultiManagedNode option reports_failed_units: the nodes whose latest host report
 *                 names a failed unit, answered by the database from the stored JSON
 * @version 1.18 - hosts_site(): whether this node has a Joinery site to ask about. A host node in
 *                 machine posture (the Docker host, a bare box) has none, and every question that
 *                 only a site can answer — its recovery key first — is not put to it
 * @version 1.17 - mgn_agent_recipes: the recipes the node's agent runs on its own clock, each with its
 *                 mode (name:report-only or name:armed), as the agent reported them at its last poll;
 *                 empty for an agent before 1.27.0, which runs none. The plane is told, never tells
 * @version 1.16 - mgn_last_host_report / mgn_last_host_report_time: the machine as the host_report
 *                 observe word last described it (units, jails, sshd posture, an SSH auth-failure
 *                 count, disk, memory, reboot-required, unattended-upgrades), its own column and not
 *                 folded into mgn_last_status_data: the two shapes stay apart (agent_tier1_recipes Q2)
 * @version 1.15 - mgn_backup_verify_time / _level / _outcome / _message: when this node last proved
 *                 one of its backups restorable, stamped from the verify_backup job result and the
 *                 status report; mgn_backup_shelf_problem: what the fleet pass's backup storage check found
 *                 wrong with a backup in backup storage, empty when every backup is whole
 * @version 1.14 - managed_by(): which management node this site's own agent is connected to, from the
 *                 agent_join_state setting; a plane that is another plane's node publishes from there
 * @version 1.13 - self_node(): the management node's record of itself, found by its own site URL.
 *                 The plane pairs to itself so its own work (publishing) is a job of its own agent.
 * @version 1.12 - mgn_script_trust and its companions: whether the node can verify its own scripts,
 *                  recorded on the node instead of being left to be read off individual job failures
 * @version 1.11 - mgn_agent_primitives and mgn_agent_bundle_version: the node reports what it can
 *                 do and which signed script tree it holds, on every claim. A version number is a
 *                 guess about vocabulary; the machine's own list is not
 * @version 1.10 - mgn_allow_console removed: the Console tab it gated is retired (A1). The physical
 *                 column lingers as the pairing-token columns do — nothing reads it, and dropping a
 *                 column is not something a field-spec removal does
 * @version 1.9 - mgn_agent_quiet_time: a node says it is going quiet when its agent is switched
 *                off, so deliberate silence reads differently from a node that broke
 * @version 1.8 - mgn_agent_channel_enabled removed: a connected agent is routed to
 *                unconditionally (hard cutover, owner-set)
 * @version 1.7 - pairing-token columns removed: enrollment is a node-initiated join with no shared
 *                secret (Phase 1.5, A6); pending requests live in ajr_agent_join_requests
 * @version 1.6 - agent channel: node-generated public key (a verifier, never a credential), one-time
 *                pairing token hash + expiry, paired/last-poll stamps, per-node cutover flag
 * @version 1.6 - mgn_backup_shelf_bytes: what the node's backup storage holds, summed from the listing the
 *                retention pass already takes
 * @version 1.5 - mgn_backup_shelf_checked_time / mgn_backup_shelf_newest_time: the bucket's own
 *                testimony about the fleet-backup storage, so a node claiming success while nothing
 *                lands is catchable
 * @version 1.4 - mgn_allow_console: per-node opt-in for the node detail Console tab
 * @version 1.3.4
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class ManagedNodeException extends SystemBaseException {}

class ManagedNode extends SystemBase {
	public static $prefix = 'mgn';
	public static $tablename = 'mgn_managed_nodes';
	public static $access_class = 'config';
	public static $pkey_column = 'mgn_managed_node_id';

	public static $json_vars = array('mgn_last_status_data', 'mgn_backup_policy', 'mgn_last_host_report', 'mgn_cert_problem', 'mgn_never_do');

	protected static $foreign_key_actions = [
		'mgn_mgh_managed_host_id' => ['action' => 'null'],
		'mgn_mtr_machine_transfer_id' => ['action' => 'null'],
		// A copy outlives its source removed for good; it just stops naming it.
		'mgn_copy_of_node_id' => ['action' => 'null', 'source_table' => 'mgn_managed_nodes'],
		// A server its owner added stays managed when their account is removed; it is then nobody's on Your Sites.
		'mgn_owner_usr_user_id' => ['action' => 'null', 'source_table' => 'usr_users'],
	];

	public static $test_fixture = array('formats' => array('mgn_host' => 'domain', 'mgn_ssh_user' => 'slug'));

	public static $field_specifications = array(
		'mgn_managed_node_id'                  => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'mgn_name'                => array('type'=>'varchar(100)', 'required'=>true, 'is_nullable'=>false),
		'mgn_slug'                => array('type'=>'varchar(50)', 'required'=>true, 'is_nullable'=>false, 'unique'=>true),
		'mgn_host'                => array('type'=>'varchar(255)', 'required'=>true, 'is_nullable'=>false),
		'mgn_ssh_user'            => array('type'=>'varchar(50)', 'is_nullable'=>false, 'default'=>'root'),
		'mgn_ssh_key_path'        => array('type'=>'varchar(500)'),
		'mgn_ssh_port'            => array('type'=>'int4', 'default'=>'22'),
		'mgn_container_name'      => array('type'=>'varchar(100)'),
		'mgn_container_user'      => array('type'=>'varchar(50)'),
		'mgn_web_root'            => array('type'=>'varchar(500)'),
		'mgn_site_url'            => array('type'=>'varchar(500)'),
		'mgn_health_check_url'    => array('type'=>'varchar(500)'),
		'mgn_joinery_version'     => array('type'=>'varchar(20)'),
		'mgn_last_status_check'   => array('type'=>'timestamp(6)'),
		'mgn_last_status_data'    => array('type'=>'jsonb'),
		// The machine's own global addresses, IPv4 and IPv6, as a JSON list:
		// what its agent reported at its join and in each escrow state post
		// (container bridges already dropped there). A probe target, never a
		// trust decision. A node with no escrow keeps its join-time list.
		'mgn_addresses'           => array('type'=>'text'),
		// The machine, as the host_report observe word last described it, and
		// when. Untrusted input from the node: JobResultProcessor caps every
		// field on intake and the Host card escapes every field on render.
		// Deliberately NOT part of mgn_last_status_data — check_status is the
		// site, host_report is the machine, and the shapes stay apart.
		'mgn_last_host_report'      => array('type'=>'jsonb'),
		'mgn_last_host_report_time' => array('type'=>'timestamp(6)'),
		// The never-do check (NeverDoCheck): the machine's expected lists, the
		// alarm held until a person marks it safe, the review list, and when it
		// last answered. Kept here, never on the machine, so a machine's attacker
		// cannot rewrite what it used to be.
		'mgn_never_do'              => array('type'=>'jsonb'),
		'mgn_never_do_time'         => array('type'=>'timestamp(6)'),
		'mgn_api_public_key'      => array('type'=>'varchar(255)'),
		// A SecretBox blob (API_SECRET_LOCATOR), never plain text: api_secret_key() opens it.
		'mgn_api_secret_key'      => array('access_class' => 'keys', 'type'=>'text'),
		'mgn_tls_insecure'        => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		// When the Reboot When Quiet task may reboot this machine: 'quiet' (at the
		// first quiet moment, or in the nightly window once it has owed a reboot a
		// day), 'window' (only in the nightly window), 'never'. RebootWhenQuietRunner.
		'mgn_auto_reboot'         => array('type'=>'varchar(10)', 'is_nullable'=>false, 'default'=>'quiet'),
		'mgn_delete_local_after_upload' => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		// Fingerprint of the backup recovery public key this node is holding, as
		// the status check last found it. Stored so the fleet view can show which
		// nodes have the management node's key without reaching out to every node
		// on page load — and so a node holding a key the management node did not
		// put there is visible rather than silently left behind.
		'mgn_backup_recovery_fpr' => array('type'=>'varchar(64)'),
		// The public half of that key, when the node reports it proven
		// (base64): what a copy into its owner's own account is born sealed to.
		'mgn_backup_recovery_public_key' => array('type'=>'text'),
		'mgn_backup_verify_recovery_fpr' => array('type'=>'varchar(64)'),

		// The old machine of a switch-over (state retired): whether its domain
		// still reaches its container, as its host last proved it
		// (moved_site_check, the proof decommission_moved_site enforces).
		// state: moved | here | unsure | absent | failed. Stored so the page
		// shows the last answer at once and asks again only when it is stale.
		'mgn_moved_check_state'  => array('type'=>'varchar(16)'),
		'mgn_moved_check_detail' => array('type'=>'varchar(500)'),
		'mgn_moved_check_time'   => array('type'=>'timestamp(6)'),
		// The other half: whether the domain reaches the NEW server, as this
		// management node last proved it (a probe placed on the new server
		// through its agent, fetched over the domain). state: reached |
		// elsewhere | unsure | failed. The removal needs a fresh 'reached'.
		'mgn_moved_reach_state'  => array('type'=>'varchar(16)'),
		'mgn_moved_reach_detail' => array('type'=>'varchar(500)'),
		'mgn_moved_reach_time'   => array('type'=>'timestamp(6)'),

		// This management node's backup policy for this node — the manager profile.
		// A blob rather than a column each because it is read whole, written
		// whole, and every field of it is a preference: enabled, frequency, time
		// window, mode, retention count, full interval, target override.
		//
		// A node with no policy inherits the fleet default, which is ENABLED.
		// That default is what stops a node falling through unnoticed; there is
		// deliberately no detector for "nobody decided about this node", because
		// a node nobody decided about does not exist.
		'mgn_backup_policy'       => array('type'=>'jsonb'),

		// The last manager-profile run, denormalised for sorting and alerting.
		// The authoritative history lives on the node; this is the fleet's copy
		// of the one question a dashboard has to answer without visiting anyone.
		'mgn_last_backup_time'    => array('type'=>'timestamp(6)'),
		'mgn_last_backup_outcome' => array('type'=>'varchar(20)'),

		// Can this node run script primitives at all?
		//
		// The agent verifies every site script against a signed manifest before
		// running it as root. When that verification cannot be done, EVERY script
		// primitive is refused at once — apply_update included, which is what makes
		// the state self-sustaining rather than self-correcting. It is recorded on
		// the node because it is a property of the node, not of the jobs that keep
		// failing because of it: reading it off individual job failures is what let
		// getjoinery sit refused for four days.
		//
		// '' or 'ok'          - nothing has refused on trust grounds
		// 'untrusted_manifest'- the signed manifest is missing, unsigned or signed
		//                       by a key this agent does not carry. RECOVERABLE:
		//                       a correct manifest fixes it.
		// 'untrusted_file'    - a file does not match its signed hash. NOT the same
		//                       problem and NOT recoverable by re-delivering a
		//                       manifest; it means the file on disk is not the file
		//                       that was published.
		// 'unpublished_file'  - only on this management node: the refused file was
		//                       changed in its own checkout after the last publish
		//                       (its last commit, or a file the web server cannot
		//                       write), which re-signs it. Not an alarm.
		// The first two are kept apart because the remedies are opposites — see
		// specs/agent_manifest_trust_recovery.md.
		'mgn_script_trust'        => array('type'=>'varchar(24)'),
		'mgn_script_trust_since'  => array('type'=>'timestamp(6)'),
		'mgn_script_trust_reason' => array('type'=>'text'),
		'mgn_script_trust_files'  => array('type'=>'text'),
		// The job type whose refusal set the state. Clearing keys on it: a later
		// job of a type that once refused on trust grounds and now completes is
		// the node's own proof that it can verify scripts again. The plane holds
		// no list of which primitives are script-backed and must not invent one.
		'mgn_script_trust_job_type' => array('type'=>'varchar(50)'),

		// The bucket's own testimony about this node's backup storage: when this management
		// node last listed it, and the newest object write it saw. Stamped by
		// the scheduler from the retention pass's listing — taken with this
		// management node's credential, never the node's word. Comparing these
		// against the claimed last run is the only check that catches a node
		// reporting success while nothing actually lands.
		// How many days of backups the site keeps, as its last backup run
		// reported it (BACKUP_KEEP_DAYS). The fleet pass deletes this node's
		// copies by it, never keeping fewer than the policy's keep_days minimum.
		// Empty until a run reports it.
		'mgn_backup_keep_days'          => array('type'=>'int4'),
		// When this node's fleet backups last became possible again: switched
		// back on, its recovery key proven, a node to back up once more
		// (FleetBackupPolicy::is_eligible), or its backups service active. Its
		// next run is waited for from here (NodeMonitorHealth). Set by save()
		// and JoinedServers::backups_started().
		'mgn_backups_resumed_time'      => array('type'=>'timestamp(6)'),
		'mgn_backup_shelf_checked_time' => array('type'=>'timestamp(6)'),
		'mgn_backup_shelf_newest_time'  => array('type'=>'timestamp(6)'),
		// How much this node's backup storage holds, in bytes, as of that same check.
		// Summed from the listing the retention pass already takes rather than
		// measured separately: the pass walks the whole prefix every cycle and
		// the provider returns each object's size, so the figure is free and is
		// taken with the one credential that can see the whole shelf.
		'mgn_backup_shelf_bytes'        => array('type'=>'int8'),
		// What the fleet pass's backup storage check found wrong: an artifact a manifest
		// names that the listing does not hold, or holds at a different size,
		// or a manifest with no envelope. One line of text, empty when every
		// backup in backup storage is whole. Stamped on every pass from the same
		// listing as the three columns above.
		'mgn_backup_shelf_problem'      => array('type'=>'text'),
		// When this node last proved one of its backups restorable, and how:
		// level 2 (opened and read) or 3 (rehearsed), pass or fail, and the
		// node's own words. Stamped from the verify_backup job's result lines
		// and from the status report's backup summary (a verify the site ran
		// itself). A verify that was skipped leaves the time alone and records
		// the reason in the message. The node's history row is the authority;
		// this is the management node's copy.
		'mgn_backup_verify_time'        => array('type'=>'timestamp(6)'),
		'mgn_backup_verify_level'       => array('type'=>'int4'),
		'mgn_backup_verify_outcome'     => array('type'=>'varchar(20)'),
		'mgn_backup_verify_message'     => array('type'=>'text'),
		// Compared against the newest escrow row to detect a manually regenerated
		// (un-escrowed) node key.
		'mgn_enabled'             => array('type'=>'bool', 'default'=>true, 'is_nullable'=>false),
		'mgn_skip_joinery_checks' => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		// Where the machine is hosted (CloudAccounts::HOSTED_AT): main or test (ours), customer or external.
		// A node on a host takes the host's.
		'mgn_cloud_account'       => array('type'=>'varchar(16)'),
		// When a person chose Hosted at. Empty on a node filed by default, whose Hosted at reads
		// "Not recorded" until a record or the transfer read places its machine (CloudAccounts::hosted_at_known()).
		'mgn_hosted_at_stated_time' => array('type'=>'timestamp(6)'),
		// Whether this node's incidents notify anyone (sends_alerts()): 'on', 'off', or empty for
		// by where it is hosted, which is off for a box in our test cloud account.
		'mgn_alerts'              => array('type'=>'varchar(8)'),
		// No longer read: a node's place in a rollout is mgn_rollout_order.
		'mgn_rollout_first'       => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		// Where this node comes in a rollout: lower first. Empty: after every
		// numbered node, in the order the list shows (StagedRolloutRunner::deploy_all_plan).
		'mgn_rollout_order'       => array('type'=>'int4', 'is_nullable'=>true),
		// When the host verified this site's container gone (Permanently Delete Site).
		'mgn_site_removed_time'   => array('type'=>'timestamp(6)'),
		// Whether the node detail Console tab may run an ad-hoc command here.
		// Default off: the management node holds SSH keys to every node, so being
		// reachable from a browser form is a decision made per node rather than
		// a property every node acquires the moment it is registered.
		'mgn_mgh_managed_host_id'         => array('type'=>'int8'),
		'mgn_ssl_state'           => array('type'=>'varchar(20)'),
		'mgn_port'                => array('type'=>'int4'),
		'mgn_install_state'       => array('type'=>'varchar(20)'),
		// The node this row is a copy of (specs/site_copy.md): set when the
		// management node records a dormant copy, and read only while the row's
		// install state is `copy` (backup_node_of()).
		'mgn_copy_of_node_id'     => array('type'=>'int8'),
		'mgn_notes'               => array('type'=>'text'),
		'mgn_uptime_enabled'              => array('type'=>'bool', 'default'=>true, 'is_nullable'=>false),
		'mgn_uptime_check_type'           => array('type'=>'varchar(20)', 'default'=>'http_status', 'is_nullable'=>false),
		// Real cadence for uptime probing. RunNodeUptimeChecks fires every cron
		// pass as a floor, but only probes a node whose interval has elapsed —
		// the same task-floor/per-item pattern PollImapAccounts uses. Keeps
		// probe volume independent of how often cron ticks.
		'mgn_uptime_interval_seconds'     => array('type'=>'int4', 'default'=>'300', 'is_nullable'=>false),
		'mgn_uptime_last_check'           => array('type'=>'timestamp(6)'),
		// Last check that actually concluded up or down. A check that cannot
		// conclude (misconfigured, no target) advances mgn_uptime_last_check but
		// not this, so a node whose monitoring has silently stopped working is
		// detectable instead of looking like one that was simply never checked.
		'mgn_uptime_last_conclusive'      => array('type'=>'timestamp(6)'),
		'mgn_uptime_last_error'           => array('type'=>'varchar(255)'),
		// Port for the tcp_port check type — services with no web endpoint
		// (an inbound mail relay, for example) are proven alive by accepting a
		// TCP connection on the port they exist to serve.
		'mgn_uptime_tcp_port'             => array('type'=>'int4', 'default'=>'0', 'is_nullable'=>false),
		'mgn_uptime_last_status'          => array('type'=>'varchar(20)'),
		// Since when the machine has answered locked: its encrypted data root
		// waiting for its key (specs/hosted_data_promise_disk_encryption.md D2b).
		'mgn_uptime_locked_since'         => array('type'=>'timestamp(6)'),
		'mgn_uptime_consecutive_failures' => array('type'=>'int4', 'default'=>'0', 'is_nullable'=>false),
		'mgn_uptime_down_since'           => array('type'=>'timestamp(6)'),
		// What the newest failing probe saw while the site is down: the
		// site-down incident's evidence. Cleared when it answers again.
		'mgn_uptime_down_reason'          => array('type'=>'varchar(255)'),
		// Whether the machine answered the newest failing probe at all (an
		// HTTP status) or not (refused, timed out); null while up or unknown.
		'mgn_uptime_down_answered'        => array('type'=>'bool'),
		'mgn_cert_expiry_ts'              => array('type'=>'timestamp(6)'),
		// The served certificate's current problem, or null: renewal overdue,
		// expiry near, www uncovered, or an origin presenting another name's
		// certificate ({reason, title, not_after?, detail}). The certificate
		// incident's evidence (IncidentSourceCertificate).
		'mgn_cert_problem'                => array('type'=>'jsonb'),
		// Hardened ingest relay (specs/relay_without_a_shell.md). A relay is a
		// ManagedNode row in the DISPOSABLE posture so it gets the dashboard health
		// dot: mgn_is_relay marks it (no Joinery app runs on it, so the Joinery-app
		// health checks are skipped; no agent, no key path, a tcp/25 probe). Its
		// only acts are Update and Delete on the mailbox Setup tab.
		// ── The agent channel (specs/agent_on_node_architecture.md §3.1) ──
		//
		// The node's agent polls this plane outbound over HTTPS and takes
		// primitive jobs. What is stored here is a VERIFIER and nothing else:
		// mgn_agent_public_key is the public half of a keypair the node
		// generated and kept, so this plane holds nothing that could
		// authenticate AS the node. Compromising this plane yields no
		// credential to steal — which is the whole point of the migration.
		'mgn_agent_public_key'    => array('type'=>'varchar(64)'),
		// The node's own X-Wing key (base64, 1216 bytes) and its agent key's
		// signature over it (specs/post_quantum_sealing.md R6): what a copy
		// export to this node is sealed to. Reported at every poll from agent
		// 1.99.0 and kept only when the signature verifies against
		// mgn_agent_public_key; the source checks it again before sealing.
		'mgn_agent_kem_public_key' => array('type'=>'text'),
		'mgn_agent_kem_signature'  => array('type'=>'varchar(128)'),

		// Enrollment shares no secret (Phase 1.5, A6): the node initiates a
		// join carrying only its public key, and a human approves it after
		// comparing fingerprints. The pending requests live in
		// ajr_agent_join_requests; the moment of approval is what sets the
		// key above and the time below.
		'mgn_agent_paired_time'        => array('type'=>'timestamp(6)'),
		// When this plane started deleting the node (its decommission): its agent
		// dies with it, and that silence is deliberate. Distinguishes it from a
		// broken node, which is otherwise indistinguishable from here: both just
		// stop polling. Compared against mgn_agent_last_poll rather than cleared,
		// so a node that comes back needs no second write to look alive again.
		'mgn_agent_quiet_time'         => array('type'=>'timestamp(6)'),
		// When the node's agent said goodbye (the leave call), and the
		// management node it moved to when that was a move this plane asked
		// for (move_to_plane). The goodbye erases the key; these keep the
		// row from reading as a dead agent afterwards. A new pairing clears them.
		'mgn_agent_left_time'          => array('type'=>'timestamp(6)'),
		'mgn_agent_left_to'            => array('type'=>'varchar(255)'),
		'mgn_agent_left_unasked'       => array('type'=>'bool'),
		// A server its owner runs and added to this plane themselves: the
		// account it is listed under on Your Sites (JoinedServers).
		'mgn_owner_usr_user_id'        => array('type'=>'int4'),

		// A node a live test made on a throwaway test server: a live-proof
		// build of the agent (AgentLiveProofRun, fleet_security_patching WP7),
		// built from the source being prepared with a key made for the run and
		// trusting only that key; or the site copy live test's source and
		// copy (SiteCopyLiveRun), each running its release's own agent. The
		// plane offers it none of its own agents or bundles (a live-proof
		// build would refuse them, each refusal an incident), and the test
		// cloud's cleanup removes it with its server.
		'mgn_agent_test_build'         => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),

		// Liveness, centrally visible. The agent's own heartbeat row lives in
		// each site's OWN database and stays there; a poll against this plane
		// is the only liveness signal this plane can see for itself, so the
		// last poll IS the heartbeat (§3.1).
		'mgn_agent_last_poll'     => array('type'=>'timestamp(6)'),
		'mgn_agent_version'       => array('type'=>'varchar(20)'),

		// What the agent says it can DO, reported on every claim beside the
		// version. A comma-separated list of primitive names, in the node's own
		// words.
		//
		// The plane must never guess a node's vocabulary, and a version number
		// is a guess: the first apply_update rollout inferred the capability
		// from the version, dispatched to nine agents whose compiled-in
		// vocabulary predated it, and collected nine refusals. A version says
		// which release a machine is running; only the machine says what that
		// release compiled into it.
		//
		// Empty for an agent that predates the report (1.10.0 and earlier),
		// which is below AgentVocabulary::FLOOR: such a node is offered
		// apply_update and nothing else.
		'mgn_agent_primitives'    => array('type'=>'text'),

		// The recipes the agent runs on its own clock, each with its mode:
		// "fail2ban:report-only", comma-separated and sorted, normalised on
		// intake exactly as the vocabulary is. The plane cannot set, start,
		// stop or arm a recipe — the agent reports, the Host card shows a
		// person. Empty for an agent before 1.27.0, which runs none. From
		// agent 1.33.0 an entry carries what the check last said after the
		// mode (fail2ban:armed:fail), so a failing recipe is visible here
		// and not only in a case.
		'mgn_agent_recipes'       => array('type'=>'text'),

		// Which signed support bundle the machine holds — the tree its script
		// primitives resolve against when it has no site of its own. Empty on
		// every machine that has a site tree, which is every machine that
		// verifies scripts against its own release manifest and needs no
		// bundle. It is the only evidence this plane gets that a bundle it
		// serves actually landed.
		'mgn_agent_bundle_version' => array('type'=>'varchar(32)'),

		// Whether the node's owner lets this plane read its logs, as the
		// agent reported it on its last poll: 'on', 'off', or empty for an
		// agent that has no log words to gate. Reported, never set from here:
		// the switch is on the node's own admin and the node enforces it.
		'mgn_agent_log_access'    => array('type'=>'varchar(8)'),

		// Whether the Server Manager plugin is active on the node, as the agent
		// reported it on its last poll: 'active', 'inactive', or empty for an
		// agent that predates the fact. This is what makes a node a management
		// node (is_management_node()); the check_status report carries the
		// same fact and is the fallback for an agent that polls without it.
		'mgn_agent_server_manager' => array('type'=>'varchar(8)'),

		// How far the site's setup wizard has got, as the agent reported it on
		// its last poll: JSON {checked, steps: [{key, state}], install:
		// [{key, outcome}]}, rebuilt by AgentChannelEndpoint from closed sets.
		// Empty for an agent before 1.138.0 or a site that never recorded one
		// (specs/wizard_help_from_getjoinery.md, section 3).
		'mgn_setup_progress'      => array('type'=>'text'),

		// Where the agent's own self-update stands, as it reported on its last
		// poll: the verdict on the version on offer (current, update_pending,
		// verify_failed, unlogged, version_rejected, ... or none when nothing
		// is on offer) and that version. Empty for an agent before 1.65.0.
		// A refusal here is an incident (IncidentSourceAgentUpdateRefused).
		'mgn_agent_update_state'   => array('type'=>'varchar(24)'),
		'mgn_agent_update_offered' => array('type'=>'varchar(20)'),
		// Since when the agent has reported a state of AGENT_UPDATE_WAITING and
		// no other. Empty while its last report is anything else.
		'mgn_agent_update_since'   => array('type'=>'timestamp(6)'),
		// A siteless machine's verdict on the support bundle on offer
		// (current, unlogged, verify_failed); empty where none was reported.
		'mgn_agent_bundle_state' => array('type'=>'varchar(24)'),
		// The site's unseal daemon in one word, as the agent reported it on its
		// last poll (agent 1.112.0): absent, running, restarting, down,
		// previous, held or unlocked. Empty for an older agent. Down,
		// previous, held and unlocked are an incident (IncidentSourceUnsealDaemon).
		'mgn_agent_unseal_daemon' => array('type'=>'varchar(16)'),

		'mgn_is_relay'            => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),

		// The cloud machine this node runs on, as MachineTransferWatch last
		// matched it by address: its month's transfer is on that row. Several
		// sites on one server point at one row. Empty when the plane holds no
		// credential for the machine's account.
		'mgn_mtr_machine_transfer_id' => array('type'=>'int8'),
		'mgn_create_time'         => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'mgn_update_time'         => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'mgn_delete_time'         => array('type'=>'timestamp(6)'),
	);

	/**
	 * This management node's record of itself, or null when it has none.
	 *
	 * A management node pairs to its own site the way any node does
	 * (`joinery-agent join --management-node=<own URL>`, approved on its own
	 * dashboard), and the row that makes is the one whose site URL is this
	 * site's own. Work the plane does on its own machine — publishing a
	 * release — is dispatched to that row's agent, so the plane never needs
	 * a job queue of its own.
	 */
	/**
	 * Every install state a node row can be in, with the words the fleet list
	 * shows for it. A working node has none (NULL).
	 *
	 *   installing, install_failed - a new site being installed, or whose
	 *                                install did not complete;
	 *   copy                       - a dormant copy of another node's site,
	 *                                quiet on its own machine (specs/site_copy.md);
	 *   switching                  - the source of a switch-over in progress;
	 *   retired                    - the old machine after a switch-over, kept
	 *                                powered off for the way back;
	 *   held                       - a container site stopped on purpose and
	 *                                kept stopped on its host (hold_container;
	 *                                specs/multi_tenant_docker_hosts.md WP7).
	 *                                Its host's report is the record: the state
	 *                                follows it (fold_container_holds).
	 */
	const INSTALL_STATES = array(
		'installing'     => 'Installing…',
		'install_failed' => 'Install failed',
		'copy'           => 'Copy — dormant',
		'switching'      => 'Switching over',
		'retired'        => 'Retired source',
		'held'           => 'Held stopped',
	);

	/** The states of mgn_agent_update_state an agent leaves by itself: it tries again, or waits for a job to end. */
	const AGENT_UPDATE_WAITING = array('fetch_failed', 'update_pending');

	/**
	 * Bring the held state of the site rows on a Docker host into line with
	 * what the host says of its containers: $held maps a container name to
	 * whether the host holds it stopped. A row whose container is held, and
	 * which is otherwise a working site, becomes 'held'; a 'held' row whose
	 * container is no longer held is a working site again. A row in another
	 * install state is left alone (a switch-over's old container is held, and
	 * its row says what the switch-over made it). A container the host did
	 * not mention is left as it is. Returns how many rows changed.
	 */
	public static function fold_container_holds(ManagedNode $host_node, array $held): int {
		if (!$held || !$host_node->key) {
			return 0;
		}
		$changed = 0;
		foreach (new MultiManagedHost(array('mgh_mgn_managed_node_id' => (int)$host_node->key, 'deleted' => false)) as $host) {
			foreach (new MultiManagedNode(array('host_id' => (int)$host->key, 'deleted' => false)) as $row) {
				$name = trim((string)$row->get('mgn_container_name'));
				if ($name === '' || !array_key_exists($name, $held) || (int)$row->key === (int)$host_node->key) {
					continue;
				}
				$state = trim((string)$row->get('mgn_install_state'));
				if ($held[$name] === true && $state === '') {
					$row->set('mgn_install_state', 'held');
				} elseif ($held[$name] !== true && $state === 'held') {
					$row->set('mgn_install_state', null);
				} else {
					continue;
				}
				$row->save();
				$changed++;
			}
		}
		return $changed;
	}

	/**
	 * Is this node a working site that automation may act on? A node in any
	 * install state is not: no scheduled backup, rollout, pruning, uptime
	 * check or fleet notice touches it. It stays in every list, badged; only
	 * what runs on its own is held off. An install state this code does not
	 * know is not a working node either.
	 */
	/** Most addresses kept; the agent sends at most 16. */
	const MAX_ADDRESSES = 16;

	/**
	 * Keep the addresses the machine's agent reported: valid IPs only, each
	 * once, at most MAX_ADDRESSES. Sets the field; the caller saves. Returns
	 * whether the list changed. An empty or unreadable report changes nothing:
	 * a report that says nothing is not a machine with no addresses.
	 *
	 * Three callers write it: the join and the escrow report, with every
	 * address the agent holds (a private or tunnel one among them), and each
	 * host report, with public ones only. Its readers, the edge probe and
	 * moved_address(), keep only what IpAddress::isPublic passes, so the
	 * looser lists do no harm; on a host with an escrowed data root the
	 * stored list can go back and forth between the two.
	 */
	public function record_reported_addresses($list): bool {
		if (!is_array($list)) {
			return false;
		}
		$out = array();
		foreach ($list as $a) {
			if (!is_string($a) || IpAddress::binary(trim($a)) === null) {
				continue;
			}
			$a = inet_ntop(IpAddress::binary(trim($a)));
			if (!in_array($a, $out, true)) {
				$out[] = $a;
			}
			if (count($out) >= self::MAX_ADDRESSES) {
				break;
			}
		}
		if (!$out || $out === $this->reported_addresses()) {
			return false;
		}
		$this->set('mgn_addresses', json_encode($out));
		return true;
	}

	/** The machine's reported addresses, or an empty list. */
	public function reported_addresses(): array {
		$list = json_decode((string)$this->get('mgn_addresses'), true);
		return is_array($list) ? array_values(array_filter($list, 'is_string')) : array();
	}

	/**
	 * The address this site's own machine reports now, when the one on record
	 * is a public address the machine no longer has (moved at the provider by
	 * hand): the first public one of the same family. Null otherwise: for a
	 * host name, a machine that reports no public address (behind NAT), a
	 * container or a bare host, whose address is their host record's too, and
	 * a server a member added from their account: that one is kept at the
	 * address its join came from, and what its machine says of itself never
	 * moves it (AgentChannelEndpoint::node_address_for_join()).
	 *
	 * It is only what the machine says. An address decides which jobs, records
	 * and joins belong to a machine, so whoever writes this one proves it first
	 * (RunNodeUptimeChecks::follow_moved_address()).
	 */
	public function moved_address(): ?string {
		$host = trim((string)$this->get('mgn_host'));
		if (trim((string)$this->get('mgn_web_root')) === '' || trim((string)$this->get('mgn_container_name')) !== ''
				|| (int)$this->get('mgn_mgh_managed_host_id') > 0 || (int)$this->get('mgn_owner_usr_user_id') > 0
				|| !IpAddress::isPublic($host)) {
			return null;
		}
		$public = array_values(array_filter($this->reported_addresses(), array('IpAddress', 'isPublic')));
		if (IpAddress::in($host, $public)) {
			return null;
		}
		foreach ($public as $a) {
			if (IpAddress::family($a) === IpAddress::family($host)) {
				return $a;
			}
		}
		return null;
	}

	/**
	 * Whether this management node knows $address as another machine's: the
	 * address of another live node, of a host record, or of a server a
	 * provision of another node made.
	 */
	public function address_is_anothers(string $address): bool {
		foreach (new MultiManagedNode(array('deleted' => false)) as $other) {
			if ((int)$other->key !== (int)$this->key && IpAddress::same($address, trim((string)$other->get('mgn_host')))) {
				return true;
			}
		}
		foreach (new MultiManagedHost(array('deleted' => false)) as $host) {
			if (IpAddress::same($address, trim((string)$host->get('mgh_host')))) {
				return true;
			}
		}
		$made = CustomerCloudProvision::for_machine_address($address);
		return $made !== null && (int)$made->get('cvp_mgn_managed_node_id') !== (int)$this->key;
	}

	/** Where the node's API secret lives, as declared in plugin.json sealed_secrets. */
	const API_SECRET_LOCATOR = 'mgn_managed_nodes.mgn_api_secret_key';

	/**
	 * The node's API secret key, opened. Null when none is stored or it can no
	 * longer be opened (the database moved to a site with another secret_box_key):
	 * the plane then reaches the node over the agent or SSH, as with no key.
	 */
	public function api_secret_key(): ?string {
		$opened = (new SecretBox())->open($this->get('mgn_api_secret_key'));
		return in_array($opened['state'], array(SecretBox::OPEN_OK, SecretBox::OPEN_PLAINTEXT), true)
			&& (string)$opened['value'] !== '' ? (string)$opened['value'] : null;
	}

	/** Store the node's API secret key sealed (unsaved); null removes it. */
	public function set_api_secret_key(?string $secret): void {
		$this->set('mgn_api_secret_key', ($secret === null || $secret === '')
			? null : (new SecretBox())->seal(self::API_SECRET_LOCATOR, $secret));
	}

	public function is_operational(): bool {
		return self::is_operational_from($this);
	}

	/** The Alerts choices: empty follows where the node is hosted. */
	const ALERTS = array(
		''    => 'Automatic: off for a box in our test cloud account, on for everything else',
		'on'  => 'On: tell the superadmins when an incident opens here',
		'off' => 'Off: incidents still open, and nobody is told',
	);

	/**
	 * Does an incident on this node notify anyone? The incident opens either
	 * way and waits in the inbox; this decides only whether the superadmins
	 * are told. A box in our test cloud account is made and thrown away by the
	 * dozen, and nearly all of them start with a condition nobody will fix
	 * (no recovery key), so it is quiet unless someone turns its alerts on.
	 */
	/**
	 * The node's agent said goodbye and none has paired since: the machine is
	 * managed from somewhere else now, or by nobody. Null otherwise.
	 * Nothing here reaches it: no job, backup or patch run is sent, and its
	 * figures are from before it left. An uptime check from outside still
	 * runs when it is switched on, because that needs no agent.
	 *
	 * @return array{time: string, to: string}|null 'to' is the management node it moved to, '' when not known
	 */
	public function agent_moved_away(): ?array {
		$left = trim((string)$this->get('mgn_agent_left_time'));
		if ($left === '' || trim((string)$this->get('mgn_agent_public_key')) !== '') {
			return null;
		}
		return array('time' => $left, 'to' => trim((string)$this->get('mgn_agent_left_to')));
	}

	/**
	 * Did the agent say goodbye with nothing here having asked it to, and has
	 * no person said the goodbye was theirs? Marked at the goodbye
	 * (AgentChannelEndpoint::recordLeave()).
	 */
	public function agent_left_unasked(): bool {
		return $this->agent_moved_away() !== null && (bool)$this->get('mgn_agent_left_unasked');
	}

	/** One line for a page: 'Its agent moved to getjoinery.com on 2026-10-09.' */
	public function agent_moved_away_text(): string {
		$moved = $this->agent_moved_away();
		if ($moved === null) {
			return '';
		}
		$to = $moved['to'] !== '' ? (parse_url($moved['to'], PHP_URL_HOST) ?: $moved['to']) : '';
		return 'Its agent ' . ($to !== '' ? 'moved to ' . $to : 'disconnected itself') . ' on ' . substr($moved['time'], 0, 10) . '.';
	}

	/**
	 * Is this plane deleting the machine, with nothing heard from its agent
	 * since? Its silence is expected. The two stamps are compared, not
	 * cleared, so a machine that came back reads as alive with no extra write.
	 */
	public function agent_being_deleted(): bool {
		$quiet_time = trim((string)$this->get('mgn_agent_quiet_time'));
		return $quiet_time !== '' && trim((string)$this->get('mgn_agent_last_poll')) <= $quiet_time;
	}

	/**
	 * How the agent stands with this management node, in words, with the badge
	 * colour for them. The pairing is asked first: a machine whose agent left,
	 * or was disconnected from here, checked in moments before it went.
	 *
	 * @return array{label: string, tone: string}
	 */
	public function agent_connection(): array {
		$last_poll = trim((string)$this->get('mgn_agent_last_poll'));
		if ($this->agent_being_deleted()) {
			return array('label' => 'Being deleted', 'tone' => 'secondary');
		}
		if (trim((string)$this->get('mgn_agent_public_key')) === '') {
			return array('label' => 'Not connected', 'tone' => $this->agent_left_unasked() ? 'danger' : 'secondary');
		}
		if ($last_poll === '') {
			return array('label' => 'Has not checked in yet', 'tone' => 'warning');
		}
		$age = time() - strtotime($last_poll . ' UTC');
		if ($age < 900) {
			return array('label' => 'Connected', 'tone' => 'success');
		}
		return $age < 7200 ? array('label' => 'Late to check in', 'tone' => 'warning')
			: array('label' => 'Not checking in', 'tone' => 'danger');
	}

	public function sends_alerts(): bool {
		$choice = (string)$this->get('mgn_alerts');
		if ($choice === 'on' || $choice === 'off') {
			return $choice === 'on';
		}
		return CloudAccounts::hosted_at($this) !== CloudAccounts::TEST;
	}

	/** What every node a test makes is named with; the harness reclaims a killed run's by it too. */
	const FIXTURE_NAME_PREFIX = 'HarnessTest ';

	/** Is this a node a test made (tests/lib/harness.php), not a site anyone runs? */
	public static function is_fixture_name(string $name): bool {
		return strncmp($name, self::FIXTURE_NAME_PREFIX, strlen(self::FIXTURE_NAME_PREFIX)) === 0;
	}

	/**
	 * A node named as a test's fixture is never watched by the incident pass,
	 * and the test harness deletes one an hour old as a killed run's leftover,
	 * on whatever deployment it runs. So outside a test process (harness_boot
	 * marks it with JOINERY_TEST_FAST_HASH) no node is created or renamed into
	 * that name. A row already so named saves as before.
	 */
	function save($debug = false) {
		$name = (string)$this->get('mgn_name');
		if (self::is_fixture_name($name) && !(PHP_SAPI === 'cli' && defined('JOINERY_TEST_FAST_HASH'))) {
			$was = '';
			if ($this->key) {
				$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT mgn_name FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?');
				$q->execute(array((int)$this->key));
				$was = (string)$q->fetchColumn();
			}
			if (!self::is_fixture_name($was)) {
				throw new DisplayableUserException("A node's name may not start '" . self::FIXTURE_NAME_PREFIX
					. "': that name marks the test suites' own nodes, which nothing watches and the tests delete.");
			}
		}
		if ($this->key && !$this->backups_blocked() && $this->as_stored()->backups_blocked()) {
			$this->set('mgn_backups_resumed_time', gmdate('Y-m-d H:i:s'));
		}
		// Every path that makes a node saves it, so the stamp lives here, not in prepare().
		if (!$this->key) {
			CloudAccounts::stamp_new($this, 'mgn_cloud_account');
		}
		return parent::save($debug);
	}

	/**
	 * With an API key stored, the site's address says who is sent it, and the
	 * certificate switch whether anyone checks: both change at the key's own
	 * level, whichever page or call saves them. The same host over another
	 * path is no change. Asked here and not in authenticate_columns():
	 * updateColumns() asks that only for a column with a class of its own.
	 */
	function authenticate_write($data) {
		parent::authenticate_write($data);
		if ($this->key === NULL || (string)$this->access_stored('mgn_api_secret_key') === ''
				|| Access::allows(static::column_access_level('mgn_api_secret_key', 'write'), (int)($data['current_user_permission'] ?? 0))) {
			return;
		}
		if (self::address_host((string)$this->access_stored('mgn_site_url')) !== self::address_host((string)$this->get('mgn_site_url'))) {
			throw new SystemAuthenticationError("This site has an API key, which is sent to its address. Changing the address to another host needs level "
				. static::column_access_level('mgn_api_secret_key', 'write') . '; nothing was saved.');
		}
		if ((bool)$this->access_stored('mgn_tls_insecure') !== (bool)$this->get('mgn_tls_insecure')) {
			throw new SystemAuthenticationError('Changing whether the certificate is checked needs level '
				. static::column_access_level('mgn_api_secret_key', 'write') . ' while an API key is stored; nothing was saved.');
		}
	}

	/** An address's host and port, or the whole text when it is not a plain web address. */
	private static function address_host(string $url): string {
		return strtolower(preg_match('#^https?://([A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])(:\d+)?(?=/|$)#i', trim($url), $m) ? $m[1] . ($m[2] ?? '') : trim($url));
	}

	/**
	 * Whether no scheduled backup runs on this node, by its own row: not one
	 * to back up, switched off, or known to have no proven recovery key. A key
	 * state not known yet blocks nothing here, or a status report without it
	 * would start the wait over.
	 */
	private function backups_blocked(): bool {
		return !FleetBackupPolicy::is_eligible_by_row($this) || FleetBackupPolicy::stored_mode($this) === 'off'
			|| in_array(RecoveryKeyFleet::node_state($this)['state'], array('missing', 'unproven'), true);
	}

	/** This row as it is stored: a copy with no set() of this request on it. */
	private function as_stored(): self {
		$was = clone $this;
		foreach ($this->original as $column => $value) {
			$was->data->$column = $value;
		}
		return $was;
	}

	/**
	 * A new node backs up where new backups go (server_manager_backup_target_id):
	 * it is given its storage space there, its own folder on that target.
	 * Called by each path that creates a real node, once it is saved; from
	 * then on the node's backups move only when it is moved. Null when no
	 * target is named, or when the folder cannot be opened (said in the log;
	 * the node page's Move says why).
	 */
	public function open_default_backup_space(): ?StorageSpace {
		if (!$this->key) {
			throw new Exception('A node is given its backup storage once it is saved.');
		}
		// A node with the Joinery checks off is never backed up
		// (FleetBackupPolicy::is_eligible), agent or not. It is given its
		// folder when the checks are switched on (node page, save_node).
		if ($this->get('mgn_skip_joinery_checks')) {
			return null;
		}
		try {
			return StorageSpace::open_default(StorageSpace::OWNER_NODE, (int)$this->key);
		} catch (StorageSpaceException $e) {
			error_log('ManagedNode: no backup storage space for node ' . $this->get('mgn_slug') . ': ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * Watched only from outside: no agent, and the Joinery checks are off, so
	 * the management node only sees whether it answers (a relay, a DNS server).
	 */
	public function is_watched_only(): bool {
		return trim((string)$this->get('mgn_agent_public_key')) === '' && (bool)$this->get('mgn_skip_joinery_checks');
	}

	/** The node's active storage space: where its new backups go, or null (its own disk only). */
	public function backup_space(): ?StorageSpace {
		return $this->key ? StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$this->key) : null;
	}

	/**
	 * Whether this server is kept quiet by a site copy: the dormant copy, a
	 * source frozen while it switches over, or the server the site moved away
	 * from. It runs none of the site's tasks, its data is not to change, and
	 * the switch-over, not this row, says where the site's name points.
	 */
	public function quiet_in_site_copy(): bool {
		return in_array(trim((string)$this->get('mgn_install_state')), array('copy', 'switching', 'retired'), true);
	}

	/** The rule is_operational() applies, over anything that answers get() for the column. */
	public static function is_operational_from($node): bool {
		return trim((string)$node->get('mgn_install_state')) === '';
	}

	/**
	 * The node whose backup storage this row's chain downloads read: the row
	 * itself, or, for a dormant copy, the node it is a copy of
	 * (specs/site_copy.md WP4). A copy's chain is its source's, under its
	 * source's slug and on its source's backup target; asking here is how the
	 * download builders serve a copy without a copy case of their own.
	 *
	 * Takes anything that answers get() for the columns, as is_operational_from()
	 * does. A copy that does not say whose copy it is throws: signing links
	 * under its own slug would find nothing, and say so less clearly.
	 */
	public static function backup_node_of($node) {
		if (trim((string)$node->get('mgn_install_state')) !== 'copy') {
			return $node;
		}
		$source_id = (int)$node->get('mgn_copy_of_node_id');
		if ($source_id <= 0) {
			throw new Exception("Node '" . $node->get('mgn_slug') . "' is a copy, but does not record which node it "
				. 'is a copy of, so there is no backup storage to fetch its chain from.');
		}
		$source = new ManagedNode($source_id, TRUE);
		if ($source->get('mgn_delete_time')) {
			throw new Exception("Node '" . $node->get('mgn_slug') . "' is a copy of a node that has been deleted.");
		}
		return $source;
	}

	/** The fleet list's words for this node's install state, or '' for a working node. */
	public function install_state_label(): string {
		$state = trim((string)$this->get('mgn_install_state'));
		if ($state === '') {
			return '';
		}
		return self::INSTALL_STATES[$state] ?? $state;
	}

	/**
	 * Does this node have a Joinery site to ask about?
	 *
	 * A node in machine posture — the Docker host, a bare box the fleet
	 * enrolled for its own housekeeping — has no web root, no settings table
	 * and no recovery key. It answers the machine questions (host_report,
	 * host_converge, load and memory) and none of the site ones. Anything that
	 * would dispatch a site question, or report its absence as a gap, asks
	 * here first; a node whose Joinery checks are switched off is treated the
	 * same way, because the operator has said the site is not to be asked.
	 */
	public function hosts_site(): bool {
		return self::hosts_site_from($this);
	}

	/** The rule hosts_site() applies, over anything that answers get() for the two columns. */
	public static function hosts_site_from($node): bool {
		return trim((string)$node->get('mgn_web_root')) !== ''
			&& !$node->get('mgn_skip_joinery_checks');
	}

	/**
	 * A web root as a node's agent reports it, or null when it is not one: an
	 * absolute path ending in /public_html, of plain path characters, with no
	 * empty, "." or ".." segment. The agent is authenticated but the value is
	 * still the node's word, and it ends up in the node record.
	 */
	public static function valid_web_root($path): ?string {
		if (!is_string($path) || $path === '' || strlen($path) > 500) {
			return null;
		}
		if (!preg_match('#^(/[A-Za-z0-9._-]+)+/public_html$#', $path)) {
			return null;
		}
		foreach (explode('/', substr($path, 1)) as $segment) {
			if ($segment === '.' || $segment === '..') {
				return null;
			}
		}
		return $path;
	}

	/**
	 * Take the web root the node's agent reported ($source names where: a join,
	 * a status check). It fills an empty mgn_web_root, so a node made without
	 * one becomes a node that hosts a site. It never replaces a set one: a
	 * difference is logged for the operator and left alone. Sets the field and
	 * leaves saving to the caller.
	 *
	 * Returns what happened: filled, same, mismatch, refused (not a web root),
	 * or none (nothing reported).
	 */
	public static function adopt_reported_web_root($node, $reported, string $source): string {
		if ($reported === null || $reported === '') {
			return 'none';
		}
		$path = self::valid_web_root($reported);
		if ($path === null) {
			error_log('ManagedNode: node ' . (int)$node->key . ' reported a web root that is not one in its ' . $source
				. ', ignored: ' . substr(preg_replace('/[^\x20-\x7e]/', '?', (string)$reported), 0, 200));
			return 'refused';
		}
		$current = rtrim(trim((string)$node->get('mgn_web_root')), '/');
		if ($current === '') {
			$node->set('mgn_web_root', $path);
			return 'filled';
		}
		if ($current === $path) {
			return 'same';
		}
		error_log('ManagedNode: node ' . (int)$node->key . ' reported web root ' . $path . ' in its ' . $source
			. ', but its record says ' . $current . '; the record is kept');
		return 'mismatch';
	}

	/**
	 * A node whose agent says it runs inside a container is a container site:
	 * name its container (the site folder, which is how install.sh names the
	 * container) and place it on its Docker host's record, the way a node made
	 * by the add form or a provision is. An agent's claim, not a proof: it only
	 * decides how the node is grouped, and only for a node that has a web root
	 * and no container name yet. A container node named before placement
	 * existed, with no live placement, is placed now on the record for its
	 * own address (this plane's mgn_host), as the edit form would: getjoinery's
	 * docker-prod sites never were, so nothing could find their host (B26).
	 * Sets and saves through place_node(); returns true when it named or
	 * placed the container.
	 */
	public static function adopt_reported_container($node, $reported): bool {
		if ($reported !== true && $reported !== 1 && $reported !== '1') {
			return false;
		}
		if (trim((string)$node->get('mgn_container_name')) !== '') {
			$placed = (int)$node->get('mgn_mgh_managed_host_id');
			if ($placed > 0) {
				try {
					$record = new ManagedHost($placed, TRUE);
					if ($record->key && !$record->get('mgh_delete_time')) {
						return false;
					}
				} catch (Exception $e) {
					// The record is gone: placed anew below.
				}
			}
			return ManagedHost::place_node($node) !== null;
		}
		$root = self::valid_web_root($node->get('mgn_web_root'));
		if ($root === null) {
			return false;
		}
		$name = basename(dirname($root));
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,49}$/', $name)) {
			return false;
		}
		$node->set('mgn_container_name', $name);
		ManagedHost::place_node($node);
		return true;
	}

	/**
	 * A site domain as a node's agent reports it (webDir from its config), or
	 * null when it is not one: a lowercase hostname of two or more labels whose
	 * last label starts with a letter. An address, a port, a scheme or a path
	 * is refused: the value becomes an https site address on the record.
	 */
	public static function valid_site_domain($domain): ?string {
		if (!is_string($domain)) {
			return null;
		}
		$domain = strtolower(trim($domain));
		if ($domain === '' || strlen($domain) > 253) {
			return null;
		}
		$label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
		if (!preg_match('/^(?:' . $label . '\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain)) {
			return null;
		}
		return $domain;
	}

	/**
	 * Whether this row still speaks for the site address it records. A row
	 * with no agent key that was let go (disabled) or whose agent said
	 * goodbye (mgn_agent_left_time) keeps the address as a record of what it
	 * was, and holds it against nobody: the same machine connected again is a
	 * new row and takes it, and the name can be ordered as a new site.
	 */
	public function holds_site_address(): bool {
		if (trim((string)$this->get('mgn_site_url')) === '') {
			return false;
		}
		if (trim((string)$this->get('mgn_agent_public_key')) !== '') {
			return true;
		}
		return $this->get('mgn_enabled') && !$this->get('mgn_agent_left_time');
	}

	/**
	 * Take the site domain the node's agent reported ($source names where). It
	 * fills an empty mgn_site_url as https://<domain>, so a node that joined on
	 * its own gets the site address uptime checks and site copies need, and
	 * turns its uptime monitoring on (not for a dormant copy). It never
	 * replaces a set one: a different host is logged for the operator and left
	 * alone. It refuses this management node's own address (that row is the
	 * plane's own) and an address another live node holds, unless the two are a
	 * copy and its source. Sets the field and leaves saving to the caller.
	 *
	 * Returns what happened: filled, same, mismatch, refused, taken, or none.
	 */
	public static function adopt_reported_site_domain($node, $reported, string $source): string {
		if ($reported === null || $reported === '') {
			return 'none';
		}
		$domain = self::valid_site_domain($reported);
		if ($domain === null) {
			error_log('ManagedNode: node ' . (int)$node->key . ' reported a site domain that is not one in its ' . $source
				. ', ignored: ' . substr(preg_replace('/[^\x20-\x7e]/', '?', (string)$reported), 0, 200));
			return 'refused';
		}
		$current = rtrim(trim((string)$node->get('mgn_site_url')), '/');
		if ($current !== '') {
			if (strtolower((string)parse_url($current, PHP_URL_HOST)) === $domain) {
				return 'same';
			}
			error_log('ManagedNode: node ' . (int)$node->key . ' reported site domain ' . $domain . ' in its ' . $source
				. ', but its record says ' . $current . '; the record is kept');
			return 'mismatch';
		}
		$refusal = self::site_domain_refusal($node, $domain);
		if ($refusal !== null) {
			error_log('ManagedNode: node ' . (int)$node->key . ' reported site domain ' . $domain . ' in its ' . $source
				. ', but ' . $refusal . '; its site address is left empty');
			return 'taken';
		}
		$url = 'https://' . $domain;
		$node->set('mgn_site_url', $url);
		// A join makes its row with no address and so with uptime monitoring
		// off (there is nothing to probe yet); the first address is when the
		// site can be watched, so a site that stops answering opens an
		// incident. A dormant copy, or a row being installed, stays unwatched.
		if ($node->is_operational() && !(int)$node->get('mgn_copy_of_node_id')) {
			$node->set('mgn_uptime_enabled', true);
		}
		return 'filled';
	}

	/**
	 * Why $node may not take https://$domain as its site address, or null when
	 * it may: this management node's own address (that row is the plane's
	 * own), or an address another live node holds, unless the two are a copy
	 * and its source. Shared by the status check's fill of an empty address
	 * and the node page's Update the address button.
	 */
	public static function site_domain_refusal($node, string $domain): ?string {
		$url = 'https://' . $domain;
		$own = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
		if (strcasecmp($own, $url) === 0) {
			return 'it is this management node\'s own address';
		}
		$copy_of = (int)$node->get('mgn_copy_of_node_id');
		foreach (array($url, $url . '/') as $candidate) {
			foreach (new MultiManagedNode(array('mgn_site_url' => $candidate, 'deleted' => false)) as $holder) {
				if ((int)$holder->key === (int)$node->key) {
					continue;
				}
				if (!$holder->holds_site_address()) {
					continue;
				}
				$pair = ($copy_of && (int)$holder->key === $copy_of)
					|| ((int)$holder->get('mgn_copy_of_node_id') === (int)$node->key && $node->key);
				if (!$pair) {
					return 'node ' . (int)$holder->key . ' already holds that address';
				}
			}
		}
		return null;
	}

	/**
	 * The domain this node's agent last reported (check_status site_domain,
	 * in mgn_last_status_data) when it differs from the site address on
	 * record, or null when they agree, nothing was reported, or the record
	 * has no address (the status check fills an empty one itself). The site
	 * moved (manage_domain.sh) and the record did not follow: the node page
	 * offers to update it.
	 */
	public function reported_site_domain_mismatch(): ?string {
		$current = rtrim(trim((string)$this->get('mgn_site_url')), '/');
		if ($current === '') {
			return null;
		}
		$status = $this->get('mgn_last_status_data');
		if (is_string($status)) {
			$status = json_decode($status, true);
		}
		$domain = self::valid_site_domain(is_array($status) ? ($status['site_domain'] ?? null) : null);
		if ($domain === null || strtolower((string)parse_url($current, PHP_URL_HOST)) === $domain) {
			return null;
		}
		return $domain;
	}

	/**
	 * Whether this node is a management node — a site with the Server Manager
	 * plugin active, so it has a Publish page and an upgrades table it serves
	 * releases from. Read from the node's own report — at poll
	 * (mgn_agent_server_manager) first, since every node polls and nothing
	 * runs check_status routinely, then the check_status blob
	 * (server_manager_active) — never inferred: every agent compiles the
	 * publish_upgrade primitive in, so its vocabulary cannot tell a plane from
	 * a plain site. A node that has not reported the fact (an agent that
	 * predates it) is not one, so the publish action is never offered on a
	 * guess; its next poll settles it.
	 */
	public function is_management_node(): bool {
		// The plane's own record: the code answering IS the Server Manager
		// plugin, active here. Nothing to report, and no first-release
		// deadlock — the release that carries the reporting agent is published
		// from this page before any agent has reported.
		if ($this->is_self()) {
			return true;
		}
		$at_poll = (string)$this->get('mgn_agent_server_manager');
		if ($at_poll !== '') {
			return $at_poll === 'active';
		}
		return self::is_management_node_from($this->get('mgn_last_status_data'));
	}

	/** Whether this record is this management node's own — the rule self_node() finds it by. */
	public function is_self(): bool {
		// Either scheme, as self_node() matches.
		$own = preg_replace('#^https?://#i', '', rtrim((string)LibraryFunctions::get_absolute_url(), '/'));
		$site = preg_replace('#^https?://#i', '', rtrim(trim((string)$this->get('mgn_site_url')), '/'));
		return $own !== '' && strcasecmp($site, $own) === 0;
	}

	/** The rule is_management_node() applies, over a status-data array or its JSON. */
	public static function is_management_node_from($status_data): bool {
		if (is_string($status_data)) {
			$status_data = json_decode($status_data, true);
		}
		return is_array($status_data) && ($status_data['server_manager_active'] ?? null) === true;
	}

	/**
	 * Where the node's site takes its releases from, as its last status check
	 * read its upgrade_source setting: a host name, 'ip' for an address (the
	 * agent sends no address), or '' when it has not said or has none set.
	 */
	public function reported_upgrade_source(): string {
		$data = $this->get('mgn_last_status_data');
		$data = is_string($data) ? json_decode($data, true) : $data;
		if (!is_array($data) || !is_array($data['settings'] ?? null)) {
			return '';
		}
		$settings = JobResultProcessor::status_settings($data['settings'], $data['themes'] ?? null);
		$source = strtolower((string)($settings['upgrade_source'] ?? ''));
		return in_array($source, array('', 'unset', 'other'), true) ? '' : $source;
	}

	/**
	 * The other site this node takes its releases from, or '' when it takes
	 * them from this management node or has not said. Pure.
	 */
	public static function source_elsewhere(string $reported, string $own_host): string {
		$own = strtolower(trim($own_host));
		return $reported !== '' && $own !== '' && $reported !== $own ? ($reported === 'ip' ? 'an IP address' : $reported) : '';
	}

	/** Whether the node has said anything about Server Manager at all, at poll or in check_status. */
	public function reports_management_status(): bool {
		if ($this->is_self()) {
			return true;
		}
		if ((string)$this->get('mgn_agent_server_manager') !== '') {
			return true;
		}
		$status_data = $this->get('mgn_last_status_data');
		if (is_string($status_data)) {
			$status_data = json_decode($status_data, true);
		}
		return is_array($status_data) && array_key_exists('server_manager_active', $status_data);
	}

	/**
	 * This site's own node: the row whose site URL is this site's address, on
	 * either scheme. The scheme is left out of the match because headless code
	 * learns it from what requests arrived on (LibraryFunctions::detect_protocol()):
	 * matched with it, one plain-http request made a scheduled pass miss its own
	 * row, and every incident only this node raises cleared and came back.
	 */
	public static function self_node() {
		$own = strtolower(preg_replace('#^https?://#i', '', rtrim((string)LibraryFunctions::get_absolute_url(), '/')));
		if ($own === '') {
			return null;
		}
		// Host names are not case-sensitive: matched as is_self() matches.
		foreach (new MultiManagedNode(['deleted' => false], ['mgn_managed_node_id' => 'ASC']) as $node) {
			$site = strtolower(preg_replace('#^https?://#i', '', rtrim(trim((string)$node->get('mgn_site_url')), '/')));
			if ($site === $own) {
				return $node;
			}
		}
		return null;
	}

	/**
	 * The management node this site's own agent is connected to, or null when
	 * this site is managed by nobody. Read from the join state the agent
	 * writes for the Management Node page: a site that is another plane's node
	 * cannot also be its own, so its releases are published from that plane's
	 * node detail page, and this is how the Publish page knows to say so.
	 */
	public static function managed_by() {
		$state = json_decode((string)Globalvars::get_instance()->get_setting('agent_join_state'), true);
		return self::managed_by_from(is_array($state) ? $state : null);
	}

	/** The rule managed_by() applies, over the decoded state, so it can be tested without settings. */
	public static function managed_by_from($state) {
		if (!is_array($state) || ($state['status'] ?? '') !== 'connected') {
			return null;
		}
		$url = rtrim(trim((string)($state['url'] ?? '')), '/');
		return $url === '' ? null : $url;
	}

	/** What removing this node also did, in plain words, for the page that asked. */
	private $removal_notes = [];

	/**
	 * Removing a node ends the dashboard's work on its site.
	 *
	 * Both ways a node leaves the dashboard end here: Hide from Dashboard,
	 * and the record's removal once a permanent deletion is verified. The
	 * site's other records go first, so a failure leaves the node listed and
	 * the removal can simply be asked again.
	 */
	/** Set by hide() for the length of its soft_delete(). */
	private $keeps_server = false;

	/**
	 * Hide from Dashboard: soft_delete(), with the node's cloud server kept on
	 * record, since the site goes on running there (release_site_records(),
	 * B71). The other ways a node leaves the dashboard let its machine go
	 * (a discarded copy, the old server of a switch-over, a container the
	 * host removed) and call soft_delete() itself.
	 */
	public function hide() {
		$this->keeps_server = true;
		try {
			return $this->soft_delete();
		} finally {
			$this->keeps_server = false;
		}
	}

	function soft_delete() {
		// One transaction: a step that fails leaves the node on the dashboard
		// with every record it had, never its order's record gone and the node
		// still shown.
		return DbConnector::transaction(function () {
			$this->removal_notes = $this->key ? $this->release_site_records(!$this->keeps_server) : [];
			if ($this->key) {
				$withdrawn = $this->withdraw_open_jobs();
				if ($withdrawn > 0) {
					$this->removal_notes[] = $withdrawn . ' unfinished job' . ($withdrawn === 1 ? ' was' : 's were') . ' cancelled.';
				}
				// No new backups go anywhere for a node that is gone; what it has
				// stays where it is until someone deletes it from the target.
				$drained = StorageSpace::drain_owner(StorageSpace::OWNER_NODE, (int)$this->key);
				if ($drained && ($t = $drained->target())) {
					$this->removal_notes[] = 'Its backups stay on "' . $t->get('bkt_name') . '"; delete them from that target\'s Stored Backups when they are no longer wanted.';
				}
			}
			$host_id = (int)$this->get('mgn_mgh_managed_host_id');
			$done = parent::soft_delete();
			// The last site or host agent to leave a Docker box leaves no group behind.
			// A host's own machine is named by the host record and is not always
			// placed on it, so the records that name this node are asked too.
			$host_ids = $host_id > 0 ? array($host_id => true) : array();
			if ($this->key) {
				$q = DbConnector::GetPreparedStatement(
					'SELECT mgh_managed_host_id FROM mgh_managed_hosts WHERE mgh_mgn_managed_node_id = ? AND mgh_delete_time IS NULL');
				$q->execute(array((int)$this->key));
				foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $named_by) {
					$host_ids[(int)$named_by] = true;
				}
			}
			$retired = false;
			foreach (array_keys($host_ids) as $id) {
				$retired = ManagedHost::retire_if_empty($id) || $retired;
			}
			if ($retired) {
				$this->removal_notes[] = 'Its Docker host had nothing left on it and was removed from the dashboard too.';
			}
			return $done;
		});
	}

	/**
	 * Cancel this node's jobs that never finished. Once the node is gone its
	 * agent is refused (AgentChannelEndpoint answers "Unknown node."), so a
	 * pending job is never claimed and a running one never reports: left
	 * alone they stay open forever, and anything waiting on them waits too.
	 *
	 * @return int how many were cancelled
	 */
	public function withdraw_open_jobs(): int {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"UPDATE mjb_management_jobs
			 SET mjb_status = 'cancelled',
			     mjb_error_message = 'The node was removed from the dashboard before this job finished.',
			     mjb_completed_time = now(),
			     mjb_update_time = now()
			 WHERE mjb_mgn_managed_node_id = ?
			   AND mjb_status IN ('queued', 'pending', 'running')
			   AND mjb_delete_time IS NULL");
		$q->execute([(int)$this->key]);
		return $q->rowCount();
	}

	/**
	 * Permanent deletion cancels the node's unfinished jobs (withdraw_open_jobs),
	 * gives up the data root keys held for its machine (let_go, B69), waits for
	 * a running incident pass and keeps the next one out until it
	 * commits. A pass lists the nodes and then opens incidents
	 * on them; a node deleted in between would otherwise get an incident after
	 * its own incidents were deleted, one whose node no longer exists.
	 */
	public function permanent_delete($debug = false) {
		$db = DbConnector::get_instance()->get_db_link();
		$own = !$debug && !$db->inTransaction();
		if ($own) {
			$db->beginTransaction();
		}
		try {
			if (!$debug) {
				// A pass over many nodes can hold it past a page's time limit.
				DbConnector::without_time_limits(function () use ($db) {
					$db->query('SELECT pg_advisory_xact_lock(' . IncidentReconciler::LOCK_KEY . ')');
				});
				$this->withdraw_open_jobs();
				// Before the row goes and its escrow rows lose their node (B69).
				DataRootEscrowSync::let_go($this);
			}
			$done = parent::permanent_delete($debug);
			if ($own) {
				$db->commit();
			}
			return $done;
		} catch (Throwable $e) {
			if ($own && $db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
	}

	public function removal_notes(): array {
		return $this->removal_notes;
	}

	/**
	 * Restore to Dashboard. The node is listed and its agent accepted again,
	 * and the backup space its removal drained takes its backups again when
	 * nothing else is active for it. Nothing else is reversed: cancelled jobs
	 * stay cancelled, a removed provisioning record stays removed, a parked
	 * domain stays parked.
	 */
	function undelete() {
		$taken = new MultiManagedNode(['slug' => (string)$this->get('mgn_slug'), 'deleted' => false]);
		foreach ($taken as $other) {
			if ((int)$other->key !== (int)$this->key) {
				throw new DisplayableUserException('Another site now uses the slug ' . $this->get('mgn_slug')
					. '. Nothing was restored.');
			}
		}
		$db = DbConnector::get_instance()->get_db_link();
		$own = !$db->inTransaction();
		if ($own) {
			$db->beginTransaction();
		}
		try {
			$done = parent::undelete();
			// A container site goes back on its Docker host, whose record may have
			// been retired when the box emptied.
			if (trim((string)$this->get('mgn_container_name')) !== '' && trim((string)$this->get('mgn_host')) !== '') {
				ManagedHost::place_node($this);
			}
			if (!$this->get('mgn_skip_joinery_checks') && !StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$this->key)) {
				foreach (StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$this->key) as $space) {
					if ($space->is_draining()) {
						$space->set('sps_state', StorageSpace::STATE_ACTIVE);
						$space->set('sps_draining_time', null);
						$space->save();
						break;
					}
				}
			}
			if ($own) {
				$db->commit();
			}
			return $done;
		} catch (Throwable $e) {
			if ($own && $db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
	}

	/**
	 * Remove the node for good, live or hidden. A live one's site records are
	 * released first, as hiding it would (a bought domain is parked for its
	 * buyer, a subscription still billing is named); then every record it
	 * owns goes by the deletion rules, its jobs and backup space included.
	 * One transaction. The guards that decide whether it may go are
	 * NodeRemoval's; this is only the removal.
	 *
	 * @return string[] what releasing its site records did, when it was live
	 */
	public function remove_permanently(): array {
		$db = DbConnector::get_instance()->get_db_link();
		$own = !$db->inTransaction();
		if ($own) {
			$db->beginTransaction();
		}
		try {
			$notes = $this->get('mgn_delete_time') ? [] : $this->release_site_records();
			if (DataRootEscrowSync::let_go($this) > 0) {
				$notes[] = 'This management node no longer holds its encrypted data root\'s key: if the machine still runs, it opens only with its recovery key after a reboot.';
			}
			// The host records this node leaves: its placement, and any host it
			// is the agent of (linked from the host's side, and unlinked by the
			// delete). Read before the delete clears those links.
			// host id => whether this node is its agent, removed for good now.
			$host_ids = array();
			if ((int)$this->get('mgn_mgh_managed_host_id') > 0) {
				$host_ids[(int)$this->get('mgn_mgh_managed_host_id')] = false;
			}
			foreach (new MultiManagedHost(array('mgh_mgn_managed_node_id' => (int)$this->key, 'deleted' => false)) as $agent_of) {
				$host_ids[(int)$agent_of->key] = true;
			}
			$this->permanent_delete();
			foreach ($host_ids as $host_id => $agent_removed) {
				if (ManagedHost::retire_if_empty($host_id, $agent_removed)) {
					$notes[] = 'Its host record had nothing left on it and was removed from the dashboard too.';
				}
			}
			if ($own) {
				$db->commit();
			}
			return $notes;
		} catch (Throwable $e) {
			if ($own && $db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
	}

	/**
	 * Why this site may not be hidden or removed yet, or '' when it may: a
	 * hosting subscription this site's store sold still bills its buyer. The
	 * hosting ends by cancelling it (the buyer's Subscriptions, or a refund
	 * and cancel from the order), which runs the grace and shutdown the buyer
	 * was promised; removing the site first would leave them paying for a
	 * site that is gone from their page. A held site's removal cancels its own
	 * subscription (HostedHeldRemoval) and is not refused here.
	 */
	public function hosting_billing_refusal(): string {
		if (!$this->key) {
			return '';
		}
		// Removed provisions too: a node hidden before this check existed had
		// its provision removed with the subscription still billing, and
		// Remove Permanently must not let that go unnoticed.
		foreach (new MultiCustomerCloudProvision(['cvp_mgn_managed_node_id' => (int)$this->key]) as $provision) {
			$item = $provision->paying_line();
			if ($item === null || !$item->get('odi_is_subscription') || $item->subscription_is_cancelled()
					|| !in_array((string)$item->get('odi_subscription_status'), ['active', 'trialing', 'grace_period', 'past_due', 'suspended'], true)) {
				continue;
			}
			return 'The hosting subscription for ' . $provision->get('cvp_domain') . ' (order '
				. (int)$item->get('odi_ord_order_id') . ') ' . ($item->is_suspended() ? 'is only suspended at PayPal, which can bill its buyer again' : 'still bills its buyer') . '. End the hosting first: cancel the '
				. 'subscription on the buyer\'s user page under Subscriptions, or refund and cancel it from the order. '
				. 'Nothing was changed.';
		}
		return '';
	}

	/**
	 * Let go of what the provisioning task keeps working on for this site.
	 *
	 * Left alone, a removed site's hosting order kept its pipeline running:
	 * seeding and install-password jobs for a node nobody tracks, a hosted
	 * trial that would run out and try to power off a machine already gone,
	 * and a domain step asking the removed node to prepare mail every tick.
	 *
	 * - The order's provisioning record and its hosted trial are removed.
	 * - Hidden, not removed for good ($for_good false), the site still runs
	 *   on its server, so the server stays recorded: an adopted record
	 *   (no order, never billed, no trial) takes the order record's place
	 *   (keep_server_link()), and one that was adopted already is kept. The
	 *   escrow holder's Tier 2 check, reverse DNS and an address swap find
	 *   the server through it, before and after Restore to Dashboard (B71).
	 *   A site in a container runs on its Docker host's server, so that
	 *   record goes on the host's node, and none on the site's.
	 * - A domain bought for the site is kept: the buyer is its registrant,
	 *   and the record carries its renewals and its hand-over. One still being
	 *   bought or wired up is parked for a person on the Domains page, with
	 *   the reason; an active one needs no server and is left as it is.
	 * - Billing is never touched here. A subscription still charging for the
	 *   hosting is named, so whoever removed the site can cancel it from the
	 *   buyer's user page (its Subscriptions panel).
	 *
	 * Safe to run again: it only acts on what is still live.
	 *
	 * @return string[] one plain sentence per thing it did or found.
	 */
	public function release_site_records(bool $for_good = true): array {
		$notes = [];
		foreach (new MultiCustomerCloudProvision(['cvp_mgn_managed_node_id' => (int)$this->key, 'deleted' => false]) as $provision) {
			$domain = (string)$provision->get('cvp_domain');
			if (!$for_good && (string)$provision->get('cvp_install_mode') === 'adopted') {
				// The server alone, with no order behind it: nothing to let go of.
				continue;
			}
			$trial = HostedTrial::for_provision($provision->key);
			if ($trial !== null) {
				$trial->soft_delete();
			}
			$provision->soft_delete();
			$notes[] = 'The provisioning record for ' . $domain . ($trial !== null ? ' and its hosted trial were' : ' was') . ' removed.';
			if (!$for_good && ($kept = $this->keep_server_link($provision)) !== '') {
				$notes[] = $kept;
			}

			$item = $provision->paying_line();
			if ($item !== null) {
				if ($item->get('odi_is_subscription') && !$item->get('odi_subscription_cancelled_time')
						&& in_array((string)$item->get('odi_subscription_status'), ['active', 'trialing', 'grace_period'], true)) {
					$notes[] = 'Its hosting subscription (order ' . (int)$item->get('odi_ord_order_id')
						. ') is still active and still bills the buyer: if the hosting has ended, cancel it on the buyer\'s user page, under Subscriptions.';
				}
			}
		}
		foreach (new MultiRegisteredDomain(['rdm_mgn_managed_node_id' => (int)$this->key, 'deleted' => false]) as $domain) {
			if ($domain->park_for_removed_site($this)) {
				$notes[] = $domain->get('rdm_domain') . ' is kept for its buyer and parked on the Domains page.';
			}
		}
		return $notes;
	}

	/**
	 * The server a removed order record named, recorded again as adopted, as
	 * Adopt cloud server records one (CloudServerAdoption::adopt): the same
	 * account, instance, addresses and region, and no order, trial, buyer,
	 * password or mail leg, so nothing is billed, seeded or powered off for
	 * it. No provider is asked: this is the server this node already had.
	 *
	 * The record is the machine's, so it goes on the machine's node: this
	 * node for a site on its own server, its Docker host's node for a site in
	 * a container (escrow, reverse DNS and an address swap are the host's).
	 * A host already on record keeps its record. It belongs to whoever is
	 * hiding the node, else to whoever added the cloud account it is in.
	 *
	 * @return string the sentence for the page that hid it, '' when the record
	 *                named no server or no one can own the new record
	 */
	private function keep_server_link(CustomerCloudProvision $order): string {
		$instance_id = trim((string)$order->get('cvp_instance_id'));
		if ($instance_id === '') {
			return '';
		}
		$machine = $this;
		if ((string)($order->get('cvp_docker_mode') ?: 'docker') !== 'bare-metal') {
			$machine = NodeRemoval::host_server($this);
			if ($machine === null) {
				return 'Its cloud server is its Docker host\'s, and the host has no node here, so the server is not kept on record.';
			}
			if (($held = CloudServerAdoption::existing($machine)) !== null) {
				return 'Its cloud server is its Docker host\'s, on record with the host (provision #' . (int)$held->key . ').';
			}
		}
		$user_id = (int)SessionControl::get_instance()->get_user_id();
		$oca_id = (int)$order->get('cvp_oca_operator_cloud_account_id');
		if ($user_id <= 0 && $oca_id > 0) {
			$user_id = (int)(new OperatorCloudAccount($oca_id, TRUE))->get('oca_added_by_usr_user_id');
		}
		if ($user_id <= 0) {
			return '';
		}
		$link = new CustomerCloudProvision(NULL);
		$link->set('cvp_origin', 'admin');
		$link->set('cvp_usr_user_id', $user_id);
		foreach (['cvp_hosting_mode', 'cvp_oca_operator_cloud_account_id', 'cvp_cca_customer_cloud_account_id', 'cvp_domain',
				'cvp_slug', 'cvp_provider', 'cvp_instance_id', 'cvp_instance_ip', 'cvp_instance_ipv6', 'cvp_region',
				'cvp_instance_type', 'cvp_provider_disk_encryption', 'cvp_data_root_encrypted'] as $field) {
			$link->set($field, $order->get($field));
		}
		if ($machine !== $this) {
			// Named as the host is, as an adoption on its node would be.
			$link->set('cvp_domain', mb_substr((string)(parse_url((string)$machine->get('mgn_site_url'), PHP_URL_HOST)
				?: $machine->get('mgn_host')), 0, 255));
			$link->set('cvp_slug', mb_substr((string)$machine->get('mgn_slug'), 0, 50));
		}
		// An adopted record is a whole machine.
		$link->set('cvp_docker_mode', 'bare-metal');
		$link->set('cvp_status', 'done');
		$link->set('cvp_install_mode', 'adopted');
		$link->set('cvp_mgn_managed_node_id', (int)$machine->key);
		$link->save();
		$link->load();
		return $machine === $this
			? 'Its cloud server stays recorded (provision #' . (int)$link->key . '), so its escrow checks, reverse DNS and address swap work as before once it is restored.'
			: 'Its cloud server is its Docker host\'s and stays recorded on the host\'s node (provision #' . (int)$link->key . '), so the host\'s escrow checks and reverse DNS work as before.';
	}

	/** A plain account name: what ssh may be handed before the @ without reading it as an option. */
	public static function is_ssh_user(string $user): bool {
		return preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,31}$/', $user) === 1;
	}

	/** A hostname, an IPv4 or an IPv6 address: letters, digits, dots, colons and hyphens, never a leading dash. */
	public static function is_ssh_host(string $host): bool {
		$host = trim($host);
		if ($host === '' || strlen($host) > 255) {
			return false;
		}
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			return true;
		}
		return preg_match('/^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)*$/', $host) === 1;
	}

	function prepare() {
		// Normalize slug to lowercase alphanumeric + hyphens
		$slug = strtolower(trim($this->get('mgn_slug')));
		$slug = preg_replace('/[^a-z0-9-]/', '-', $slug);
		$this->set('mgn_slug', $slug);

		if (empty($slug)) {
			throw new ManagedNodeException('Node slug is required.');
		}

		if (empty($this->get('mgn_name'))) {
			throw new ManagedNodeException('Node name is required.');
		}

		// The address and the name are judged when they are written, not when a
		// check, a job or an agent stores what it found: a node stored before
		// one of these rules is still reported down.
		if (empty($this->get('mgn_host'))) {
			throw new ManagedNodeException('SSH host is required.');
		}
		// Both reach ssh as one argument, user@host. escapeshellarg keeps the shell
		// out of it, but ssh itself reads an argument that starts with "-" as an
		// option, and -oProxyCommand= runs a command on this machine. So the user is
		// a plain account name and the host a hostname or IP address, nothing else
		// (specs/shell_command_audit.md U2).
		// An empty user is a node made without one (an agent join, a copy, a
		// provisioned server): the column's default, root, fills it on insert.
		$ssh_user = (string)$this->get('mgn_ssh_user');
		if ($ssh_user !== '' && $this->value_changes('mgn_ssh_user') && !self::is_ssh_user($ssh_user)) {
			throw new ManagedNodeException('SSH user must be a plain account name (letters, digits, _ . -; not starting with a dash).');
		}
		if ($this->value_changes('mgn_host') && !self::is_ssh_host((string)$this->get('mgn_host'))) {
			throw new ManagedNodeException('SSH host must be a hostname or an IP address.');
		}

		// Two live nodes never share a slug. A hidden one keeps its own, which a
		// newer node may have taken (AgentChannelEndpoint::freeSlug()).
		if (!$this->get('mgn_delete_time') && ($this->value_changes('mgn_slug') || $this->value_changes('mgn_delete_time'))) {
			foreach (new MultiManagedNode(array('slug' => $slug, 'deleted' => false)) as $ex) {
				if ($ex->key != $this->key) {
					throw new ManagedNodeException('A node with this slug already exists.');
				}
			}
		}

	}
}

class MultiManagedNode extends SystemMultiBase {
	protected static $model_class = 'ManagedNode';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['slug'])) {
			$filters['mgn_slug'] = [$this->options['slug'], PDO::PARAM_STR];
		}

		if (isset($this->options['host'])) {
			$filters['mgn_host'] = [$this->options['host'], PDO::PARAM_STR];
		}

		if (isset($this->options['host_id'])) {
			if ($this->options['host_id'] === null) {
				$filters['mgn_mgh_managed_host_id'] = "IS NULL";
			} else {
				$filters['mgn_mgh_managed_host_id'] = [$this->options['host_id'], PDO::PARAM_INT];
			}
		}

		if (isset($this->options['enabled'])) {
			$filters['mgn_enabled'] = $this->options['enabled'] ? "= true" : "= false";
		}


		// Use array_key_exists so null values (→ IS NULL) are handled correctly
		if (array_key_exists('ssl_state', $this->options)) {
			$filters['mgn_ssl_state'] = $this->options['ssl_state'] === null
				? "IS NULL"
				: [$this->options['ssl_state'], PDO::PARAM_STR];
		}

		if (array_key_exists('install_state', $this->options)) {
			$filters['mgn_install_state'] = $this->options['install_state'] === null
				? "IS NULL"
				: [$this->options['install_state'], PDO::PARAM_STR];
		}

		return $this->_get_resultsv2('mgn_managed_nodes', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
