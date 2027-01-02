<?php
/**
 * ManagementJob - A queued, running, or completed server management operation.
 *
 * @version 1.56 - data_root_encrypt has no claim budget: there is no such job
 * @version 1.55 - publish_upgrade has a claim budget above its two hours
 * @version 1.54 - build_own_agent has a claim budget above its fifteen minutes; rerun() makes a publish, and
 *                 the agent's own build, through ApplyAndPublish like a first press: one at a time, the agent
 *                 first (a re-run of a publish used to be queued beside one already under way)
 * @version 1.53 - an idle claim fails only a hand-out older than IDLE_CLAIM_GRACE_SECONDS
 * @version 1.52 - update_database has a claim budget above its half-hour timeout
 * @version 1.51 - rerun() refuses a word asked at most once in a while (site_validations) inside that while
 * @version 1.51 - a completed routine job (ROUTINE_TYPES) is deleted after server_manager_routine_job_retention_days
 * @version 1.50 - no step list is run any more (the SSH install executor is gone, specs/server_rollouts.md D9): createJob()
 *                 refuses every one, and BOOTSTRAP_JOB_TYPES is gone
 * @version 1.49 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.48 - decommission_held_site's claim budget: the teardown and the host's hold check
 * @version 1.47 - latestForNode() takes before_id: the run before a given one
 * @version 1.46 - ROUTINE_TYPES and option hide_routine: a completed never_do_check (every five minutes)
 *                 is left out of job lists unless its type is asked for (filterTypes offers it); a failed one still shows
 * @version 1.45 - largest_files joins LOG_EXCERPT_TYPES: its file names age out with the other excerpts
 * @version 1.44 - site_converger joins LOG_EXCERPT_TYPES: its converger log lines age out with the other excerpts
 * @version 1.43 - Re-run of a probe job (check_status by probe, edge_vs_origin) measures again and files a new completed
 *                 job; it used to refuse as a job with no steps. edge_vs_origin is a filterable job type
 * @version 1.42 - site_log_count is a filterable job type, and its sample lines expire with the other log excerpts
 * @version 1.41 - claim budget for install_security_updates (the agent's 60 minutes: the wait for another package
 *                 run, the list refresh and the updater, each bounded by the script)
 * @version 1.40 - claim budget for recreate_site, one site's container replaced on its host (the agent's 32 minutes:
 *                 every call into the site, the build, two stops and two waits bounded; multi_tenant_host_hardening D9)
 * @version 1.39 - claim budgets for site_install and discard_copy, a copy onto a host's install and removal
 * @version 1.38 - claim budgets for data_root_encrypt, data_root_decrypt and data_root_rekey (their starts)
 * @version 1.37 - a claim that never reports is LOST, never requeued: failStaleClaims() (was requeueStaleClaims)
 *                 fails a job past its budget, markLost() fails a node's running jobs when its agent says it is
 *                 idle or an operator says so, both with mjb_agent_outcome 'lost' so a result that arrives
 *                 later still lands. A requeue re-ran work that had already happened: getjoinery's data root
 *                 move (job 536, 10-10) finished, its one result post failed, and the requeue would have run
 *                 the move again four hours later, unattended. MAX_CLAIM_ATTEMPTS removed.
 * @version 1.36 - data_root_migrate's claim budget: the agent's four hours, plus room (one_data_root WP4)
 * @version 1.35 - a node removed for good takes its jobs (cascade, was null); MultiManagementJob option
 *                 node_listed leaves out a hidden node's jobs
 * @version 1.34 - mjb_svr_shelf_run_id: the broker run a backup or re-upload job took
 * @version 1.33 - activeOrRecentForNode: a job the node answered inside the window is cover whatever the
 *                 answer. A refused or failed one counted for nothing, so the hourly refresh asked dev for
 *                 a host_report every minute for five days (923 refusals, 10-02..10-07) — a repeat a minute
 *                 later gets the same answer
 * @version 1.32 - hold_words(): who held a container stopped, when and why, from the newest job that changed
 *                 the hold (multi_tenant_docker_hosts WP7)
 * @version 1.31 - decommission_moved_site's claim budget: the teardown and the host's proof, no approval wait
 *                 (site_copy.md WP14)
 * @version 1.30 - copy_take_key's claim budget: the owner's hour at the copy's own page inside it
 *                 (site_copy.md WP10)
 * @version 1.29 - copy_export's claim budget (its owner's approval window inside it) and copy_stage's; copy_stage
 *                 and copy_import carry the chain ceiling (site_copy.md WP4)
 * @version 1.28 - copy_restore's claim budget: restore_chain's work (2h20m) and slack, with no approval
 *                 window (site_copy.md WP2)
 * @version 1.27 - site_quiet's claim budget: 18m against the node's 16m (lock wait, then the wait for
 *                 command-line PHP) (site_copy.md WP5)
 * @version 1.26 - stage_chain and verify_backup take a whole long chain (agent 1.45.0): up to CHAIN_LINKS_MAX
 *                 links under CHAIN_PARAMS_BYTES; params_ceiling() names each word's ceiling and
 *                 createPrimitiveJob checks it
 * @version 1.25 - file_head joins LOG_EXCERPT_TYPES: a configuration excerpt read behind the owner's switch ages
 *                 out on the same window.
 * @version 1.24 - unit_journal joins LOG_EXCERPT_TYPES: a unit's journal lines age out on the same
 *                 window as a site log's, because they are the same kind of thing
 * @version 1.23 - MAX_PARAMS_BYTES is 60 KiB, 4 KiB under the 64 KiB job body an agent reads (the
 *                 wrapper around the params is ~150 bytes), so a Bring them back page fills the body
 *                 with links (specs/implemented/backup_offloaded_files.md § Restore); agent 1.38.0 matches it
 * @version 1.22 - restore_objects has a claim budget sized to the agent's declared two hours
 * @version 1.21 - site_log and log_table_tail are filterable job types, and their excerpts have a retention
 *                window: purgeLogExcerpts blanks the result and output of completed log jobs older than
 *                server_manager_log_excerpt_retention_days and keeps the row (specs/agent_log_access.md §4)
 * @version 1.20 - host_converge is a filterable job type with a claim budget sized to the agent's fifteen
 *                minutes (the runner's ten-minute lock wait plus the installer)
 * @version 1.19 - host_report is a filterable job type (the default claim budget covers its minute)
 * @version 1.18 - verify_backup has a claim budget sized to the agent's declared three hours
 * @version 1.17 - createJob() refuses a step list for anything but a bootstrap job. The agent's local
 *                 queue is gone, so InstallJobExecutor is the only step executor left and a step
 *                 list filed under any other type would sit 'pending' for ever
 * @version 1.16 - transcript(): the output as a person reads it. A script primitive's result reaches
 *                 mjb_output as an envelope with the transcript inside as one JSON string; the job
 *                 page and the live poll show the transcript, not the envelope
 * @version 1.15 - publish_upgrade has a claim budget: it is a primitive of the plane's own agent
 * @version 1.14 - BOOTSTRAP_JOB_TYPES: retire_install_password joins install_node as a job the plane
 *                 runs itself over the provision's sealed password, so both start 'queued'
 * @version 1.13 - rerun(): a new job carrying this job's work in whichever shape it has. A
 *                  primitive job re-run through createJob(steps) lost its envelope and
 *                  completed green having done nothing; rerun() copies the envelope
 * @version 1.12 - backup_database and backup_project leave the job-type filter (retired ops)
 * @version 1.11 - createFromBuild routes a probe envelope to NodeHealthProbe, which completes it
 *                 in-request and files an already-finished row
 * @version 1.10 - claim budgets for the three restore primitives, set before anything can
 *                 dispatch them: the plane must never give up on a restore the node is still
 *                 running, and a restore is the worst job to hand out twice
 * @version 1.9 - a claim budget for apply_update, which works for up to an hour on the node
 * @version 1.8 - activeOrRecentForNode: the dedupe test for work the plane queues on its own, so a
 *                reconciler that notices a condition fleet-wide queues one job per node, not per notice
 * @version 1.7 - mjb_agent_outcome records the wire outcome verbatim, so a refusal is countable
 *                without matching the text of an error message
 * @version 1.6 - primitive jobs for the agent channel: createPrimitiveJob, claim/report, and the
 *                claim timeout that returns an unreported job to pending instead of wedging it
 * @version 1.6 - run_command and the copy_database types leave filterTypes (A1/A3 retirement);
 *                list_backups joins it. Historical rows of retired types still render
 * @version 1.5 - run_command joins filterTypes (node console)
 * @version 1.4
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class ManagementJobException extends SystemBaseException {}

class ManagementJob extends SystemBase {
	public static $prefix = 'mjb';
	public static $tablename = 'mjb_management_jobs';
	public static $access_class = 'config';
	public static $pkey_column = 'mjb_management_job_id';

	public static $json_vars = array('mjb_commands', 'mjb_parameters', 'mjb_result');

	/**
	 * The log excerpts a site_log or log_table_tail job returned do not live on
	 * this plane for good. The standard retention sweep (docs/scheduled_tasks.md
	 * § Retention windows) hands the window to purgeLogExcerpts, which blanks
	 * the excerpt and keeps the row: the job stays on the record, the redacted
	 * lines it carried go.
	 *
	 * A completed routine job (ROUTINE_TYPES) is no record of anything: what it
	 * found is on its node, and there is one per machine every few minutes. Its
	 * row is deleted. One that failed stays.
	 */
	public static $retention_policy = array(
		array(
			'key'            => 'log_excerpts',
			'label'          => 'Log excerpts',
			'purge_method'   => 'purgeLogExcerpts',
			'window_setting' => 'server_manager_log_excerpt_retention_days',
		),
		array(
			'key'            => 'routine_jobs',
			'label'          => 'Routine server checks',
			'purge_method'   => 'purgeRoutineJobs',
			'window_setting' => 'server_manager_routine_job_retention_days',
		),
	);

	/**
	 * Jobs this plane runs on a short clock, whose completed rows would bury
	 * every other job in a list (the never-do check, every five minutes). Lists
	 * leave them out with hide_routine; a failed one still shows.
	 */
	const ROUTINE_TYPES = array('never_do_check');

	/** The job types whose result is a log excerpt and is blanked on its window (purgeLogExcerpts). */
	const LOG_EXCERPT_TYPES = array('site_log', 'site_log_count', 'log_table_tail', 'unit_journal', 'file_head', 'site_converger', 'largest_files');

	public static $field_specifications = array(
		'mjb_management_job_id'                => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'mjb_mgn_managed_node_id'      => array('type'=>'int8'),
		'mjb_job_type'          => array('type'=>'varchar(50)', 'required'=>true, 'is_nullable'=>false),
		'mjb_status'            => array('type'=>'varchar(20)', 'is_nullable'=>false, 'default'=>'pending'),
		'mjb_commands'          => array('type'=>'jsonb', 'is_nullable'=>false),
		'mjb_parameters'        => array('type'=>'jsonb'),
		'mjb_output'            => array('type'=>'text'),
		'mjb_result'            => array('type'=>'jsonb'),
		'mjb_current_step'      => array('type'=>'int4', 'default'=>'0'),
		// How many times a node agent has claimed this job without reporting a
		// terminal result. A claim that never comes back — a crashed agent, a
		// lost network, a replayed claim — would otherwise leave the job wedged
		// in 'running' forever, holding the per-node concurrency lock with it.
		'mjb_claim_attempts'    => array('type'=>'int4', 'default'=>'0', 'is_nullable'=>false),
		// The outcome a node agent reported, verbatim from the wire:
		// completed | failed | refused. NULL for every job no node agent
		// reported on — including a primitive job this plane gave up on after
		// repeated lost claims, because in that case the node never said
		// anything and recording a verdict for it would be inventing one.
		//
		// mjb_status stays the three-value vocabulary every dashboard filter
		// and status consumer already understands, so a refusal reads as the
		// terminal failure it is. But a refusal is ALSO a distinct fact: once
		// operate and destructive primitives are dispatched, a rise in
		// refusals is an attack or misconfiguration signal, and volume
		// anomalies are supposed to be legible (§3.5.6). A signal that can
		// only be found by matching a substring of a human-readable message is
		// not a signal, so the machine-readable answer lives here.
		'mjb_agent_outcome'     => array('type'=>'varchar(16)'),
		'mjb_total_steps'       => array('type'=>'int4'),
		'mjb_error_message'     => array('type'=>'text'),
		// The backup storage run this job took through the broker, when it took
		// one (specs/storage_targets.md §4): a node's backup or re-upload.
		'mjb_svr_shelf_run_id'  => array('type'=>'int8'),
		'mjb_external_order_item_id' => array('type'=>'int8'),
		'mjb_created_by'        => array('type'=>'int8'),
		'mjb_started_time'      => array('type'=>'timestamp(6)'),
		'mjb_completed_time'    => array('type'=>'timestamp(6)'),
		'mjb_create_time'       => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'mjb_update_time'       => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'mjb_delete_time'       => array('type'=>'timestamp(6)'),
	);

	protected static $foreign_key_actions = [
		// A node's job history is its own: a node removed for good takes it.
		'mjb_mgn_managed_node_id' => ['action' => 'cascade'],
		'mjb_created_by'  => ['action' => 'null', 'source_table' => 'usr_users'],
		'mjb_svr_shelf_run_id' => ['action' => 'null'],
	];

	/**
	 * A builder result that is not a primitive: refused, always. Nothing runs
	 * a step list. The agent's local queue that ran any step list as root on
	 * the management node is gone, and so is the plane-side executor that ran
	 * a new server's install over SSH (a server installs itself from its first
	 * boot, specs/server_rollouts.md D9). A step list filed as a job would
	 * sit 'pending' for ever on a dashboard that shows it as waiting, so a
	 * builder that returns one breaks its caller here, at the moment it is
	 * wrong. The fix is always the same: give the operation a primitive, and
	 * file it with createFromBuild().
	 *
	 * @throws Exception always
	 */
	static function createJob($node_id, $job_type, $steps, $parameters, $created_by) {
		// A primitive envelope buried as a step list would be stored where
		// isPrimitiveJob() cannot see it, and the agent dies on it with
		// "cannot unmarshal object into ... []main.Step". It took the nightly
		// fleet backup off every paired node once.
		if (is_array($steps) && isset($steps['primitive'])) {
			throw new Exception(
				"createJob() was handed a primitive envelope for '{$job_type}' — it would be stored "
				. "where isPrimitiveJob() cannot see it and the node would refuse to parse it. "
				. "Call ManagementJob::createFromBuild() instead; it stores either shape correctly."
			);
		}
		throw new Exception(
			"createJob() was handed a step list for '{$job_type}', which nothing will run. Every operation "
			. "reaches a node as a primitive over the signed channel — give '{$job_type}' a "
			. "build_{$job_type}_primitive method."
		);
	}

	// ── The agent channel (specs/agent_on_node_architecture.md §3.1) ──

	/**
	 * A claim not reported within this many seconds is treated as lost — the
	 * floor, used for any primitive without its own entry below.
	 */
	const CLAIM_TIMEOUT_SECONDS = 900;

	/**
	 * How long each primitive is allowed to hold a claim, in seconds.
	 *
	 * MUST NOT be shorter than the deadline the agent applies to itself. If the
	 * plane gives up first it fails, as lost, a job that is still running: the
	 * card says a backup or a move failed while it is in fact still working, and
	 * the node's lock is freed for the next job while it does. (A job is never
	 * handed out twice — failStaleClaims — so the older risk, a second copy of
	 * the work started over the first, is gone.) The agent is the authority on how
	 * long its own primitives may take (primitives.Primitive.Timeout, compiled
	 * in); these are that value plus room for the result to be posted, and
	 * primitive_transport_parity_test asserts none of them has fallen behind the
	 * agent's own declaration.
	 *
	 * Anything absent gets CLAIM_TIMEOUT_SECONDS, which suits every primitive
	 * that reads a directory or writes one small file.
	 */
	const PRIMITIVE_CLAIM_BUDGETS = [
		'backup_run'            => 15720, // 4h20m + slack
		'upload_backup'         => 5220,  // 85m + slack
		'run_plugin_installers' => 1020,  // 15m + slack
		'update_database'       => 1920,  // 30m + slack: an index built on a large table
		// 15m + slack, the same runner in its single-installer mode: up to
		// ten minutes waiting for the runner lock behind the timer or an
		// upgrade, then host_housekeeping.sh, which may apt-install fail2ban.
		'host_converge'         => 1020,
		// 16m + slack: site_quiet waits up to ten minutes for the runner lock,
		// then up to five for the web user's command-line PHP to finish.
		'site_quiet'            => 1080,
		// 60m + slack. An upgrade downloads a release, deploys it, runs
		// migrations, runs the deploy-tier suite against the deployed tree and
		// then every host installer. Failing one that is still running would
		// free the node for a second job mid-deploy, which is the worst
		// moment on the list to do it twice.
		'apply_update'          => 4200,
		// 2h + slack. The management node's own release build: the deploy
		// gate, an agent cross-compile when its source moved, the site container
		// engine when its pins changed (the long one), the archives, the signed
		// manifests. Failing one mid-run would free the node for a second
		// publish of the same number over the first.
		'publish_upgrade'       => 7500,
		// 15m + slack. This site's agent compiling itself: seconds from a warm
		// cache, the compiler and every module fetched first from a cold one.
		// Failing it mid-run would hand the publish queued behind it to an
		// agent that is about to be replaced.
		'build_own_agent'       => 1200,
		// 4h + slack: one copy of a host's data onto its data root
		// (one_data_root WP4). The move itself runs in a unit of its own and a
		// second one is refused while it does, but an early failure would still end
		// in a red job beside a move that is fine.
		'data_root_migrate'     => 14520,
		// 15m + slack: the start step of each; the run itself goes on in
		// its own unit (specs/hosted_data_promise_disk_encryption.md D5).
		'data_root_decrypt'     => 1020,
		'data_root_rekey'       => 1020,
		// 32m + slack: one site's container replaced (recreate_site.sh), every
		// part bounded: the busy wait, each call into the site, a 600 s build,
		// two stops and two waits for the site to answer. Failing one still
		// running would free the host for a second replacement mid-swap.
		'recreate_site'         => 2040,
		// 60m + slack: install_security_updates.sh waits up to ten minutes
		// for another package run, then refreshes the lists and runs the
		// updater, each under its own limit. Failing one still running would
		// free the node for a second updater behind the first's lock.
		'install_security_updates' => 3720,
		// The three restores, budgeted before they are dispatchable
		// (specs/restore_over_agent_primitives.md). Deliberately generous:
		// the safety property is one-directional — a plane budget longer than
		// the node's own deadline only delays recovery from a genuine crash,
		// while a shorter one fails a restore that is still running and frees
		// the node for a SECOND restore over the first, which is the one job in this
		// vocabulary where doing it twice concurrently destroys the thing it
		// was recovering. Sized above the SSH path's own step timeouts (3600
		// for a database or project, 7200 for a chain's restore step) so the
		// agent's declared Timeout has room underneath whatever it lands on.
		// The agent declares 70m for restore_database; this is that plus room to
		// post the result, not the same number — a budget equal to the node's
		// deadline fails a job whose result is still in flight.
		//
		// Each of these carries the agent's APPROVAL WINDOW as well as its work.
		// A destructive job is claimed, and then held while the node's own
		// operator opens a challenge on the node's own site and answers it — the
		// wait happens inside the claim, because a challenge is bound to a
		// specific job and re-dispatching would issue a different one. ONE HOUR
		// of that is inside every number below (it was fifteen minutes until
		// 2026-08-30). A budget sized for the restore alone would fail a job
		// during the approval the restore requires, and an operator re-running
		// it would start a second one over the first.
		//
		// These grow with the window, which is the cost that bounds it: see
		// `deferred_destructive_approval.md`, where the wait stops being held
		// inside the claim and these numbers go back to being about the work.
		'restore_database'      => 8400,  // 70m + 60m approval + slack
		'restore_project'       => 8400,  // 70m + 60m approval + slack
		'restore_chain'         => 15720, // 2h20m + 60m approval, with room
		// A dormant copy's restore: the same script and work, and no approval
		// to wait for (the owner approved at the source).
		'copy_restore'          => 8700,  // 2h20m + slack
		// The source's export: seconds of work and the source owner's approval
		// window, held inside the claim as every approval is.
		'copy_export'           => 4500,  // 10m + 60m approval + slack
		// A copy from backups taking its chain's key: the owner's hour at the
		// copy's own page, held inside the claim as an approval is.
		'copy_take_key'         => 4500,  // 5m + 60m wait for the owner + slack
		// A copy's chain download: stage_chain's transfer, under its source's slug.
		'copy_stage'            => 8700,  // 2h20m + slack
		// Bringing a backup back from backup storage. Mirrors upload_backup's budget,
		// because it is the same transfer in the other direction and S3Signer's
		// window is what bounds both.
		'download_backup'       => 5220,  // 85m + slack
		// A whole chain: a full plus every incremental, each of them possibly
		// gigabytes. Sized to the agent's own declaration for it.
		'stage_chain'           => 8700,  // 2h20m + slack
		// A whole chain's transfer plus reading every byte of it, plus at level
		// 3 a replay and a database load. Sized to the agent's declared 3h.
		'verify_backup'         => 11400, // 3h + slack
		// One page of offloaded files fetched and decrypted one at a time, or
		// a survey's HEAD per file. Sized to the agent's declared 2h.
		'restore_objects'       => 7800,  // 2h + slack
		// Removing a container site from its host: the teardown is minutes,
		// the victim's approval window is the hour. Sized above the agent's
		// declared 15m + ApprovalWindow.
		'decommission_site'     => 5400,  // 15m + 60m approval + slack
		// The old machine of a switch-over: the same teardown, gated by the
		// host's proof that the domain left instead of an approval wait.
		// Sized above the agent's declared 20m.
		'decommission_moved_site' => 1500, // 20m + slack
		// A Starter site held long enough that its hosting is over: the same
		// teardown, gated by the host's own hold.
		'decommission_held_site'  => 1500, // 20m + slack
		// A copy onto a host (specs/site_container_engine.md D9): its install
		// builds the copy's image there (the agent's 75m), and a dormant copy's
		// removal is a teardown (its 20m).
		'site_install'          => 4800,  // 75m + slack
		// A new Starter site on its host (specs/starter_tier.md): the same
		// image build as a copy's install (the agent's 75m).
		'site_create'           => 4800,  // 75m + slack
		'discard_copy'          => 1500,  // 20m + slack
	];

	/** The shortest budget in play — the SQL prefilter cannot use less. */
	private static function shortest_claim_budget() {
		return min(array_merge([self::CLAIM_TIMEOUT_SECONDS], self::PRIMITIVE_CLAIM_BUDGETS));
	}

	/**
	 * The claim budget for one job, in seconds.
	 *
	 * Public because a credential minted for a run has to outlast the run, and
	 * this is the number that says how long that is. Deriving it any other way
	 * would be a second copy of these budgets that drifts from the one the
	 * scheduler enforces — and a key that expires mid-upload reads at the node
	 * as a bucket error, the least diagnosable failure available.
	 */
	public static function claimBudgetSeconds($job): int {
		return (int)self::claim_budget_for($job->get('mjb_commands'));
	}

	/** The claim budget for a job, read from the primitive it names. */
	private static function claim_budget_for($commands) {
		if (is_string($commands)) {
			$commands = json_decode($commands, true);
		}
		$name = is_array($commands) ? ($commands['primitive'] ?? '') : '';
		return self::PRIMITIVE_CLAIM_BUDGETS[$name] ?? self::CLAIM_TIMEOUT_SECONDS;
	}

	/**
	 * Ceiling on a primitive job's params, matched byte-for-byte on the node
	 * (agent primitives.MaxParamsBytes). 4 KiB under AgentChannelEndpoint::MAX_JOB_BODY,
	 * the whole answer an agent will read: the wrapper around the params is about
	 * 150 bytes, and the rest is headroom. A page of Bring them back links is
	 * filled to this.
	 */
	const MAX_PARAMS_BYTES = 61440;

	/**
	 * The words that carry a whole backup chain's signed links, and their two
	 * bounds, matched on the node (agent primitives.ChainParamsBytes and
	 * chainLinksMax, 1.45.0). copy_import is here for its size, not links: a
	 * copy's export, which outgrows MAX_PARAMS_BYTES on a machine with a few
	 * certificates. A chain job carries a link for every object in
	 * the chain, runs × artifacts per run, so it outgrows MAX_PARAMS_BYTES long
	 * before a chain is unreasonably long. 4 KiB under
	 * AgentChannelEndpoint::MAX_CLAIM_BODY. An agent before 1.45.0 took 64
	 * links (CHAIN_LINKS_BEFORE_CLAIM_BYTES) under MAX_PARAMS_BYTES, and is told
	 * apart by the claim_bytes its claim does not carry.
	 */
	const CHAIN_WORDS                    = ['stage_chain', 'verify_backup', 'copy_stage', 'copy_import'];
	const CHAIN_PARAMS_BYTES             = 1044480;
	const CHAIN_LINKS_MAX                = 1024;
	const CHAIN_LINKS_BEFORE_CLAIM_BYTES = 64;

	/** The params ceiling the node validates $primitive under. */
	static function params_ceiling($primitive) {
		return in_array((string)$primitive, self::CHAIN_WORDS, true)
			? self::CHAIN_PARAMS_BYTES
			: self::MAX_PARAMS_BYTES;
	}

	/** The outcomes a node agent may report. Anything else is refused at the endpoint. */
	const AGENT_OUTCOMES = ['completed', 'failed', 'refused'];

	/**
	 * mjb_agent_outcome on a job this plane gave up on without hearing from the
	 * node: its agent checked in idle, its budget ran out, or an operator marked
	 * it failed. Never sent by a node. A result that arrives afterwards replaces
	 * it (AgentChannelEndpoint::load_reportable_job), because what the node did
	 * is the truth and 'lost' was only the plane not knowing.
	 */
	const OUTCOME_LOST = 'lost';

	/**
	 * How many jobs a node's agent has refused since a given time.
	 *
	 * The count that matters for §3.5.6: a node refusing work is a node whose
	 * plane is asking for something it should not be, or whose policy has been
	 * tightened without the plane noticing. Either way the number, not the
	 * prose, is what an alert reads.
	 */
	static function refusalCountForNode($node_id, $since_utc) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT count(*) FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ?
			   AND mjb_agent_outcome = 'refused'
			   AND mjb_delete_time IS NULL
			   AND mjb_completed_time >= ?"
		);
		$q->execute([(int)$node_id, $since_utc]);
		return (int)$q->fetchColumn();
	}

	/**
	 * Create a job addressed to a node's agent.
	 *
	 * mjb_commands carries {primitive, params} instead of shell steps — the
	 * queue, progress and result plumbing are untouched, but the unit of work
	 * is a NAME the node looks up in its own compiled-in vocabulary rather than
	 * an instruction the plane composed. That difference is the migration.
	 *
	 * The params ceiling is enforced here as well as on the node. A job the
	 * node would refuse for size fails loudly when it is built, rather than
	 * travelling to a machine that will silently decline it.
	 */
	static function createPrimitiveJob($node_id, $job_type, $primitive, $params, $created_by, $record_params = null) {
		// $params is the envelope — what the node receives. $record_params is
		// what the plane writes down about the job (mjb_parameters): the
		// envelope plus caller context its own result processing needs, like
		// decommission's victim_node_id. The node reads mjb_commands only, so
		// recorded context never reaches the wire.
		$record_params = $record_params ?? $params;
		$params = $params ?: new stdClass();

		// The payload carries a tripwire step alongside the primitive envelope.
		//
		// Nothing on the current release reads it: the node agent's remote
		// source reads `primitive` and `params`, and its LOCAL source skips any
		// job carrying a `primitive` key outright. It is here for an agent from
		// BEFORE this release, which knows neither rule — it would claim this
		// job out of the local queue, find no steps it recognises, and mark it
		// completed having done nothing at all. A green job that never ran is
		// the worst possible outcome for a status check.
		//
		// `primitive` is not a step type any released executor knows, so such
		// an agent fails the job naming exactly that instead. Loud beats
		// silent; the same rule A4 was decided under.
		$payload = json_encode([
			'primitive' => (string)$primitive,
			'params'    => $params,
			'steps'     => [[
				'type'  => 'primitive',
				'label' => 'Agent primitive: ' . (string)$primitive,
			]],
		]);
		$encoded_params = json_encode($params);
		$ceiling = self::params_ceiling($primitive);
		if (strlen($encoded_params) > $ceiling) {
			throw new ManagementJobException(
				'This job carries ' . strlen($encoded_params) . ' bytes of parameters, over the '
				. $ceiling . '-byte limit the node enforces. It would be refused there.');
		}

		$job = new ManagementJob(NULL);
		$job->set('mjb_mgn_managed_node_id', $node_id);
		$job->set('mjb_job_type', $job_type);
		$job->set('mjb_status', 'pending');
		$job->set('mjb_commands', $payload);
		$job->set('mjb_parameters', $record_params ? json_encode($record_params) : null);
		$job->set('mjb_total_steps', 1);
		$job->set('mjb_current_step', 0);
		$job->set('mjb_created_by', $created_by);
		$job->save();
		return $job;
	}

	/**
	 * Create a job from whatever a JobCommandBuilder returned.
	 *
	 * A builder now returns one of two shapes: the step list it always did, or
	 * a {primitive, params} envelope when the operation has crossed to the
	 * agent channel for this node. Callers dispatch operations, not transports,
	 * so the shape is read here — which means an operation crosses in Phase 2
	 * by gaining a build_<op>_primitive method, with no callsite touched.
	 */
	static function createFromBuild($node_id, $job_type, $built, $params, $created_by) {
		// A probe is not queued work. NodeHealthProbe reaches the machine over
		// HTTP or TCP inside this request, folds what it learned onto the node,
		// and files a row that is already complete. It is handled here so that
		// callers keep dispatching an operation rather than choosing a transport.
		if (is_array($built) && isset($built['probe'])) {
			require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeHealthProbe.php'));
			return NodeHealthProbe::run_and_record(new ManagedNode($node_id, TRUE), $created_by);
		}
		if (is_array($built) && isset($built['primitive'])) {
			// The caller's $params survive into the job record alongside the
			// envelope's (envelope wins on a shared key — those are the
			// validated values). Dropping them here is how decommission's
			// victim_node_id once vanished and a verified teardown finalized
			// the HOST's record instead of the victim's.
			$record = array_merge(
				is_array($params) ? $params : [],
				is_array($built['params'] ?? null) ? $built['params'] : []
			);
			return self::createPrimitiveJob($node_id, $job_type, $built['primitive'],
				$built['params'] ?? [], $created_by, $record ?: null);
		}
		return self::createJob($node_id, $job_type, $built, $params, $created_by);
	}

	/**
	 * Queue a fresh job that does what this one did, for the same node, with
	 * the same parameters. The unit of work is copied in whichever shape the
	 * job carries: a primitive envelope goes back through createPrimitiveJob
	 * (with the record params the plane wrote down about it), a step list back
	 * through createJob. Reading only the `steps` key silently turned a
	 * primitive re-run into a zero-step job that completed green having done
	 * nothing — the one outcome a re-run must never produce, so a job with no
	 * work in it refuses here instead.
	 */
	function rerun($created_by) {
		$commands = $this->get('mjb_commands');
		if (is_string($commands)) {
			$commands = json_decode($commands, true);
		}
		$parameters = $this->get('mjb_parameters');
		if (is_string($parameters)) {
			$parameters = json_decode($parameters, true);
		}
		$node_id  = $this->get('mjb_mgn_managed_node_id');
		$job_type = $this->get('mjb_job_type');

		// A probe is not queued work: this management node measures the node
		// again, inside this request, and files a new completed job.
		$probe = is_array($commands) ? ($commands['probe'] ?? null) : null;
		if ($probe === 'edge_vs_origin') {
			return EdgeOriginProbe::run_and_record(new ManagedNode($node_id, TRUE), $created_by);
		}
		if ($probe === 'check_status') {
			return NodeHealthProbe::run_and_record(new ManagedNode($node_id, TRUE), $created_by);
		}

		// A word asked at most once in a while (ObserveWordAsk::ONCE_IN_MINUTES)
		// is not re-run inside that while: the last job is the answer.
		$minutes = ObserveWordAsk::ONCE_IN_MINUTES[$job_type] ?? 0;
		if ($minutes > 0 && ($recent = ObserveWordAsk::recentJob(new ManagedNode($node_id, TRUE), $job_type)) !== null) {
			throw new ManagementJobException(
				"{$job_type} is asked of a node at most once in {$minutes} minutes; job #{$recent->key} is the last answer.");
		}

		if ($this->isPrimitiveJob()) {
			// A publish, and the agent's own build ahead of one, are made one
			// at a time and in their order by ApplyAndPublish. A re-run is a
			// press of the same button: it goes through the same door, so it
			// is refused beside a publish under way and has the agent build
			// itself first where a first press does.
			if ($job_type === 'publish_upgrade' || $job_type === 'build_own_agent') {
				$node = new ManagedNode($node_id, TRUE);
				try {
					if ($job_type === 'build_own_agent') {
						return ApplyAndPublish::queueAgentUpdate($node, $created_by);
					}
					// The agent job the original followed is not this one's.
					$record = is_array($parameters) ? $parameters : [];
					unset($record['after_agent_update']);
					return ApplyAndPublish::createPublishJob($node,
						['primitive' => $commands['primitive'], 'params' => $commands['params'] ?? []], $record ?: null, $created_by);
				} catch (ManagementJobException $e) {
					throw $e;
				} catch (Exception $e) {
					throw new ManagementJobException($e->getMessage());
				}
			}
			return self::createPrimitiveJob($node_id, $job_type, $commands['primitive'],
				$commands['params'] ?? [], $created_by, $parameters ?: null);
		}
		$steps = is_array($commands) ? ($commands['steps'] ?? null) : null;
		if (!is_array($steps) || count($steps) === 0) {
			throw new ManagementJobException(
				"Job #{$this->key} ({$job_type}) carries no steps and no primitive — re-running it "
				. 'would queue a job that completes without doing anything.');
		}
		return self::createJob($node_id, $job_type, $steps, $parameters ?: null, $created_by);
	}

	/**
	 * Is this job addressed to a node agent rather than to the step executor?
	 */
	function isPrimitiveJob() {
		$commands = $this->get('mjb_commands');
		if (is_string($commands)) {
			$commands = json_decode($commands, true);
		}
		return is_array($commands) && isset($commands['primitive']);
	}

	/**
	 * The job's output as a person reads it.
	 *
	 * For a primitive job, mjb_output is the envelope this plane built from
	 * the node's result — {api_version, data} on the first line, then the
	 * agent's log — and the processors read it in that shape. A script
	 * primitive (an upgrade, a backup, a publish) returns its whole transcript
	 * as data.output, so showing the envelope shows a page of text as one
	 * JSON string with every newline as a backslash-n. This returns the
	 * transcript itself, followed by any other result fields as readable JSON
	 * and the agent log as it was, and returns a step job's output untouched.
	 * Reading only; nothing here changes what is stored.
	 */
	function transcript() {
		$raw = (string)$this->get('mjb_output');
		if ($raw === '' || $raw[0] !== '{') {
			return $raw;
		}
		$nl = strpos($raw, "\n");
		$first = $nl === false ? $raw : substr($raw, 0, $nl);
		$rest = $nl === false ? '' : substr($raw, $nl + 1);
		$decoded = json_decode($first, true);
		if (!is_array($decoded) || !isset($decoded['api_version']) || !array_key_exists('data', $decoded)) {
			return $raw;
		}
		$data = is_array($decoded['data']) ? $decoded['data'] : [];
		$text = '';
		if (isset($data['output']) && is_string($data['output'])) {
			$text = $data['output'];
			if ($text !== '' && substr($text, -1) !== "\n") {
				$text .= "\n";
			}
			if (!empty($data['output_truncated'])) {
				$text .= '[Output truncated by the agent — ' . (int)($data['output_bytes'] ?? 0)
					. " bytes were produced.]\n";
			}
			unset($data['output'], $data['output_bytes'], $data['output_truncated']);
		}
		if (!empty($data)) {
			$text .= json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
		}
		return $text . $rest;
	}

	/**
	 * Fail every claim that has run past its own budget without a result.
	 *
	 * A job is never handed out a second time. Whatever the node was doing may
	 * well have happened — getjoinery's data root move finished, and only its
	 * one result post was lost — so running it again is a second move, a second
	 * upgrade or a second restore, unattended, hours later. The job fails with
	 * 'lost' instead; a result that turns up later still lands on it, and a
	 * person decides whether to run it again.
	 *
	 * An agent that reports idle at its claim has its running jobs marked lost
	 * at once (markLost), so this budget is now the fallback for an agent that
	 * never comes back, or one too old to say it is idle.
	 *
	 * @param int|null $node_id Sweep only this node's claims. A polling agent
	 *   passes its own id; the scheduled pass passes null, which is what covers
	 *   an agent that never polls again.
	 * @return int How many jobs were failed.
	 */
	static function failStaleClaims($node_id = null) {
		$db = DbConnector::get_instance()->get_db_link();

		// Select on the SHORTEST budget, then filter each row against its own
		// primitive's: the vocabulary ranges from a directory read to a
		// four-hour backup.
		$cutoff = gmdate('Y-m-d H:i:s', time() - self::shortest_claim_budget());

		$sql = "SELECT mjb_management_job_id, mjb_commands,
			        EXTRACT(EPOCH FROM (now() - COALESCE(mjb_started_time, mjb_create_time)))::int AS running_for
			 FROM mjb_management_jobs
			 WHERE mjb_status = 'running'
			   AND mjb_delete_time IS NULL
			   AND jsonb_exists(mjb_commands, 'primitive')
			   AND COALESCE(mjb_started_time, mjb_create_time) < ?";
		$args = [$cutoff];
		if ($node_id !== null) {
			$sql .= ' AND mjb_mgn_managed_node_id = ?';
			$args[] = (int)$node_id;
		}

		$q = $db->prepare($sql);
		$q->execute($args);

		$failed = 0;
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$budget = self::claim_budget_for($row['mjb_commands']);
			if ((int)$row['running_for'] < $budget) {
				continue;
			}
			$failed += self::fail_lost((int)$row['mjb_management_job_id'],
				'No result from the node within ' . $budget . ' seconds, this job\'s whole budget. '
				. 'What it did on the node is unknown: check the node before running it again.');
		}
		return $failed;
	}

	/**
	 * How old a hand-out must be before the agent's word that it is idle can
	 * fail it: twice the agent's own request timeout (60 s). The agent gives up
	 * on a claim this site is slow to answer and claims again; the first one,
	 * still waiting for a web worker, says idle about a moment before the job
	 * the second one took. Believed, it fails a job that is running and frees
	 * the node's queue for another beside it.
	 */
	const IDLE_CLAIM_GRACE_SECONDS = 120;

	/**
	 * Fail a node's running jobs as lost, now.
	 *
	 * Two callers. The claim endpoint, when the node's agent says it is idle: an
	 * agent claims only while it runs nothing and has no result waiting to be
	 * delivered, so a job this plane still has as running was lost — the agent or
	 * its machine restarted, or the hand-out never reached it. And the job page,
	 * when an operator marks one failed.
	 *
	 * @param int $node_id
	 * @param string $reason The job's error message.
	 * @param int|null $job_id Only this job (the job page); NULL for all of the node's.
	 * @param int $handed_out_before Only jobs handed out at least this many seconds ago.
	 * @return int How many jobs were failed.
	 */
	static function markLost($node_id, $reason, $job_id = null, $handed_out_before = 0) {
		$db = DbConnector::get_instance()->get_db_link();
		$sql = "SELECT mjb_management_job_id FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ? AND mjb_status = 'running'
			   AND mjb_delete_time IS NULL AND jsonb_exists(mjb_commands, 'primitive')";
		$args = [(int)$node_id];
		if ($job_id !== null) {
			$sql .= ' AND mjb_management_job_id = ?';
			$args[] = (int)$job_id;
		}
		if ($handed_out_before > 0) {
			$sql .= ' AND COALESCE(mjb_started_time, mjb_create_time) <= now() - make_interval(secs => ?)';
			$args[] = (int)$handed_out_before;
		}
		$q = $db->prepare($sql);
		$q->execute($args);
		$failed = 0;
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			$failed += self::fail_lost((int)$id, $reason);
		}
		return $failed;
	}

	/** One running job to failed/lost; the WHERE clause is the lock. */
	private static function fail_lost($job_id, $reason) {
		$db = DbConnector::get_instance()->get_db_link();
		$fail = $db->prepare(
			"UPDATE mjb_management_jobs
			 SET mjb_status = 'failed',
			     mjb_agent_outcome = ?,
			     mjb_error_message = ?,
			     mjb_completed_time = now(),
			     mjb_update_time = now()
			 WHERE mjb_management_job_id = ? AND mjb_status = 'running'"
		);
		$fail->execute([self::OUTCOME_LOST, $reason, (int)$job_id]);
		return $fail->rowCount();
	}

	function prepare() {
		if (empty($this->get('mjb_job_type'))) {
			throw new ManagementJobException('Job type is required.');
		}
	}

	/**
	 * Canonical job-type list for the filter dropdowns. One source so the node
	 * detail Jobs tab and the all-jobs page cannot drift apart (U-5). The
	 * all-jobs page also offers publish_upgrade (which is not node-scoped).
	 *
	 * @param bool $include_publish Append 'publish_upgrade' (all-jobs page).
	 * @return string[]
	 */
	static function filterTypes($include_publish = false) {
		// Retired types (run_command, both copy_database kinds, backup_database,
		// backup_project) are not offered: historical rows keep their type strings
		// and still render, but a filter is for kinds of job that can still happen.
		$types = [
			'check_status', 'host_report', 'host_converge', 'site_log', 'site_log_count', 'log_table_tail', 'edge_vs_origin',
			'restore_database', 'list_backups',
			'restore_project', 'restore_chain', 'apply_update', 'decommission_node',
			'backup_run', 'never_do_check',
		];
		if ($include_publish) {
			$types[] = 'publish_upgrade';
		}
		return $types;
	}

	/**
	 * The subset of job types that count as "database operations" — used to
	 * filter the Recent Database Operations table. Derived from filterTypes()
	 * so it stays a genuine subset of the canonical list (U-5).
	 *
	 * @return string[]
	 */
	static function databaseOpTypes() {
		$db_ops = ['restore_database'];
		return array_values(array_intersect(self::filterTypes(), $db_ops));
	}

	/**
	 * The newest non-deleted job of a given type for a node, or null if none.
	 *
	 * Replaces the copy-pasted "SELECT mjb_management_job_id ... ORDER BY mjb_management_job_id DESC LIMIT 1"
	 * query the node detail page repeated for install banners, SSL status, the
	 * last check, backup-scan state, and the install-retry param carry-forward.
	 * Returns a fully loaded model so callers can read whatever field they need
	 * (->key for a link, ->get('mjb_status'), ->get('mjb_parameters'), ...).
	 *
	 * With $before_id, the newest one older than that job (the run before it).
	 *
	 * @param int      $node_id
	 * @param string   $type
	 * @param int|null $before_id
	 * @return ManagementJob|null
	 */
	static function latestForNode($node_id, $type, $before_id = null) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT mjb_management_job_id FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = ? AND mjb_delete_time IS NULL
			   AND (?::bigint IS NULL OR mjb_management_job_id < ?::bigint)
			 ORDER BY mjb_management_job_id DESC LIMIT 1"
		);
		$b = $before_id === null ? null : (int)$before_id;
		$q->execute([(int)$node_id, (string)$type, $b, $b]);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if (!$row) {
			return null;
		}
		return new ManagementJob($row['mjb_management_job_id'], TRUE);
	}

	/**
	 * Who held a container stopped on its host, when, and why, in one
	 * sentence (multi_tenant_docker_hosts WP7). The host keeps only the hold
	 * itself; the job that asked for it carries the person and the reason
	 * they gave, or the switch-over that asked.
	 *
	 * Read from the newest job here that changed the hold: a stop the host
	 * says left it held (held, whether or not the container had stopped yet:
	 * the hold is written before the stop, so a failed job can have placed
	 * it), or a start that lifted it. Only a job whose host answered counts,
	 * and its result then names the container: a start the host refused lifted
	 * nothing. When the newest is a start, a hold seen now was placed on the
	 * host by hand, and nothing here says who placed it: ''. '' too when no
	 * such job is on record. Holds and starts made on the host by hand are
	 * invisible here.
	 */
	static function hold_words($host_node_id, $name) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT mjb_management_job_id FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'hold_container'
			   AND mjb_status IN ('completed', 'failed') AND mjb_delete_time IS NULL
			   AND mjb_parameters->>'name' = ? AND mjb_result->>'container' <> ''
			   AND ((mjb_parameters->>'action' = 'stop' AND mjb_result->>'held' = 'true')
			     OR (mjb_parameters->>'action' = 'start' AND mjb_result->>'held' = 'false'))
			 ORDER BY mjb_management_job_id DESC LIMIT 1"
		);
		$q->execute([(int)$host_node_id, (string)$name]);
		$id = $q->fetchColumn();
		if (!$id) {
			return '';
		}
		$job = new ManagementJob((int)$id, TRUE);
		$params = $job->get('mjb_parameters');
		$params = is_array($params) ? $params : json_decode((string)$params, true);
		$params = is_array($params) ? $params : [];
		if (($params['action'] ?? '') !== 'stop') {
			return '';
		}
		$when = $job->get_local('mjb_completed_time', 'M j, Y');
		if (!empty($params['site_copy_id'])) {
			return 'Stopped on ' . $when . ' by the switch-over of site copy #' . (int)$params['site_copy_id']
				. ': this is the old container, kept stopped until it is removed.';
		}
		$by = 'someone no longer on record';
		if ((int)$job->get('mjb_created_by')) {
			$user = new User((int)$job->get('mjb_created_by'), TRUE);
			if ($user->key) {
				$by = trim($user->display_name()) ?: $user->login_label();
			}
		}
		$reason = trim((string)($params['reason'] ?? ''));
		return 'Held by ' . $by . ' on ' . $when . ($reason !== '' ? ': ' . $reason : '.');
	}

	/**
	 * Is this node already covered for a job of this type — either one waiting or
	 * in flight, or one that finished recently enough that asking again would
	 * measure the same thing?
	 *
	 * The dedupe test for work the PLANE queues on its own rather than work a
	 * person asked for. A person clicking a button twice means it; a reconciler
	 * that queues a job every time it notices a condition queues one per notice,
	 * and conditions are noticed in bulk. Result processing runs on page render
	 * across the whole fleet at once, so one status sweep put 33 identical
	 * recovery-key reports into the queue in a minute — nine nodes' worth, several
	 * times over, each measuring a fact that changes at a human's pace.
	 *
	 * A FAILED recent job deliberately does not count as cover: a measurement that
	 * did not happen is a reason to try again, not a reason to wait.
	 *
	 * @param int    $node_id
	 * @param string $type
	 * @param int    $recent_seconds how long a completed job keeps counting as cover
	 * @return bool
	 */
	/**
	 * The routine jobs' retention method: delete every completed ROUTINE_TYPES
	 * job older than the window.
	 *
	 * @param int $days the resolved window
	 * @return array ['removed' => int, 'message' => string]
	 */
	public static function purgeRoutineJobs($days) {
		$types = "'" . implode("','", self::ROUTINE_TYPES) . "'";
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			"DELETE FROM mjb_management_jobs
			  WHERE mjb_job_type IN ($types)
			    AND mjb_status = 'completed'
			    AND COALESCE(mjb_completed_time, mjb_update_time, mjb_create_time) < now() - (INTERVAL '1 day' * :days)");
		$stmt->execute(array(':days' => (int)$days));
		$removed = $stmt->rowCount();
		return array('removed' => $removed, 'message' => $removed ? $removed . ' deleted' : '');
	}

	/**
	 * The log excerpts' retention method: blank the result and output of every
	 * completed log-excerpt job older than the window, in place of the excerpt
	 * writing {"pruned": true} so the job page can say what happened. The row,
	 * its type, timing and status stay: the record that the plane read this
	 * node's logs on that day outlives the lines it read. A job that never
	 * completed carries no excerpt and is left alone.
	 *
	 * @param int $days the resolved window
	 * @return array ['removed' => int, 'message' => string]
	 */
	public static function purgeLogExcerpts($days) {
		$db = DbConnector::get_instance()->get_db_link();
		$types = "'" . implode("','", self::LOG_EXCERPT_TYPES) . "'";
		$stmt = $db->prepare(
			"UPDATE mjb_management_jobs
			    SET mjb_result = '{\"pruned\": true}'::jsonb,
			        mjb_output = NULL,
			        mjb_update_time = now()
			  WHERE mjb_job_type IN ($types)
			    AND mjb_status = 'completed'
			    AND COALESCE(mjb_result->>'pruned', '') <> 'true'
			    AND COALESCE(mjb_completed_time, mjb_update_time, mjb_create_time) < now() - (INTERVAL '1 day' * :days)");
		$stmt->execute(array(':days' => (int)$days));
		$removed = $stmt->rowCount();
		return array(
			'removed' => $removed,
			'message' => $removed ? $removed . ' excerpt(s) blanked, rows kept' : '',
		);
	}

	/**
	 * Is there already a $type job for this node that makes queueing another
	 * pointless: one still open, or one the node answered inside the last
	 * $recent_seconds? The answer counts whether it was a result, a failure or
	 * a refusal — a node that refused a script a minute ago refuses it again
	 * now, and asking every minute only fills the job table. A cancelled job
	 * was never answered and is no cover.
	 */
	static function activeOrRecentForNode($node_id, $type, $recent_seconds) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT 1 FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = ? AND mjb_delete_time IS NULL
			   AND (mjb_status IN ('pending', 'running')
			        OR (mjb_status IN ('completed', 'failed')
			            AND COALESCE(mjb_completed_time, mjb_update_time) >= ?))
			 LIMIT 1"
		);
		$q->execute([
			(int)$node_id,
			(string)$type,
			gmdate('Y-m-d H:i:s', time() - (int)$recent_seconds),
		]);
		return (bool)$q->fetchColumn();
	}
}

class MultiManagementJob extends SystemMultiBase {
	protected static $model_class = 'ManagementJob';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['node_id'])) {
			$filters['mjb_mgn_managed_node_id'] = [$this->options['node_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['job_type'])) {
			$filters['mjb_job_type'] = [$this->options['job_type'], PDO::PARAM_STR];
		}

		if (isset($this->options['status'])) {
			$filters['mjb_status'] = [$this->options['status'], PDO::PARAM_STR];
		}

		if (isset($this->options['external_order_item_id'])) {
			$filters['mjb_external_order_item_id'] = [$this->options['external_order_item_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['created_by'])) {
			$filters['mjb_created_by'] = [$this->options['created_by'], PDO::PARAM_INT];
		}

		// Leave out the completed runs of a routine job (ROUTINE_TYPES).
		if (!empty($this->options['hide_routine'])) {
			$filters['(mjb_job_type'] = SqlCondition::bind("NOT IN (?) OR mjb_status <> 'completed')", ManagementJob::ROUTINE_TYPES);
		}

		// Leave out the jobs of nodes hidden from the dashboard.
		if (!empty($this->options['node_listed'])) {
			$filters['(mjb_mgn_managed_node_id'] = "IS NULL OR mjb_mgn_managed_node_id NOT IN (SELECT mgn_managed_node_id FROM mgn_managed_nodes WHERE mgn_delete_time IS NOT NULL))";
		}

		return $this->_get_resultsv2('mjb_management_jobs', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
