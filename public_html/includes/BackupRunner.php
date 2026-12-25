<?php
/**
 * BackupRunner — this site backing itself up.
 *
 * No agent, no SSH, no management node. A site with a configured target and a
 * proven recovery key produces an encrypted archive, uploads it, records what
 * happened, and deletes what it no longer needs to keep. server_manager drives
 * OTHER machines; it is not involved in a site backing up itself, and a site
 * running server_manager backs itself up through exactly this path — no site's
 * recovery may depend on a management node being alive, including the
 * management node's own.
 *
 * The order of operations is the design:
 *
 *   1. record the run as 'running' BEFORE doing anything, so a run killed
 *      mid-flight leaves evidence rather than vanishing
 *   2. mint the envelope, so the engine has a key to encrypt with
 *   3. run the engine
 *   4. seal the envelope to the finished archive, shred the plaintext key
 *   5. upload archive + envelope
 *   6. only once the upload is confirmed, enforce retention
 *
 * Retention runs last and only after a confirmed upload, because retention
 * deletes backups. A run that failed to upload must not be the run that decides
 * an older backup is now surplus.
 *
 * A site can be backed up by more than one party — see BackupProfile. Every run
 * belongs to exactly one, and the profile decides the working directory, the
 * lock, the snapshot, the bucket path, the recipient and which history rows the
 * run may look at. The manager profile does NOT prune the bucket: it writes
 * through the management node's broker, which signs writes and nothing else,
 * and pruning that shelf belongs to the party that owns it. Local disk is a separate question with a separate answer: every
 * profile sweeps its own working directory by age, because the machine holding
 * the files is the only one that can.
 *
 * @version 1.58 - an offloaded file held under an epoch this machine's own key does not open is stored again, after what
 *                backup storage has no copy of; the index and held.json name the copy from before until then
 * @version 1.57 - a backup of this site's own that retention leans on is looked for in the bucket: one with a file gone
 *                 releases nothing (is_stored()); storage that does not answer lets nothing go in that pass
 * @version 1.56 - each restore point tells retention its type, and the other family's points go to BackupSafety whole, so a
 *                 database-only backup never releases a whole-site one; surplus() passes over a point some of whose
 *                 files are missing
 * @version 1.55 - an offloaded object that changed is stored again, and said as of when it was right (B526); local copies are
 *                 released from a listing made at the end of the run
 * @version 1.54 - a clean-up that does not finish is kept with since when (BackupCleanup), for the pages that say it after
 *                 about three days; an old backup, file or hidden version that could not be deleted counts as not
 *                 finished, not only a pass that broke off (could_not()). Only digits are a number of days: a stored
 *                 "-1" or ".5" is the shipped one
 * @version 1.53 - run() never throws: its first save and its plan are inside its own handling. A run that is in backup
 *                 storage stays a good one when its size cannot be compared or its history row cannot be saved
 *                 (record_stored()): its message says so, and the row is left as it was, never marked failed
 * @version 1.52 - every result of a run that has a history row carries its start time ('started'); what tidies up after a
 *                 finished run never makes it a failed one (clean_up()), and a surplus backup that cannot be looked at
 *                 is left without stopping the others; a blank or worded full interval is 7 days
 *                 and a blank or worded verify interval 7 (full_interval_days(), verify_every_days())
 * @version 1.51 - a blank local window is the shipped 7 days (keep_local_days()), as a blank offsite one is 28, and a
 *                 stored window that is not a number reads as the shipped one, never as one day
 * @version 1.50 - the newest offloaded-files index is looked for past the newest 50 runs: a file backup storage lost is
 *                 told by it, and stored again under a new key
 * @version 1.49 - a run that finds another backup or a verification at work says so apart from "not set up" ('busy'), and
 *                 the caller tries again; the previous full is looked for past the newest 20 runs; retention and the
 *                 kept offloaded-files indexes read every kept run
 * @version 1.48 - text is cut between characters, never inside one: the database refuses half a character, and the save recording a failure failed itself.
 * @version 1.47 - a manager run's index names each epoch's re-sealed envelope from the links its
 *                 request carried; it named one only on the run that did the re-seal
 * @version 1.46 - folder deletes go through PathHelper::deleteTree(), which removes a link and never what it points to
 * @version 1.45 - archive and object names are stamped with BackupChain::stamp_time()
 * @version 1.44 - tamper tags: a chain and a standalone archive are minted a tagged key; each chain run and each
 *                sidecar carries its tag; an untagged chain ends at once where the full interval is 0 (untagged_key)
 * @version 1.43 - an upload that failed says how many tries it took (S3Signer::failure_text)
 * @version 1.42 - the working directory is always the site's backups/ folder; the backup_output_dir setting is gone
 * @version 1.41 - plan_for_run() plans on the run's own target, so a run is read (verified, restored) where it
 *                 went even when today's target is disabled or deleted
 * @version 1.40 - the reconcile asks one small listing per point (a chain's folder, a standalone run's archives)
 *                instead of listing the whole site, so the offloaded-file store is never listed for it (round-3 V1)
 * @version 1.39 - the reconcile changes nothing when a storage space did not answer, and compares keys below the
 *                profile segment, so a run recorded under a place getjoinery has since moved still matches (re-review R3, R4)
 * @version 1.38 - a site plan on getjoinery's backup storage keeps its records as getjoinery keeps the runs
 *                (reconcile_service_records): a run is listed while its objects are there, whatever this site's
 *                window says; getjoinery prunes by its own rule (WP4 review M5)
 * @version 1.37 - slug_for(): a run to getjoinery's backup storage is named under the folder getjoinery keeps for the
 *                site (backup_service_folder), and every other target under the site's own slug, so the site's slug
 *                is never rewritten and each target's runs keep the names they were taken under; plan_for_target()
 *                follows it (specs/easy_signup_completion.md WP4 review H3)
 * @version 1.36 - a site run to getjoinery's backup storage (a `managed` target) writes through its broker
 *                (ServicesShelfBroker) exactly as a manager run does: begun first, finished before it is
 *                committed, aborted on failure; it prunes nothing in backup storage, and its chain follows the
 *                storage space getjoinery answers (specs/easy_signup_completion.md WP4)
 * @version 1.35 - a standalone project archive leaves out the backup_exclude names too, as the chain does
 * @version 1.34 - a manager request's objects_missing (what the management node's listing of the same space proved
 *                absent) reaches the plan; the run's epoch is retired when backup storage lost an object under it
 * @version 1.33 - destination_of_plan() is public: held.json records the destination it describes (BackupObjects)
 * @version 1.32 - a site target that locks is written through its write credential; retention leaves a run or chain object
 *                lock still holds whole, for the first pass after its date (specs/storage_targets.md F8); a pruned
 *                chain takes everything in its folder, a failed run's leftovers included
 * @version 1.31 - a site run finishes what earlier deletes only hid in its own folder on each target it prunes
 *                (HiddenVersionSweep, daily; specs/storage_targets.md S28)
 * @version 1.30 - a manager run writes through the management node's broker when its slot names a broker run
 *                (BackupBroker): begun before the chain is chosen, finished with every object's hash before the
 *                run is committed, aborted when the run fails; a manager chain follows the broker's storage space
 *                (bkh_remote_space_id); a version-3 chain uploads one manifest per run; a site run writes its
 *                ledger file to its own bucket; a name already in backup storage with other bytes closes the
 *                chain (the next run starts one, name_taken), and the same bytes count as stored; a pruned
 *                chain takes every manifest in its folder (specs/storage_targets.md WP5, F4, F9)
 * @version 1.29 - retention deletes only what BackupSafety allows (specs/storage_targets.md F1, F3): the newest
 *                verified restore point and everything newer stay, the newest stays, and a point goes only once
 *                a pass CONFIRM_HOURS earlier found it surplus (bkh_surplus_time); the local sweep keeps every
 *                backup file written after the newest run of its own kind that finished off-site (F2)
 * @version 1.28 - a manager-profile chain belongs to the target the management node named: a run sent to a
 *                 target of another name starts a new chain (specs/storage_targets.md WP4); a target's
 *                 folder is read in its one form (BackupTarget::normalise_prefix())
 * @version 1.27 - every run records where it went (bkh_destination, specs/storage_targets.md WP3); a chain
 *                whose runs went to another target is not extended (destination_changed); retention
 *                deletes each run from the target it went to, and offloaded files are pruned per target;
 *                a kept epoch's envelope is put on a destination that lacks it; plan_for_run() points a
 *                plan at the target a run went to, for every reader
 * @version 1.26 - a chosen target that is disabled or deleted is named in the refusal, not reported as none
 * @version 1.25 - a chain run archives the site as two parts, data and code (CHAIN_PARTS), each with its own
 *                snapshot, into version-2 chains (specs/backup_database_incrementals.md WP3). A part whose
 *                tree was swapped under its snapshot starts over alone inside the chain (rebased_because
 *                tree_changed), so an upgrade re-bases the code and the data keeps incrementing; a
 *                version-1 chain ends with layout_split. A failed run puts every snapshot back instead
 *                of clearing it, so the next run increments on the last committed one; the snapshots are
 *                held on disk, so a run killed outright is undone by the next (snapshot_recover). The run message
 *                names code, data and database, and the full-size warning compares data fulls
 * @version 1.24 - expected_bytes() sums the tree kinds of the manifest's version (files; or data and code),
 *                each from its own newest level 0 for a full
 * @version 1.23 - MAX_INCREMENTALS is 180: a week of hourly runs fits one chain. Restoring or verifying a
 *                long chain from the management node takes agent 1.45.0, whose stage_chain / verify_backup
 *                carry a whole chain's links in one job
 * @version 1.22 - a chain run states its whole size with its parts named — "Full backup 4.7 GB (files
 *                3.0 GB, database 1.7 GB)" — and its `bytes` figure is that total; it stated the files
 *                archive alone, which hid the database. human() counts in decimal units, as backup
 *                storage bills, and every backup size shown anywhere is formatted by it
 * @version 1.21 - retention keeps days of history (backup_retention_days), not a count of restore
 *                points: surplus() keeps every point started inside the window and the newest one
 *                started before it. A manager-profile run carries the site's own window and removes
 *                the records of runs outside it (the management node deletes the objects); keep_days()
 *                is public for run_backup.php's BACKUP_KEEP_DAYS line
 * @version 1.20 - a chain never spans a code-tree swap: the files engine names the tree its snapshot
 *                describes (SNAR.tree) and the tree now on disk, and a difference — or no record —
 *                starts a new chain (tree_changed); an engine that finds the tree swapped after the
 *                decision fails the run rather than file a full inside the chain. The manifest
 *                records why its chain started.
 * @version 1.19 - pre-flight headroom (specs/disk_headroom_and_unit_diagnosis.md §5): a chain or
 *                standalone run refuses before it writes anything when this disk cannot hold what the
 *                run lands locally, naming both figures; the refusal is a recorded failure
 * @version 1.18.4 - a successful run's result carries `level` and `bytes` (the files artifact's level
 *                  and size) as numbers; run_backup.php prints them as BACKUP_LEVEL / BACKUP_BYTES
 * @version 1.18.3 - fail() reconnects once and retries when recording the failure throws: the
 *                  failure that ended the run (a full disk, a restarted PostgreSQL) is often the
 *                  one that killed the connection, and a row left `running` is never noticed
 * @version 1.18.2 - the run's message names the epoch envelopes only a retired recovery key opens, so a
 *                   management node's job result and the node's own history say so
 * @version 1.18.1 - a run that examined the epoch envelopes records the ones only a retired recovery
 *                   key opens (objects/retired-epochs.json) for Recovery Readiness
 * @version 1.18 - the manager profile carries offloaded files too (specs/implemented/backup_offloaded_files.md
 *                 § Rollout): plan_manager() reads the three request fields a management node
 *                 running the object store sends — objects, objects_index_url,
 *                 epoch_envelope_urls — and a run whose request carried objects writes the
 *                 profile's enabled marker; epoch envelopes arriving by link are re-sealed after
 *                 a recovery-key rotation the same way the site profile re-seals its own.
 * @version 1.17 - offloaded files are part of the backup (specs/implemented/backup_offloaded_files.md): a run
 *                 with files in it reads what its backup storage holds, stores every cloud blob backup storage
 *                 lacks (one at a time, inside OBJECT_STORE_BUDGET_*), excludes every cloud blob's
 *                 local paths from the archive, writes the objects index as an artifact of the
 *                 run, records the held set, and releases the local bytes every enabled profile
 *                 holds. Site retention deletes the objects only pruned runs named.
 * @version 1.16 - the database dump streams too (backup_database.sh --archive -), in chain mode as
 *                 db-{seq}.sql.gz.enc and in database-only mode as the standalone artifact with its
 *                 envelope sidecar; the upload completes only when pg_dump exited 0. Nothing a run
 *                 makes but the metadata artifact and a sidecar is ever on this disk
 * @version 1.15 - a standalone whole-site archive streams too (backup_project.sh --archive -): the
 *                 object is named up front so the envelope is minted for it, and no staging copy
 *                 of the tree is made. upload() passes an already-streamed artifact through
 * @version 1.14 - the files archive streams from tar straight into the bucket (S3Signer::put_stream)
 *                 and never lands on disk: stream_engine() hands the engine's stdout to the signer
 *                 with completion deferred, reads the engine's report after the bytes, and
 *                 completes the upload only when tar and openssl succeeded and at least 64 bytes
 *                 went up. A streamed artifact carries its bucket key and no path; a failed run
 *                 deletes the streamed object where the credential can
 * @version 1.13 - sweep_local removes verify working directories older than a day, and the
 *                 backup locks are acquirable by a verify (take_locks / release_locks) so a
 *                 verify never reads a chain a run is writing
 * @version 1.12 - current_chain() reads only chain runs, so a standalone whole-site run in the same
 *                 profile no longer makes the next run forget the open chain and take a fresh full
 * @version 1.11 - a full backup a tenth the size of the previous full is recorded with a WARNING
 *                 in its message and returned as one (the task message, the BACKUP_WARNING line a
 *                 management node reads). The run is real, so it is kept; what must not happen is
 *                 a backup of nothing counting as a backup: a week of 32-byte "successes" on the
 *                 dev box (2026-09-05) was visible only as a number nobody was reading
 * @version 1.10 - sweep_local also removes staged chain restores nobody came back for. A
 *                 staged-and-unapproved chain left the whole chain on the node, plus the
 *                 recovered chain.key beside it, with nothing to remove either
 * @version 1.9 - sweep_local expires pre-restore dumps of both generations. Nothing writes them
 *                any more, but machines that restored before that decision still carry one, and
 *                each is a full copy of a database the sweep did not recognise
 * @version 1.8 - every uploaded artifact is recorded in the node-side integrity ledger, so a
 *                restore can tell this machine's own archive from bytes a management node
 *                chose; an artifact that could not be recorded is reported, not swallowed
 * @version 1.7 - the local sweep reaches inside chain directories, so a site running
 *                incrementals ages its local copies out instead of keeping every archive
 *                it has ever made. manifest.json and the snapshot are never swept
 * @version 1.6 - a rotated recovery key ends the current chain: the next run starts a fresh chain
 *                sealed to the new key instead of extending one only the old key opens
 * @version 1.6 - a failed chain run removes the empty chain directory it created;
 *                one husk per failed run had been accumulating in backup storage forever
 * @version 1.5 - a manager-profile run seals to THIS machine's own proven recovery key, read
 *                locally. A run carrying key material is refused, and a machine with no proven
 *                key of its own refuses to back up rather than sealing to a key it was handed
 * @version 1.4 - a failed chain run also deletes its own artifacts and restores the
 *                pre-run manifest: the chain is being abandoned, so its half-made run
 *                must not strand gigabytes on disk until chain retention gets there,
 *                and the local manifest must never describe a run the bucket lacks
 * @version 1.3 - the meta artifact carries shape.json, so a restore knows what machine the
 *                backup came off and can reconcile it to the one it is landing on
 * @version 1.2 - profiles: a run is one party's backup end to end (paths, lock, snapshot,
 *                bucket segment, recipient, history), plus a machine-wide mutex so two
 *                parties never archive the same tree at once
 * @version 1.1 - a failed chain run clears the snapshot so the next run starts a fresh
 *                chain (the snapshot advances DURING the files engine, so carrying it
 *                past a failure silently corrupts the chain); a lost site key degrades
 *                to a new chain instead of failing until the age threshold; retention
 *                passes each only ever touch their own family (cloud retention skips
 *                chain rows, so it can never delete a chain's full out from under its
 *                incrementals) and both families are pruned on every run; delete-local
 *                is honoured in chain mode; concurrent runs are excluded with a lock
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/BackupEnvelope.php'));
require_once(PathHelper::getIncludePath('includes/BackupLedger.php'));
require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
require_once(PathHelper::getIncludePath('includes/BackupNaming.php'));
require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));
require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
require_once(PathHelper::getIncludePath('includes/S3Signer.php'));
require_once(PathHelper::getIncludePath('data/backup_targets_class.php'));
require_once(PathHelper::getIncludePath('data/backup_history_class.php'));
require_once(PathHelper::getIncludePath('includes/BackupVerifier.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));

class BackupRunnerException extends Exception {}

/**
 * A run asked to write a name backup storage already holds with other bytes:
 * a run the broker recorded and this machine did not commit (it died after
 * finishing, or never heard the answer). Nothing is written twice, so the chain
 * cannot be extended at that run number; the next run starts a new chain.
 */
class BackupRunnerNameTakenException extends BackupRunnerException {}

/**
 * A backup destination that exists only for the length of one run.
 *
 * The manager profile is handed its bucket and a run on the management node's
 * backup broker by whoever triggered the run; they are never stored here. That
 * a node holds no credential at all — every write is a link the bucket's owner
 * signs — is a security property, so this is deliberately NOT a BackupTarget
 * model: there is no save(), no table and no
 * persistence path to forget to avoid. It carries only the surface a run reads.
 */
class EphemeralBackupDestination {

	/** No database row, so no id. History rows record the name instead. */
	public $key = null;

	private $fields;
	private $credentials;

	/** @param array|S3LinkSource $credentials a key, or the broker run every request is signed by */
	public function __construct(array $fields, $credentials) {
		$this->fields = $fields;
		$this->credentials = $credentials;
	}

	public function get($field) {
		return $this->fields[$field] ?? null;
	}

	public function get_credentials() {
		return $this->credentials;
	}
}

class BackupRunner {

	/**
	 * Last-resort working directory, used only if the site root cannot be
	 * resolved. The real default is computed — see output_dir().
	 */
	const OUTPUT_DIR = '/backups';

	/** Engine wall-clock ceiling. A large site's first full run is not quick. */
	const ENGINE_TIMEOUT = 10800;

	/**
	 * Incrementals one full will carry before the next run starts a new chain.
	 * A ceiling regardless of the day interval: every incremental is another
	 * archive a restore has to download and apply in order, and the failure of
	 * any one of them invalidates every run after it. 180 fits a week of hourly
	 * runs, so the day interval is what ends a chain on any schedule a site
	 * would choose. A chain job signs a link per object in the chain, and the
	 * agent's stage_chain / verify_backup are sized for this chain
	 * at five artifacts a run (ManagementJob::CHAIN_LINKS_MAX).
	 */
	const MAX_INCREMENTALS = 180;

	/**
	 * One budget covers a run's whole object store step — local originals
	 * and catch-up from the file store alike: 2 GB or 20 minutes, whichever
	 * comes first. Bytes transferred, not bytes held: the step holds one
	 * object's ciphertext at a time. What the budget leaves is indexed
	 * `stored: false` and taken next run. Constants, not settings: a manager
	 * run after a week of failed runs, or a first run on a big site, needs a
	 * ceiling inside a nightly task that has one, and nobody should be able
	 * to remove it.
	 */
	const OBJECT_STORE_BUDGET_BYTES = 2147483648;
	const OBJECT_STORE_BUDGET_SECONDS = 1200;

	/**
	 * Run one backup end to end. Returns a scheduled-task result array.
	 *
	 * Never throws: a backup task that dies takes the scheduler's other work
	 * with it and reports nothing. Every failure is recorded on the history row
	 * and reported as a status instead; one met before there is a row, or that
	 * no row could take, is the status alone.
	 *
	 * 'started' is the start time on the run's history row, to the second: the
	 * one time every reader of this run holds it by. A run that never got a row
	 * has none.
	 */
	public static function run(array $config = array()) {
		@set_time_limit(0);

		try {
			$plan = self::plan($config);
		} catch (BackupRunnerException $e) {
			// Not configured is not a failure. A site that has never set up
			// backups should say so quietly, not raise an error every hour.
			return array('status' => 'skipped', 'message' => $e->getMessage());
		} catch (\Throwable $e) {
			error_log('BackupRunner: the run could not be planned: ' . $e->getMessage());
			return array('status' => 'error', 'message' => 'Backup failed: ' . $e->getMessage());
		}

		// Two locks, for two different problems.
		//
		// The machine lock is about the box: two profiles archiving the same tree
		// at once is twice the I/O for no extra safety, and on a shared host it is
		// somebody else's I/O too. Whoever gets there second says 'busy' rather
		// than competing, and is tried again: the site's task at its next tick
		// (tasks/BackupRun.php), a management node's within the same slot
		// (FleetBackupPolicy::is_due).
		//
		// The profile lock is about correctness: two runs of ONE profile share the
		// snapshot file, the chain manifest and the dump diff-and-rename, none of
		// which survive a race. The scheduled task and the admin page's "run now"
		// can overlap this way.
		//
		// Both are best effort in the same sense: if the directory cannot be
		// created yet, the run proceeds and fails further down with a recorded
		// history row, which is worth more than an unrecorded refusal here.
		$locks = self::take_locks($plan);
		if ($locks === false) {
			return self::busy_result();
		}
		list($machine_lock, $lock) = $locks;

		$history = new BackupHistory(NULL);
		try {
			$history->set('bkh_type', $plan['type']);
			$history->set('bkh_outcome', 'running');
			$history->set('bkh_slug', $plan['slug']);
			$history->set('bkh_profile', $plan['profile']);
			$history->set('bkh_recovery_fpr', $plan['recovery_fpr']);
			$history->set('bkh_encrypted', $plan['encrypt']);
			$history->set('bkh_destination', $plan['destination']);
			if ($plan['target']) {
				// An ephemeral target has no id. The name is denormalised onto the row
				// either way, which is what the history has to be able to say.
				if ($plan['target']->key) {
					$history->set('bkh_bkt_backup_target_id', $plan['target']->key);
				}
				$history->set('bkh_target_name', $plan['target']->get('bkt_name'));
			}
			self::with_reconnect(function () use ($history) { $history->save(); });
			if (!empty($plan['broker'])) {
				// Where the management node takes this run: its broker run, the
				// storage space and the target. Asked before anything is built,
				// so a refusal is the run's cause and nothing was stored.
				$history->set('bkh_remote_run_id', $plan['broker']->run_id());
				$plan['broker']->begin();
				$history->set('bkh_remote_space_id', $plan['broker']->space_id());
				$history->set('bkh_target_name', $plan['broker']->target_name());
				$history->save();
			}
			$result = self::execute($plan, $history);
		} catch (\Throwable $e) {
			self::fail($history, $e->getMessage());
			if (!empty($plan['broker'])) {
				$plan['broker']->abort($e->getMessage());
			}
			$result = array('status' => 'error', 'message' => 'Backup failed: ' . $e->getMessage());
		} finally {
			self::release_lock($lock);
			self::release_lock($machine_lock);
		}

		return $result + self::started_of($history);
	}

	/**
	 * ['started' => ...] from a run's row, which the save of its outcome read
	 * back; nothing when that save never landed and the row's time is unknown.
	 */
	private static function started_of(BackupHistory $history): array {
		$started = substr((string)$history->get('bkh_start_time'), 0, 19);
		return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $started) ? array('started' => $started) : array();
	}

	/**
	 * What run() answers when the machine is at work on another backup or a
	 * verification. 'busy' tells it from the other skips, which wait on a
	 * person: this one is only early, and is tried again.
	 */
	public static function busy_result(): array {
		return array('status' => 'skipped', 'busy' => true,
			'message' => 'Another backup or a verification is running on this machine, so this backup has not started. '
				. 'A scheduled backup is tried again until that ends.');
	}

	/**
	 * Take the two backup locks, for a backup run or for a verify reading a
	 * chain a run could be writing. Returns the handles, or FALSE when either
	 * is held. release_locks() gives them back.
	 *
	 * The same two locks, for the same two reasons: the machine lock keeps a
	 * verify's download and decrypt off a box already archiving itself, and the
	 * profile lock keeps it from reading a manifest mid-rewrite.
	 */
	public static function take_locks(array $plan) {
		$machine = self::acquire_lock(BackupProfile::machine_lock_path($plan['base_dir']), $plan['base_dir']);
		if ($machine === false) {
			return false;
		}
		$profile = self::acquire_lock($plan['output_dir'] . '/.jy_backup.lock', $plan['output_dir']);
		if ($profile === false) {
			self::release_lock($machine);
			return false;
		}
		return array($machine, $profile);
	}

	public static function release_locks($handles) {
		if (!is_array($handles)) { return; }
		self::release_lock($handles[1] ?? null);
		self::release_lock($handles[0] ?? null);
	}

	/**
	 * Take an exclusive non-blocking lock. Returns the handle, null if the lock
	 * could not be created at all (best effort — proceed), or FALSE if somebody
	 * else holds it (do not proceed).
	 */
	private static function acquire_lock($path, $dir) {
		if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
			return null;
		}
		$handle = @fopen($path, 'c');
		if (!$handle) {
			return null;
		}
		@chmod($path, 0600);
		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			return false;
		}
		return $handle;
	}

	private static function release_lock($handle) {
		if ($handle) {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	// ------------------------------------------------------------------ plan

	/**
	 * Resolve everything the run needs, or explain what is missing. Done up
	 * front so a misconfiguration is reported before an archive is built.
	 */
	public static function plan(array $config = array()) {
		$profile = BackupProfile::normalize($config['profile'] ?? BackupProfile::SITE);
		return ($profile === BackupProfile::MANAGER)
			? self::plan_manager($config)
			: self::plan_site($config);
	}

	/**
	 * The site's own backup, resolved entirely from its own settings. Depends on
	 * nothing outside this machine, which is the whole point of it.
	 */
	private static function plan_site(array $config) {
		$type = isset($config['backup_type']) ? (string)$config['backup_type'] : self::site_backup_type();
		if ($type !== 'database') { $type = 'project'; }

		// A plan for reading a run already made is handed the target that run
		// went to (plan_for_run): it must not depend on today's target being
		// usable, or a site that turned its backups off could read none of them.
		$target = ($config['target'] ?? null) instanceof BackupTarget ? $config['target'] : null;
		if (!$target) {
			try {
				$target = self::site_target();
			} catch (\Throwable $e) {
				throw new BackupRunnerException('The configured backup target could not be loaded.');
			}
		}

		if (!$target) {
			// A chosen target that is disabled or deleted is not "none configured":
			// say which one, so the fix is the obvious one.
			$chosen = (int)self::setting('backup_target_id');
			$named = $chosen ? new BackupTarget($chosen, TRUE) : null;
			if ($named && $named->key) {
				throw new BackupRunnerException(
					'Backups go to "' . $named->get('bkt_name') . '", which is '
					. ($named->get('bkt_delete_time') ? 'deleted' : 'disabled')
					. ', so there is nowhere to put a backup. Enable it or choose another target on the Backups page.');
			}
			throw new BackupRunnerException(
				'No backup target is configured, so there is nowhere to put a backup. Set one up on the Backups page.');
		}

		// Anything leaving this machine is encrypted. There is no setting for
		// this: an archive carries config/ — the database password, the secret
		// box key — and a switch to send that in the clear is not a feature.
		$encrypt = true;
		if (!BackupRecoveryKey::is_ready()) {
			throw new BackupRunnerException(
				'Backups are configured but the recovery key is not set up, so nothing could ever open them. '
				. 'Finish recovery key setup on the Backups page.');
		}

		$mode = (string)self::setting('backup_mode');
		if ($mode !== 'full') { $mode = 'chain'; }
		// A database-only backup has nothing to be incremental about — the dump
		// is rewritten in full every time either way.
		if ($type === 'database') { $mode = 'full'; }

		$base = self::output_dir();

		// getjoinery's backup storage: no credential here, every request is
		// signed there over this site's connected key, and the run is opened,
		// finished and aborted there as a manager run is at its broker.
		$broker = $target->is_service() ? $target->service_broker() : null;

		return array(
			'profile'      => BackupProfile::SITE,
			// Where the run goes, recorded on its history row: one of this
			// site's own targets, used directly.
			'destination'  => 'target',
			'broker'       => $broker,
			'type'         => $type,
			'mode'         => $mode,
			'full_days'    => self::full_interval_days(),
			'max_inc'      => self::MAX_INCREMENTALS,
			'target'       => $target,
			'encrypt'      => $encrypt,
			'recipients'   => BackupEnvelope::recipients(),
			'recovery_fpr' => BackupRecoveryKey::fingerprint(BackupRecoveryKey::public_key()),
			'slug'         => self::slug_for($target),
			'project'      => basename(PathHelper::getSiteRoot()),
			'base_dir'     => $base,
			'output_dir'   => BackupProfile::output_dir(BackupProfile::SITE, $base),
			'keep_days'    => self::keep_days(),
			'keep_local'   => self::keep_local_days(),
			'delete_local' => (string)self::setting('backup_delete_local_after_upload') === '1',
			// This site prunes its own backup storage. It holds the credentials, and the
			// backups being counted are its own. getjoinery's storage is pruned by
			// getjoinery: its broker signs no delete, and retention here removes
			// the records only, by the same rule and window.
			'prunes_cloud' => ($broker === null),
			// Offloaded files are stored in this backup storage and indexed by every run
			// with files in it; a database-only backup carries no files and its
			// profile is not enabled for objects. What backup storage holds is read
			// by listing it: this profile holds the credential that can.
			'objects'        => ($type !== 'database'),
			'objects_source' => 'listing',
		);
	}

	/**
	 * The site's own target when one is configured, enabled and undeleted;
	 * null otherwise. Shared by plan_site() and BackupProfile::enabled(), so
	 * "does this site back itself up" has one answer. Throws when the row
	 * cannot be loaded at all.
	 */
	public static function site_target() {
		$target_id = (int)self::setting('backup_target_id');
		if (!$target_id) {
			return null;
		}
		$candidate = new BackupTarget($target_id, TRUE);
		if ($candidate->key && $candidate->get('bkt_enabled') && !$candidate->get('bkt_delete_time')) {
			return $candidate;
		}
		return null;
	}

	/** The configured site backup type: 'project' or 'database'. */
	public static function site_backup_type() {
		return ((string)self::setting('backup_type') === 'database') ? 'database' : 'project';
	}

	/**
	 * A management node's backup of this site: where it goes arrives with the run,
	 * what opens it does not.
	 *
	 * The bucket and the broker run are the management node's to supply — they
	 * name a shelf this machine has no other way to reach, and they leave with
	 * the process. The recovery key is different in kind. Sealing to a public key
	 * always appears to succeed: seal to an attacker's and every archive reports
	 * itself encrypted while only the attacker can open it, with nothing on any
	 * machine looking wrong. A key that arrives over a wire is therefore a key
	 * this run cannot trust, whoever sent it.
	 *
	 * So encryption is pinned to THIS site's own proven recovery key, read here,
	 * locally. A run carrying key material is refused outright rather than
	 * quietly ignored — the refusal is how a stale management node or a substituted
	 * key becomes visible instead of becoming the new arrangement.
	 *
	 * A site with no proven key of its own cannot take an encrypted backup for
	 * anybody, and says so. Never silently downgrade: an unencrypted copy of the
	 * whole database in somebody else's backup storage is the outcome that refusal exists
	 * to prevent.
	 */
	private static function plan_manager(array $config) {
		$m = isset($config['manager']) && is_array($config['manager']) ? $config['manager'] : array();

		// Refused, not ignored. Reading past a supplied key would leave a management
		// node believing it chose who can open these archives.
		foreach (array('recovery_public_key', 'recovery_private_key', 'recovery_fpr', 'recipients') as $forbidden) {
			if (isset($m[$forbidden])) {
				throw new BackupRunnerException(
					'This run arrived carrying encryption key material (' . $forbidden . ') and was refused. '
					. 'Backups on this machine seal only to the recovery key this machine holds and has '
					. 'proven; nothing supplies one from outside. Treat a run that carries a key as a '
					. 'management node that is out of date, or as an attempt to substitute the key that '
					. 'opens these backups.');
			}
		}

		$missing = array();
		foreach (array('bucket', 'credentials') as $required) {
			if (empty($m[$required])) { $missing[] = $required; }
		}
		if ($missing) {
			throw new BackupRunnerException(
				'A manager-profile backup needs ' . implode(', ', $missing) . ' supplied with the run.');
		}

		$type = ((string)($m['type'] ?? 'project') === 'database') ? 'database' : 'project';
		$mode = ((string)($m['mode'] ?? 'chain') === 'full') ? 'full' : 'chain';
		if ($type === 'database') { $mode = 'full'; }

		$credentials = is_array($m['credentials'])
			? $m['credentials']
			: (json_decode((string)$m['credentials'], true) ?: array());
		if (!$credentials) {
			throw new BackupRunnerException('The credentials supplied with this run could not be read.');
		}
		// A management node's broker run, not a key: every write is made on a
		// link the management node signs (specs/storage_targets.md WP5).
		$broker = null;
		if (BackupBroker::is_slot($credentials)) {
			try {
				$broker = new BackupBroker($credentials);
			} catch (BackupBrokerException $e) {
				throw new BackupRunnerException($e->getMessage());
			}
			$credentials = $broker;
		}

		$target = new EphemeralBackupDestination(array(
			'bkt_name'        => (string)($m['target_name'] ?? 'management node storage'),
			'bkt_provider'    => (string)($m['provider'] ?? 's3'),
			'bkt_bucket'      => (string)$m['bucket'],
			'bkt_path_prefix' => (string)($m['path_prefix'] ?? 'joinery-backups'),
			'bkt_enabled'     => true,
		), $credentials);

		// The one place this run's encryption is decided, and it is a local read.
		// BackupRecoveryKey::public_key() throws when the key is unset or has
		// never been proven; the message is rewritten here because the operator
		// reading it is a management node's, and the fix is on this machine.
		try {
			$recipients = BackupEnvelope::recipients();
		} catch (BackupRecoveryKeyException $e) {
			throw new BackupRunnerException(
				'This machine has no proven recovery key of its own, so no backup taken here can be '
				. 'encrypted and none will run. Set one up at Admin -> System -> Backups on THIS site '
				. '(' . BackupRecoveryKey::SETUP_URL . ') and open the verification challenge with it. '
				. 'No management node can supply this for you. (' . $e->getMessage() . ')');
		}
		$base = self::output_dir();
		$objects = ($type !== 'database') && !empty($m['objects']);

		return array(
			'profile'      => BackupProfile::MANAGER,
			// A management node's storage, reached through its broker.
			'destination'  => 'service',
			'broker'       => $broker,
			'type'         => $type,
			'mode'         => $mode,
			'full_days'    => max(0, (int)($m['full_interval_days'] ?? 7)),
			'max_inc'      => self::MAX_INCREMENTALS,
			'target'       => $target,
			'encrypt'      => true,
			'recipients'   => $recipients,
			'recovery_fpr' => BackupRecoveryKey::fingerprint(BackupRecoveryKey::public_key()),
			'slug'         => self::validate_slug($m['slug'] ?? self::slug()),
			'project'      => basename(PathHelper::getSiteRoot()),
			'base_dir'     => $base,
			'output_dir'   => BackupProfile::output_dir(BackupProfile::MANAGER, $base),
			'keep_local'   => max(0, (int)($m['keep_local_days'] ?? self::DEFAULT_KEEP_LOCAL_DAYS)),
			'delete_local' => !empty($m['delete_local_after_upload']),
			// How long these backups are kept is this site's decision: the run
			// reports the window (BACKUP_KEEP_DAYS) and the management node
			// deletes by it, never below its own minimum. The deleting is not
			// this machine's — the broker signs no delete, and a site that could
			// erase its own offsite copies would lose them to the first intruder. Retention here removes the records only, by the
			// same rule and window, so this site's list matches what is kept.
			'keep_days'    => self::keep_days(),
			'prunes_cloud' => false,
			// The object store in the manager-profile backup storage is driven by three request
			// fields a management node running that code sends. A request
			// without `objects` — an older management node — stores nothing and
			// holds nothing, so a node upgraded ahead of its management node
			// behaves as it always did. The broker lists nothing for a node, so what
			// the shelf holds arrives as the newest index by link, never by listing;
			// a request with no link means backup storage holds nothing yet. Links
			// are https or nothing: a signature is a bearer token.
			'objects'             => $objects,
			'objects_source'      => 'index',
			'objects_index_url'   => ($objects && BackupFetch::is_signed_url($m['objects_index_url'] ?? '')) ? (string)$m['objects_index_url'] : '',
			'epoch_envelope_urls' => $objects ? self::epoch_envelope_urls($m['epoch_envelope_urls'] ?? null) : array(),
			// What the management node's complete listing of this run's space
			// proved absent, by location: not held, so stored again
			// (BackupObjects::missing_locations()).
			'objects_missing'     => $objects ? BackupObjects::missing_from_request($m['objects_missing'] ?? null) : null,
		);
	}

	/** The epoch envelope links a request carries: epoch id => https link, anything else dropped. */
	private static function epoch_envelope_urls($raw) {
		$out = array();
		if (!is_array($raw)) {
			return $out;
		}
		foreach ($raw as $epoch => $url) {
			if (preg_match('/^epoch-\d{8}_\d{6}$/', (string)$epoch) && BackupFetch::is_signed_url($url)) {
				$out[(string)$epoch] = (string)$url;
			}
		}
		return $out;
	}

	/**
	 * The prefix segment this site files its backups under. Defaults to the
	 * project directory name, which is the same value server_manager uses as a
	 * node slug — so a site that later joins a fleet keeps one location rather
	 * than starting a second pile beside the first.
	 */
	/**
	 * Where backups are built and swept: `backups/` beside public_html, the
	 * site's own directory, next to logs/, uploads/ and cache/, writable by
	 * whoever runs the site and already excluded from published archives. Every
	 * deployment shape has it: a VPS, a container, and a shared host that will
	 * not let you write outside your home directory. A larger disk is mounted
	 * there, as the data root does.
	 *
	 * It is not a setting. The host agent reads and deletes in this directory
	 * as root (lists, deletes, restores from it), and a path the web tier could
	 * choose would be a place the web tier could send root.
	 */
	public static function output_dir() {
		return self::default_output_dir();
	}

	/**
	 * The computed default: `backups/` in the site root. Falls back to the
	 * constant only if the site root cannot be resolved to an absolute path,
	 * which would mean the install is not laid out the way every deploy path
	 * builds it.
	 */
	public static function default_output_dir() {
		$root = rtrim((string)PathHelper::getSiteRoot(), '/');
		return ($root !== '' && substr($root, 0, 1) === '/')
			? $root . '/backups'
			: self::OUTPUT_DIR;
	}

	/**
	 * Directory names to skip beyond the always-skipped set. Build output and
	 * regenerable caches: large, and a restore rebuilds them anyway.
	 */
	public static function extra_excludes() {
		$raw = (string)self::setting('backup_exclude');
		$out = array();
		foreach (explode(',', $raw) as $name) {
			$name = trim($name);
			// Names, not paths: a value with a slash would silently match
			// nothing, and one with .. has no business in an exclude list.
			if ($name === '' || strpos($name, '/') !== false || strpos($name, '..') !== false) {
				continue;
			}
			$out[] = $name;
		}
		return $out;
	}

	public static function slug() {
		$configured = trim((string)self::setting('backup_path_slug'));
		return self::validate_slug($configured !== '' ? $configured : basename(PathHelper::getSiteRoot()));
	}

	/**
	 * The folder a site run to $target is named under: getjoinery's backup
	 * storage signs only inside the folder it keeps for this site
	 * (backup_service_folder, written by enrolling); every other target takes
	 * the site's own slug. Kept apart so choosing getjoinery never renames the
	 * runs already in a bucket of the site's own.
	 */
	public static function slug_for(BackupTarget $target) {
		if ($target->is_service()) {
			$folder = trim((string)self::setting('backup_service_folder'));
			if ($folder === '') {
				throw new BackupRunnerException('getjoinery backup storage has no folder recorded for this site. '
					. 'Choose it again on the Backups page.');
			}
			return self::validate_slug($folder);
		}
		return self::slug();
	}

	/**
	 * The slug becomes an object key segment and a delete prefix, so it is
	 * checked wherever it comes from — a setting on this site, or a value handed
	 * over with a manager-profile run. Anything outside this set could widen a
	 * retention delete beyond the site it belongs to.
	 */
	public static function validate_slug($slug) {
		$slug = trim((string)$slug);
		if (!preg_match('/^[A-Za-z0-9_-]+$/', $slug)) {
			throw new BackupRunnerException(
				'The backup path name may only contain letters, numbers, hyphens and underscores.');
		}
		return $slug;
	}

	// --------------------------------------------------------------- execute

	private static function execute(array $plan, BackupHistory $history) {
		if ($plan['mode'] === 'chain') {
			return self::execute_chain($plan, $history);
		}
		return self::execute_full($plan, $history);
	}

	// ----------------------------------------------------------------- chain

	/**
	 * The tree kinds a chain run archives, in the order they run. Each has its
	 * own snapshot and its own level, so an upgrade re-bases the code alone.
	 */
	const CHAIN_PARTS = array('data', 'code');

	/**
	 * Where this site keeps one part's snapshot of the chain it is extending.
	 * Without a part: the single snapshot of a version-1 chain, which a
	 * layout_split run deletes.
	 */
	private static function snar_path(array $plan, $part = '') {
		return rtrim($plan['output_dir'], '/') . '/.' . $plan['slug'] . ($part !== '' ? '.' . $part : '') . '.snar';
	}

	/**
	 * The chain currently being extended: its id, its local manifest, and where
	 * its newest run went ('target:{id}' for a site's own target, 'service:{name}'
	 * for the target a management node named), or nulls when there is nothing
	 * to extend.
	 *
	 * Read from this site's own history rather than from the bucket. Listing
	 * the bucket to decide what to append to would make every backup depend on
	 * the provider being reachable at decision time, and would happily append
	 * to a chain another site had written under the same slug.
	 */
	private static function current_chain(array $plan) {
		// Only chain runs can name the chain to extend. A standalone whole-site
		// run in the same profile (a pre-restore dump, a run under a policy set
		// to full mode) writes a success row with no chain id; reading the
		// newest row regardless made the next run believe there was no chain
		// and take a fresh full (getjoinery, 2026-09-05: a 464 MB full where a
		// 70 MB incremental would have done).
		$rows = new MultiBackupHistory(
			array('outcome' => 'success', 'deleted' => false, 'slug' => $plan['slug'], 'type' => 'project',
			      'profile' => $plan['profile'], 'chained' => true),
			array('bkh_start_time' => 'DESC'), 1, 0);
		$rows->load();

		$chain_id = null;
		$chain_destination = null;
		foreach ($rows as $r) {
			$chain_id = (string)$r->get('bkh_chain_id');
			$chain_destination = self::destination_of_row($plan, $r);
		}
		if (!$chain_id) {
			return array(null, null, null);
		}

		$manifest_path = self::chain_dir($plan, $chain_id) . '/' . BackupChain::MANIFEST_NAME;
		if (is_file(self::chain_dir($plan, $chain_id) . '/' . self::CLOSED_MARKER)) {
			// A run found its next name already taken in backup storage: this
			// chain is not extended again.
			return array(null, null, null, true);
		}
		try {
			return array($chain_id, BackupChain::read($manifest_path), $chain_destination);
		} catch (BackupChainException $e) {
			// The manifest is how a chain is extended AND restored. Without a
			// readable one locally, appending would produce runs nothing could
			// stitch together — so start a new chain instead. Same safe
			// degradation as losing the snapshot: one extra full, never a
			// broken backup.
			error_log('BackupRunner: chain manifest unreadable (' . $e->getMessage() . '); starting a new chain.');
			return array(null, null, null);
		}
	}

	/**
	 * Where a run goes, as the chain rule compares it: 'target:{id}' for one of
	 * this site's own targets; for the manager profile, 'space:{id}' for the
	 * management node's space its broker took the run in, or 'service:{name}'.
	 * Null when the plan has no target (specs/storage_targets.md WP5). Also what
	 * a profile's held.json is tied to: a picture of one destination is never
	 * read as another's (BackupObjects::read_held()).
	 */
	public static function destination_of_plan(array $plan) {
		if (empty($plan['target'])) {
			return null;
		}
		if ($plan['profile'] !== BackupProfile::SITE) {
			// A management node's storage: the space its broker took the run
			// in. Moving the node opens another space, and the chain starts
			// again there.
			if (!empty($plan['broker'])) {
				return 'space:' . (int)$plan['broker']->space_id();
			}
			return 'service:' . (string)$plan['target']->get('bkt_name');
		}
		// getjoinery's backup storage: the space its broker took the run in,
		// once a run is open. A page that only reads never opens one.
		$broker = $plan['broker'] ?? null;
		if ($broker instanceof ServicesShelfBroker && $broker->begun()) {
			return 'space:' . (int)$broker->space_id();
		}
		return $plan['target']->key ? 'target:' . (int)$plan['target']->key : null;
	}

	/** destination_of_plan() for a run already taken, from its history row. */
	private static function destination_of_row(array $plan, BackupHistory $row) {
		if ($plan['profile'] !== BackupProfile::SITE) {
			if ((int)$row->get('bkh_remote_space_id') > 0) {
				return 'space:' . (int)$row->get('bkh_remote_space_id');
			}
			return 'service:' . (string)$row->get('bkh_target_name');
		}
		if ((int)$row->get('bkh_remote_space_id') > 0) {
			return 'space:' . (int)$row->get('bkh_remote_space_id');
		}
		return (string)$row->get('bkh_destination') === 'target'
			? 'target:' . (int)$row->get('bkh_bkt_backup_target_id')
			: (string)$row->get('bkh_destination');
	}

	/**
	 * The site plan with its target replaced by the one a run went to, for
	 * reading, verifying, restoring or pruning that run. Everything else in the
	 * plan (slug, working directories, recipients) is this site's own.
	 */
	public static function plan_for_target(array $plan, BackupTarget $target) {
		// getjoinery's backup storage names runs under its own folder
		// (slug_for()): crossing to or from it takes that target's name;
		// between a site's own buckets the plan's slug stands.
		if (($plan['profile'] ?? '') === BackupProfile::SITE) {
			$was_service = ($plan['target'] ?? null) instanceof BackupTarget && $plan['target']->is_service();
			if ($target->is_service() || $was_service) {
				$plan['slug'] = self::slug_for($target);
			}
		}
		$plan['target'] = $target;
		return $plan;
	}

	/**
	 * The site plan pointed at the target one of its runs went to: the run named
	 * by its chain id, or by its history row. Throws BackupRunnerException when
	 * the run is not this site's or its target is gone.
	 */
	public static function plan_for_run($run) {
		if (!($run instanceof BackupHistory)) {
			$rows = new MultiBackupHistory(array('profile' => BackupProfile::SITE, 'chain_id' => (string)$run),
				array('bkh_start_time' => 'DESC'), 1, 0);
			$run = null;
			foreach ($rows as $r) { $run = $r; }
			if (!$run) {
				throw new BackupRunnerException('This site has no record of that backup.');
			}
		}
		try {
			$target = $run->stored_target();
		} catch (BackupHistoryException $e) {
			throw new BackupRunnerException($e->getMessage());
		}
		if (!$target) {
			throw new BackupRunnerException('That backup was not sent to one of this site\'s own targets.');
		}
		$plan = self::plan(array('profile' => BackupProfile::SITE, 'target' => $target));
		return self::plan_for_target($plan, $target);
	}

	/**
	 * Does the snapshot describe the code tree now on disk? The files engine
	 * writes the identity of the tree it archived beside the snapshot
	 * (SNAR.tree) and is the one place that identity is computed — asked here
	 * with --print-tree-id rather than recomputed, so the decision and the
	 * engine can never disagree about what counts as the same tree. No record
	 * is a no: a chain whose snapshot predates the record cannot show it spans
	 * no swap, and an incremental across a swap cannot be extracted.
	 */
	private static function snapshot_matches_tree(array $plan, $snar, $part) {
		$recorded = is_file($snar . '.tree') ? trim((string)@file_get_contents($snar . '.tree')) : '';
		if ($recorded === '') {
			return false;
		}
		$cmd = 'bash ' . escapeshellarg(PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/backup_files.sh')
			. ' ' . escapeshellarg($plan['project'])
			. ' --project-dir ' . escapeshellarg($plan['project_dir'] ?? PathHelper::getSiteRoot())
			. ' --part ' . escapeshellarg($part);
		foreach (self::extra_excludes() as $x) {
			$cmd .= ' --exclude ' . escapeshellarg($x);
		}
		$cmd .= ' --print-tree-id 2>&1';
		$out = array(); $rc = 0;
		exec($cmd, $out, $rc);
		$current = '';
		foreach ($out as $line) {
			if (strpos($line, 'TREE_ID=') === 0) { $current = trim(substr($line, 8)); }
		}
		if ($rc !== 0 || $current === '') {
			throw new BackupRunnerException('Could not read the identity of the code tree ('
				. trim(implode(' ', array_slice($out, -2))) . ').');
		}
		return hash_equals($recorded, $current);
	}

	/** In a chain's local folder: the chain is not to be extended (BackupRunnerNameTakenException). */
	const CLOSED_MARKER = '.closed';

	private static function chain_dir(array $plan, $chain_id) {
		return rtrim($plan['output_dir'], '/') . '/' . $chain_id;
	}

	private static function execute_chain(array $plan, BackupHistory $history) {
		$dir = $plan['output_dir'];
		self::ensure_dir($dir);

		$snars = array();
		foreach (self::CHAIN_PARTS as $part) {
			$snars[$part] = self::snar_path($plan, $part);
		}
		self::snapshot_recover($snars);
		$snars_present = true;
		foreach ($snars as $s) {
			$snars_present = $snars_present && is_file($s) && filesize($s) > 0;
		}
		$current = self::current_chain($plan);
		list($chain_id, $manifest, $chain_destination) = $current;

		$reason = BackupChain::should_start_new($manifest, $snars_present,
			$plan['full_days'], $plan['max_inc'], null, (string)$plan['recovery_fpr'], BackupChain::VERSION,
			$chain_destination, self::destination_of_plan($plan));
		if (!empty($current[3])) {
			$reason = 'name_taken';
		}
		if ($reason === 'recovery_rotated') {
			error_log('BackupRunner: the recovery key changed since chain ' . $chain_id
				. ' started; starting a new chain sealed to the current key.');
		}

		$data_key = null;
		if ($reason === '') {
			// Extending: the key is already sealed into the manifest, and this
			// site can open its own. Unless it cannot — the site key is
			// disposable by design, so a key that was lost or re-minted must
			// degrade to a new chain here, not fail every run until the age
			// threshold happens to start one. (A key that exists but is
			// unreadable or corrupt still fails loudly: minting the new chain's
			// envelope goes through the same site key and raises the same
			// fix-permissions message.)
			try {
				$data_key = BackupEnvelope::open_as_site($manifest['envelope']);
			} catch (\Throwable $e) {
				error_log('BackupRunner: the chain envelope did not open with the site key ('
					. $e->getMessage() . '); starting a new chain.');
				$reason = 'envelope_unopenable';
			}
			if ($reason === '' && !BackupEnvelope::key_requires_tags($data_key) && (int)$plan['full_days'] === 0) {
				// A chain from before tamper tags keeps running untagged until
				// it rolls over by age. With the age rule off only the length
				// rule would end it, months away, so it ends here.
				$reason = 'untagged_key';
			}
			if ($reason === '' && BackupEnvelope::key_requires_tags($data_key)) {
				// A tagged chain has a tag on every run. One that does not
				// verify (a run added by a release from before tags) cannot
				// be extended into a chain a restore would accept.
				try {
					BackupChain::verify_tags($manifest, $data_key);
				} catch (BackupTagException $e) {
					error_log('BackupRunner: chain ' . $chain_id . ' does not pass its own tamper tags ('
						. $e->getMessage() . '); starting a new chain.');
					$reason = 'tags_broken';
				}
			}
		}

		// Before anything is minted, unlinked or written: can this disk hold
		// what the run lands here? A refusal is thrown like any other failure,
		// so it is recorded on the history row and reaches the notices.
		$refusal = self::preflight_refusal(
			self::local_need($plan, array_values($snars), $chain_id ? self::chain_dir($plan, $chain_id) . '/' . BackupChain::MANIFEST_NAME : ''),
			self::free_bytes($plan, $dir),
			self::expected_bytes($manifest, $reason !== '' ? 0 : 1));
		if ($refusal !== '') {
			throw new BackupRunnerException($refusal);
		}

		if ($reason !== '') {
			// A new chain gets a new data key and a clean snapshot. Reusing the
			// previous chain's key would mean one compromised key opened both,
			// and reusing its snapshot would produce an "incremental" whose
			// full lives in a chain retention may already have deleted.
			$chain_id = BackupChain::new_chain_id();
			$mint     = BackupEnvelope::mint_tagged($chain_id, $plan['recipients']);
			$data_key = $mint['data_key'];
			$manifest = BackupChain::start($chain_id, $plan['slug'], $mint['envelope'], $reason, BackupChain::VERSION);
			foreach ($snars as $s) { @unlink($s); @unlink($s . '.tree'); }
			// A version-1 chain's single snapshot has no reader after this.
			@unlink(self::snar_path($plan)); @unlink(self::snar_path($plan) . '.tree');
			self::ensure_dir(self::chain_dir($plan, $chain_id));
		}

		// Each part's level, decided here: a new chain is a full of both; inside
		// a chain, a part whose tree was swapped under its snapshot (an upgrade
		// swaps the code; a tree laid down fresh changes the data) starts over
		// alone, and the other carries on. Asked of every part before any
		// snapshot is touched.
		$planned = array();
		$rebased = array();
		foreach (self::CHAIN_PARTS as $part) {
			$planned[$part] = ($reason !== '') ? 0 : 1;
			if ($reason === '' && !self::snapshot_matches_tree($plan, $snars[$part], $part)) {
				$planned[$part] = 0;
				$rebased[$part] = 'tree_changed';
			}
		}

		// Each snapshot as it stood before this run, so a failure can put it
		// back — held before a re-based part's snapshot is cleared, so a failed
		// run after an upgrade re-bases the code again next time rather than
		// finding a snapshot missing and starting a whole new chain. tar
		// advances a snapshot during its run, before the run is committed;
		// restoring it makes the next run a correct increment on the last
		// committed one.
		$held = self::snapshot_hold($snars);
		foreach (array_keys($rebased) as $part) {
			@unlink($snars[$part]); @unlink($snars[$part] . '.tree');
		}

		$seq      = BackupChain::next_seq($manifest);
		$chain_d  = self::chain_dir($plan, $chain_id);
		self::ensure_dir($chain_d);

		$key_file = $chain_d . '/.run.key';
		self::write_private($key_file, $data_key);

		// The manifest as it stood before this run, so a failure can put it back.
		// A brand-new chain has no before — its manifest file is deleted instead.
		$manifest_pre  = ($reason !== '') ? null : $manifest;
		$manifest_path = $chain_d . '/' . BackupChain::MANIFEST_NAME;

		$artifacts = array();
		$objects = null;
		try {
			try {
				// Offloaded files first, so that at commit backup storage holds
				// everything the archive leaves out: what backup storage holds, the
				// exclude list, the store step.
				$objects = self::begin_objects($plan, $chain_id . '/' . $seq);
				// The files archive streams straight to the bucket: by the time
				// run_files_engine() returns, the object is complete in backup storage
				// and the artifact carries its key. It is never on this disk.
				foreach (self::CHAIN_PARTS as $part) {
					$artifacts[$part] = self::run_files_engine($plan, $chain_id, $chain_d, $seq, $snars[$part], $key_file,
						($part === 'data' && $objects) ? $objects['exclude'] : '', $part);
					if (isset($rebased[$part]) && (int)$artifacts[$part]['level'] === 0) {
						$artifacts[$part]['rebased_because'] = $rebased[$part];
					}
				}
				$artifacts['db']    = self::run_db_engine($plan, $chain_id, $chain_d, $seq, $key_file);
				$meta = self::build_meta($plan, $chain_d, $seq, $key_file);
				if ($meta) { $artifacts['meta'] = $meta; }
				if ($objects) {
					$artifacts['objects'] = self::write_index_artifact($plan, $objects,
						$chain_d . '/' . BackupChain::artifact_name('objects', $seq));
				}
			} finally {
				self::shred($key_file);
				if ($objects && $objects['exclude'] !== '') { @unlink($objects['exclude']); }
			}

			foreach (self::CHAIN_PARTS as $part) {
				$got = (int)$artifacts[$part]['level'];
				if ($planned[$part] === 0 && $got !== 0) {
					// The engine decides level from the snapshot; a disagreement
					// means the snapshot survived a decision to start this part
					// over, and the run would file an incremental as a full.
					throw new BackupRunnerException(
						'This run was to start the ' . $part . ' over, but its engine produced an incremental. '
						. 'The snapshot at ' . $snars[$part] . ' was not cleared.');
				}
				if ($planned[$part] === 1 && $got === 0) {
					// The engine found the tree swapped after this run decided to
					// increment it (an upgrade landed mid-backup). The run fails
					// and its snapshots are put back, so the next run re-bases
					// this part alone.
					throw new BackupRunnerException(
						'The ' . $part . ' tree changed while this backup ran (an upgrade or a restore), so chain '
						. $chain_id . ' was not extended. The next run starts the ' . $part . ' over.');
				}
			}

			$manifest = BackupChain::add_run($manifest, $seq, 0, $artifacts, $data_key);
			$level = (int)$manifest['runs'][count($manifest['runs']) - 1]['level'];
			BackupChain::write($manifest, $manifest_path);

			$uploaded = self::upload_chain($plan, $chain_id, $artifacts, $manifest_path, BackupChain::stored_manifest_name($manifest));
			self::finish_broker_run($plan, $chain_id);
		} catch (\Throwable $e) {
			// The snapshots advance DURING the files engines, before this run is
			// committed to the manifest and confirmed in the bucket. Carrying one
			// past a failure corrupts the chain twice over: a retry reuses this
			// sequence number and computes its incremental against the advanced
			// snapshot, so the failed attempt's changes end up in no archive at
			// all; and a failed upload leaves the local manifest one run ahead
			// of the bucket. So each is put back as it stood before the run —
			// the manifest is put back below — and the next run is a correct
			// increment on the last committed run, costing no new full. A
			// snapshot truncated by a tar that died mid-run is healed the same way.
			self::snapshot_restore($held);
			// And since the chain is now abandoned, this run's half-made output
			// is deleted and the manifest put back the way it was. Local artifact
			// deletion otherwise happens only after success, so a failed run of a
			// large site would strand its archives on disk until chain retention
			// finally removed the whole chain — weeks, on a disk that may not
			// have them to spare.
			self::discard_failed_run($chain_d, $seq, $artifacts, $manifest_path, $manifest_pre, $plan);
			if ($e instanceof BackupRunnerNameTakenException && is_dir($chain_d)) {
				@file_put_contents($chain_d . '/' . self::CLOSED_MARKER, $e->getMessage() . "\n");
			}
			throw $e;
		}

		self::snapshot_release($held);

		// The run is in backup storage, and its broker has recorded it: from here
		// on, what cannot be done is said in the run's message and never thrown.
		$undone = '';
		$warning = '';
		if ((int)$artifacts['data']['level'] === 0) {
			try {
				$warning = self::with_reconnect(function () use ($plan, $artifacts, $history) {
					return self::full_size_warning($plan, (int)$artifacts['data']['bytes'], (int)$history->key);
				});
			} catch (\Throwable $e) {
				error_log('BackupRunner: could not compare the full of ' . $chain_id . ' with the last one: ' . $e->getMessage());
				$undone .= '; its size could not be compared with the last full backup (' . self::in_one_line($e->getMessage()) . ')';
			}
		}

		$history->set('bkh_chain_id', $chain_id);
		$history->set('bkh_chain_seq', $seq);
		$history->set_artifacts($uploaded);
		$history->set('bkh_upload_time', gmdate('Y-m-d H:i:s'));
		$history->set('bkh_outcome', 'success');
		$history->set('bkh_finish_time', gmdate('Y-m-d H:i:s'));
		$history->set('bkh_message', ($level === 0 ? 'Full' : 'Incremental') . ' run ' . $seq . ' of ' . $chain_id
			. ($reason !== '' ? ' (new chain: ' . $reason . ')' : '')
			. ($rebased ? ' (' . implode(' and ', array_keys($rebased)) . ' started over: tree changed)' : '')
			. ($objects ? self::objects_note($objects) : '')
			. ($warning !== '' ? ' — WARNING: ' . $warning : ''));
		$unrecorded = self::record_stored($history);
		if ($unrecorded !== '') {
			$undone .= $unrecorded;
			if ($reason !== '') {
				// The next run extends the newest chain on record, which is the
				// one before this. These snapshots are this chain's: against
				// them it would archive only what changed since this run, and
				// its chain would lack everything in between. Without them it
				// starts a chain of its own.
				foreach ($snars as $s) { @unlink($s); @unlink($s . '.tree'); }
				$undone .= '; the next backup starts over with a full';
			}
		}

		if ($plan['delete_local']) {
			// A machine that asked for its disk back gets it in chain mode too.
			// The chain stays extendable from just the manifest and the
			// snapshot; the uploaded artifacts need no local copy. A streamed
			// artifact has no path: there was never a local copy to remove.
			foreach ($artifacts as $a) {
				if (!empty($a['path'])) { @unlink($a['path']); }
			}
		}

		// The run is committed: record what backup storage now holds, and release
		// the local bytes every enabled profile holds.
		$released = $objects ? self::finish_objects($plan, $objects) : 0;
		self::write_ledger_file($plan, $history, $uploaded, $objects);
		$cleaned = self::clean_up($plan, 'backup');

		// The size a person reads is the whole run — every artifact it put in
		// backup storage — with the parts that make it up named beside it, and
		// which of them started over.
		$total = 0;
		foreach ($artifacts as $a) { $total += (int)($a['bytes'] ?? 0); }
		$parts = array();
		foreach (self::CHAIN_PARTS as $part) {
			$parts[] = $part . ' ' . self::human($artifacts[$part]['bytes'])
				. (($level !== 0 && (int)$artifacts[$part]['level'] === 0) ? ' full' : '');
		}
		$msg = ($level === 0 ? 'Full backup ' : 'Incremental backup ') . self::human($total)
			. ' (' . implode(', ', $parts)
			. ', database ' . self::human($artifacts['db']['bytes'] ?? 0) . ')'
			. ' in ' . $chain_id . ' to ' . $plan['target']->get('bkt_name');
		if ($objects) { $msg .= self::objects_message($objects, $released); }
		$msg .= $cleaned . $undone;

		$figures = array('level' => $level, 'bytes' => $total);
		if ($warning !== '') {
			return array('status' => 'success', 'message' => 'WARNING: ' . $warning . ' — ' . $msg, 'warning' => $warning) + $figures;
		}
		return array('status' => 'success', 'message' => $msg) + $figures;
	}

	// ------------------------------------------------------------ pre-flight

	/**
	 * What a run writes to this disk besides the archive, which streams: the
	 * metadata artifact, the offloaded-files index, a standalone archive's
	 * envelope sidecar (a chain run writes none: its envelope is in the
	 * manifest) and the engine's report files. Generous on purpose — a large site's index is
	 * the biggest of them and still a few megabytes.
	 */
	const PREFLIGHT_LOCAL_OVERHEAD = 67108864;   // 64 MiB

	/** Room kept free on top of the need, so a run never takes the last of the disk. */
	const PREFLIGHT_FLOOR = 1073741824;          // 1 GiB

	/**
	 * Bytes this run lands on local disk. Every archive and dump streams to the
	 * bucket, so what is left is the tar snapshots (each rewritten in full by
	 * every chain run, and held aside while it runs — so twice the current
	 * size), the chain manifest, and PREFLIGHT_LOCAL_OVERHEAD. A standalone
	 * run passes no snapshots and ''.
	 */
	public static function local_need(array $plan, array $snar_paths, $manifest_path): int {
		$need = self::PREFLIGHT_LOCAL_OVERHEAD;
		foreach ($snar_paths as $p) {
			if ($p !== '' && is_file($p)) {
				$need += 2 * (int)@filesize($p);
			}
		}
		if ($manifest_path !== '' && is_file($manifest_path)) {
			$need += (int)@filesize($manifest_path);
		}
		return $need;
	}

	/**
	 * The size the run's tree archives are expected to be, for the refusal's
	 * wording: per tree kind (files; or data and code), for a full the newest
	 * level 0 of that kind in the local chain manifest, for an incremental the
	 * newest. 0 when the manifest has nothing to say.
	 */
	public static function expected_bytes(?array $manifest, int $level): int {
		$runs = ($manifest && !empty($manifest['runs'])) ? $manifest['runs'] : array();
		$kinds = BackupChain::TREE_KINDS[(int)($manifest['version'] ?? 1)] ?? array('files');
		$total = 0;
		foreach ($kinds as $kind) {
			for ($i = count($runs) - 1; $i >= 0; $i--) {
				if (empty($runs[$i]['artifacts'][$kind])) { continue; }
				if ($level === 0 && BackupChain::kind_level($manifest, $runs[$i], $kind) !== 0) { continue; }
				$total += (int)($runs[$i]['artifacts'][$kind]['bytes'] ?? 0);
				break;
			}
		}
		return $total;
	}

	/**
	 * Free bytes where the run writes, or null when the filesystem will not
	 * say. `free_bytes` on the plan is the measured figure when a caller has
	 * one already; tests pass it to exercise the refusal.
	 */
	private static function free_bytes(array $plan, $dir) {
		if (isset($plan['free_bytes'])) {
			return (int)$plan['free_bytes'];
		}
		$free = @disk_free_space($dir);
		return ($free === false) ? null : (int)$free;
	}

	/**
	 * The refusal for a run this disk cannot hold, or '' when it can (or when
	 * free space is unknowable — the engine then finds out for itself, as it
	 * did before this check existed). The need is padded by a fifth and
	 * PREFLIGHT_FLOOR is kept free on top, and the message names both figures.
	 * Pure.
	 */
	public static function preflight_refusal(int $local_need, ?int $free, int $expected_bytes): string {
		if ($free === null) {
			return '';
		}
		$required = (int)ceil($local_need * 1.2) + self::PREFLIGHT_FLOOR;
		if ($free >= $required) {
			return '';
		}
		$msg = 'Not started: this run needs about ' . self::human($required) . ' on disk and '
			. self::human($free) . ' is free.';
		if ($expected_bytes > 0) {
			$msg .= ' (The files archive itself, about ' . self::human($expected_bytes)
				. ' last time, streams to backup storage and is not written here.)';
		}
		return $msg;
	}

	/**
	 * A full backup a tenth the size of the previous full, or smaller, is not
	 * proof of a problem — a site can shrink — but it is exactly what a backup
	 * of nothing looks like, and one of those was reported as success every
	 * night for a week before anyone read the number. So the run is kept (the
	 * archive is real) and the size is said out loud, on the run's own record,
	 * on the task message, and on the management node's card for this node.
	 * The comparison is with the previous full only, so a site that really did
	 * shrink is flagged once and then measured against its new size.
	 *
	 * Returns '' when there is nothing to say.
	 */
	public static function full_size_warning(array $plan, int $bytes, int $exclude_history_id): string {
		$previous = self::previous_full_bytes($plan, $exclude_history_id);
		if ($previous <= 0 || $bytes * 10 > $previous) {
			return '';
		}
		$pct = $previous > 0 ? round($bytes * 100 / $previous, $bytes * 100 < $previous ? 2 : 0) : 0;
		return 'this full backup is ' . self::human($bytes) . ' of files against ' . self::human($previous)
			. ' last time (' . $pct . '%). Check the archive before trusting it';
	}

	/** Bytes of the files archive in the most recent successful full of this slug and profile. */
	private static function previous_full_bytes(array $plan, int $exclude_history_id): int {
		// A version-2 run's data archive, or a version-1 run's files archive:
		// the part of a full that is the site's own content.
		// Read back a page at a time until one is found: a chain holds as many
		// incrementals as its interval allows, a week of hourly runs being 167.
		$page = 100;
		for ($from = 0; ; $from += $page) {
			$rows = new MultiBackupHistory(
				array('outcome' => 'success', 'deleted' => false, 'slug' => $plan['slug'], 'type' => 'project',
				      'profile' => $plan['profile']),
				array('bkh_start_time' => 'DESC', 'bkh_backup_history_id' => 'DESC'), $page, $from);
			foreach ($rows as $r) {
				if ((int)$r->key === $exclude_history_id) { continue; }
				foreach ($r->artifacts() as $a) {
					if (in_array(($a['kind'] ?? ''), array('data', 'files'), true) && (int)($a['level'] ?? -1) === 0) {
						return (int)($a['bytes'] ?? 0);
					}
				}
			}
			if (count($rows) < $page) {
				return 0;
			}
		}
	}

	/**
	 * Remove everything a failed chain run left behind. The artifacts collected
	 * so far are deleted by their recorded paths, then every artifact name this
	 * sequence number could have produced is deleted by name — an engine can
	 * write its file and throw before the artifact is recorded. The manifest is
	 * restored to its pre-run state ($manifest_before), or deleted when the run
	 * was starting a brand-new chain and there was no pre-run state to restore.
	 *
	 * An artifact that streamed to the bucket has no local file to delete; it
	 * has an object, which is deleted where the credential can delete (the
	 * site profile). A manager run deletes nothing: the broker cancels what the
	 * failed run signed, and an object it did put stays until its chain is
	 * pruned whole — a bounded orphan the manifest never names, the same one a
	 * failed upload_chain() can leave, and its name is signed again for the run
	 * that retries it.
	 *
	 * Every step is best-effort: this runs on the failure path, and the failure
	 * being reported must stay the real one.
	 */
	private static function discard_failed_run($chain_d, $seq, array $artifacts, $manifest_path, $manifest_before, ?array $plan = null) {
		foreach ($artifacts as $a) {
			if (!empty($a['path'])) { @unlink($a['path']); }
		}
		if ($plan !== null && !empty($plan['prunes_cloud'])) {
			foreach ($artifacts as $a) {
				if (empty($a['key']) || !empty($a['path'])) { continue; }
				try {
					list($creds, $bucket) = self::destination($plan);
					$resp = S3Signer::delete($creds, $bucket, '/' . ltrim($a['key'], '/'));
					if ((int)($resp['status'] ?? 0) === S3Signer::LOCKED) {
						// Goes with its chain: chain retention empties the chain's folder.
						error_log('BackupRunner: ' . $a['key'] . ' of the failed run is held by object lock until '
							. gmdate('Y-m-d H:i', (int)$resp['locked_until']) . ' UTC; it is deleted with its chain.');
					}
				} catch (\Throwable $e) {
					error_log('BackupRunner: could not delete ' . $a['key'] . ' after a failed run: ' . $e->getMessage());
				}
			}
		}
		foreach (BackupChain::KINDS as $kind) {
			@unlink($chain_d . '/' . BackupChain::artifact_name($kind, $seq, true));
			@unlink($chain_d . '/' . BackupChain::artifact_name($kind, $seq, false));
		}
		if ($manifest_before === null) {
			@unlink($manifest_path);
			self::remove_empty_chain_dir($chain_d);
			return;
		}
		try {
			BackupChain::write($manifest_before, $manifest_path);
		} catch (\Throwable $e) {
			// A manifest that cannot be put back must not stay one run ahead of
			// the bucket. With it gone (and the snapshot already cleared) the
			// next run starts a fresh chain, which is the safe direction.
			@unlink($manifest_path);
		}
		self::remove_empty_chain_dir($chain_d);
	}

	/**
	 * A failed run must not leave an empty chain directory in backup storage.
	 * rmdir refuses a directory with anything in it, so this can only ever
	 * remove a husk — a run that failed before producing an artifact. Left
	 * alone they accumulate one per failed run (159 were standing on the dev
	 * shelf when this was written) and make backup storage unreadable.
	 */
	private static function remove_empty_chain_dir($chain_d) {
		@rmdir($chain_d);
	}

	/**
	 * Hold each snapshot (and its .tree) aside before a run's engines touch
	 * them: a copy at FILE.held, or a FILE.none marker when there is no
	 * snapshot, so that "there was none" can be put back too. On disk rather
	 * than in memory so that a run killed outright (out of memory, a timeout)
	 * is undone by the next one (snapshot_recover). Returns the files held.
	 */
	private static function snapshot_hold(array $snars) {
		$held = array();
		foreach ($snars as $s) {
			foreach (array($s, $s . '.tree') as $f) {
				if (is_file($f)) {
					if (!@copy($f, $f . '.held')) {
						throw new BackupRunnerException('Could not hold the snapshot ' . $f . ' aside before the run.');
					}
					@chmod($f . '.held', 0600);
				} elseif (@file_put_contents($f . '.none', '') === false) {
					throw new BackupRunnerException('Could not mark the snapshot ' . $f . ' as absent before the run.');
				}
				$held[] = $f;
			}
		}
		return $held;
	}

	/** Put every snapshot back as it stood before the run: its copy, or nothing when there was none. */
	private static function snapshot_restore(array $held) {
		foreach ($held as $f) {
			if (is_file($f . '.held')) {
				if (!@rename($f . '.held', $f)) {
					// A snapshot that cannot be put back must not stay advanced:
					// gone, the next run reads snar_lost and starts a chain — the
					// safe side.
					@unlink($f);
					@unlink($f . '.held');
				}
			} elseif (is_file($f . '.none')) {
				@unlink($f);
			}
			@unlink($f . '.none');
		}
	}

	/** The run committed: what was held is no longer needed. */
	private static function snapshot_release(array $held) {
		foreach ($held as $f) {
			@unlink($f . '.held');
			@unlink($f . '.none');
		}
	}

	/**
	 * Undo a run that died without undoing itself. Runs are serialized by the
	 * lock, so anything still held when one starts belongs to a run that was
	 * killed after its engines advanced a snapshot and before it committed or
	 * put the snapshot back. Returns how many snapshots were put back.
	 */
	private static function snapshot_recover(array $snars) {
		$left = array();
		foreach ($snars as $s) {
			foreach (array($s, $s . '.tree') as $f) {
				if (is_file($f . '.held') || is_file($f . '.none')) { $left[] = $f; }
			}
		}
		if ($left) {
			error_log('BackupRunner: an earlier run died holding ' . count($left) . ' snapshot file(s); putting them back.');
			self::snapshot_restore($left);
		}
		return count($left);
	}

	/**
	 * Archive the file tree, incrementally when the chain is being extended,
	 * streaming the encrypted archive straight into the bucket.
	 *
	 * The engine's stdout IS the archive (`--archive -`); its verdict on
	 * itself arrives afterwards in the report file (`--report`), because tar's
	 * exit status is known only once its output has closed. The upload is
	 * completed only when the report says the archive is whole: exit 0, tar 0
	 * or 1 (a file changed while being read — normal on a live tree), openssl
	 * 0, and at least 64 bytes sent. An openssl envelope around an empty
	 * stream is 32 bytes; whatever produced fewer than 64 was not tar archiving
	 * this tree, and a backup of nothing is never recorded as a backup.
	 */
	private static function run_files_engine(array $plan, $chain_id, $chain_d, $seq, $snar, $key_file, $exclude_file, $part) {
		$tools  = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools';
		$name   = BackupChain::artifact_name($part, $seq);
		$report = $chain_d . '/.' . $part . '-report-' . getmypid();

		$cmd = 'bash ' . escapeshellarg($tools . '/backup_files.sh')
			. ' ' . escapeshellarg($plan['project'])
			. ' --project-dir ' . escapeshellarg($plan['project_dir'] ?? PathHelper::getSiteRoot())
			. ' --part ' . escapeshellarg($part)
			. ' --archive - --report ' . escapeshellarg($report)
			. ' --snar ' . escapeshellarg($snar)
			. ' --key-file ' . escapeshellarg($key_file);

		foreach (self::extra_excludes() as $x) {
			$cmd .= ' --exclude ' . escapeshellarg($x);
		}
		// Every cloud blob's local paths: the objects index accounts for them,
		// so they never enter an archive — not even while they wait on disk
		// for a shelf.
		if ($exclude_file !== '') {
			$cmd .= ' --exclude-from ' . escapeshellarg($exclude_file);
		}

		$artifact = self::stream_engine($plan, $cmd, $report, $chain_id . '/', $name, $part,
			function (array $r, $bytes) {
				$tar = (int)($r['TAR_RC'] ?? 2);
				$enc = (int)($r['ENC_RC'] ?? 1);
				if ($enc !== 0) { return 'encrypting the archive failed (openssl exit ' . $enc . ')'; }
				if ($tar !== 0 && $tar !== 1) { return 'the archive failed (tar exit ' . $tar . ')'; }
				if ($bytes < self::MIN_ARCHIVE_BYTES) {
					return 'the archive is ' . $bytes . ' bytes — nothing was archived (tar exit ' . $tar
						. '). Refusing to record an empty backup';
				}
				return '';
			});
		$artifact['level'] = (int)($artifact['report']['LEVEL'] ?? 1);
		unset($artifact['report']);
		return $artifact;
	}

	/**
	 * Fewer bytes than this is not an archive. A gzipped tar holding even one
	 * entry is longer; an openssl envelope around an empty stream is 32 bytes.
	 */
	const MIN_ARCHIVE_BYTES = 64;

	/**
	 * Run an engine in stream mode and put its stdout in the bucket as one
	 * object, with nothing landing on disk.
	 *
	 * The engine's stdout goes to S3Signer::put_stream() with completion
	 * deferred; when the stream closes the process is reaped, its report file
	 * read, and $accept asked whether the archive is whole — it returns '' to
	 * complete the upload, or the reason to refuse it. A refused upload is
	 * aborted, so nothing partial or empty is ever in backup storage, and the
	 * refusal is thrown with the engine's stderr tail. The exit status is
	 * checked before $accept: an engine that exited non-zero is refused whatever
	 * its report says.
	 *
	 * Returns the artifact: name, key, bytes, sha256, kind, and the parsed
	 * report under 'report' for the caller to read LEVEL and the like. No path.
	 *
	 * @param callable $accept function(array $report, int $bytes): string
	 */
	private static function stream_engine(array $plan, $cmd, $report_file, $sub, $name, $kind, callable $accept) {
		list($creds, $bucket, $base_key) = self::destination($plan);
		$key = $base_key . $sub . $name;

		$err_file = tempnam(sys_get_temp_dir(), 'jy_engine_err_');
		@chmod($err_file, 0600);
		@unlink($report_file);

		$descriptors = array(
			0 => array('file', '/dev/null', 'r'),
			1 => array('pipe', 'w'),
			2 => array('file', $err_file, 'w'),
		);
		$proc = @proc_open(array('bash', '-c', $cmd), $descriptors, $pipes);
		if (!is_resource($proc)) {
			@unlink($err_file);
			throw new BackupRunnerException('The ' . $kind . ' engine could not be started.');
		}

		$resp = null;
		$failure = null;
		try {
			$resp = S3Signer::put_stream($creds, $bucket, '/' . ltrim($key, '/'), $pipes[1], 'application/octet-stream', false);
		} catch (\Throwable $e) {
			$failure = $e;
		}
		// Whatever became of the upload, the engine is reaped: closing its
		// stdout ends a producer still writing, and proc_close collects the
		// status. Only then are the report and stderr complete.
		@fclose($pipes[1]);
		$rc = (int)proc_close($proc);
		$stderr = (string)@file_get_contents($err_file);
		@unlink($err_file);
		$report = is_file($report_file) ? self::parse_kv((string)@file_get_contents($report_file)) : array();
		@unlink($report_file);

		if ($failure instanceof S3ObjectExistsException) {
			throw new BackupRunnerNameTakenException($name . ' is already in backup storage with other bytes, so this '
				. 'chain is not extended; the next run starts a new one.');
		}
		if ($failure !== null) {
			throw new BackupRunnerException('Streaming ' . $name . ' to the bucket failed: ' . $failure->getMessage()
				. ($stderr !== '' ? ' | engine: ' . self::tail($stderr) : ''));
		}
		if (empty($resp['pending'])) {
			// A part was refused; put_stream() has already aborted the upload.
			$msg = S3Signer::failure_text($resp);
			throw new BackupRunnerException('Upload of ' . $name . ' failed: ' . $msg
				. ($rc !== 0 ? ' (the ' . $kind . ' engine exited ' . $rc . ')' : ''));
		}

		$bytes = (int)$resp['bytes'];
		if ($rc !== 0) {
			// The report, when there is one, says which stage failed; the exit
			// status alone does not.
			$why = 'the ' . $kind . ' engine exited ' . $rc;
			$reason = $report ? (string)$accept($report, $bytes) : '';
			if ($reason !== '') { $why .= ': ' . $reason; }
		} elseif (!$report) {
			$why = 'the ' . $kind . ' engine wrote no report';
		} else {
			$why = (string)$accept($report, $bytes);
		}
		if ($why !== '') {
			S3Signer::abort_stream($resp['pending']);
			throw new BackupRunnerException(ucfirst($why) . '. ' . self::tail($stderr));
		}

		try {
			$final = S3Signer::complete_stream($resp['pending']);
		} catch (S3ObjectExistsException $e) {
			// A short stream is sent here, as one request: its name may be taken.
			throw new BackupRunnerNameTakenException($name . ' is already in backup storage with other bytes, so this '
				. 'chain is not extended; the next run starts a new one.');
		}
		$status = (int)($final['status'] ?? 0);
		if ($status < 200 || $status >= 300) {
			$msg = S3Signer::failure_text($final);
			throw new BackupRunnerException('Upload of ' . $name . ' failed: ' . $msg);
		}

		// Recorded from the hash taken as the bytes went up: the ledger's claim
		// — this machine made these bytes — holds exactly as for a file.
		if (!BackupLedger::record_hash($plan['profile'], $sub . $name, (string)$final['sha256'], $bytes, $key)) {
			self::report_unledgered(array($name));
		}

		return array(
			'name'   => $name,
			'key'    => $key,
			'bytes'  => $bytes,
			'sha256' => (string)$final['sha256'],
			'kind'   => $kind,
			'report' => $report,
		);
	}

	/**
	 * Dump the database in full, as its own artifact, on every run — streamed
	 * straight to the bucket as db-{seq}.sql.gz.enc, the object key from the
	 * start. The upload completes only when pg_dump exited 0 and openssl 0: a
	 * dump that failed part-way is never in backup storage.
	 */
	private static function run_db_engine(array $plan, $chain_id, $chain_d, $seq, $key_file) {
		$name   = BackupChain::artifact_name('db', $seq);
		$report = $chain_d . '/.db-report-' . getmypid();
		$cmd = self::database_stream_command($plan, $key_file, $report);
		$artifact = self::stream_engine($plan, $cmd, $report, $chain_id . '/', $name, 'db', array(__CLASS__, 'accept_dump'));
		unset($artifact['report']);
		return $artifact;
	}

	/** The database engine in stream mode: encrypted dump on stdout, verdict in the report. */
	private static function database_stream_command(array $plan, $key_file, $report) {
		$tools = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools';
		$db    = $plan['database'] ?? self::database_name();
		return 'bash ' . escapeshellarg($tools . '/backup_database.sh')
			. ' --non-interactive --key-file ' . escapeshellarg($key_file)
			. ' --archive - --report ' . escapeshellarg($report)
			. ' ' . escapeshellarg($db);
	}

	/** The stream_engine() acceptance rule for a dump: pg_dump 0, openssl 0, and more than an empty envelope. */
	public static function accept_dump(array $r, $bytes) {
		$dump = (int)($r['DUMP_RC'] ?? 1);
		$enc  = (int)($r['ENC_RC'] ?? 1);
		if ($dump !== 0) { return 'the database dump failed (pg_dump exit ' . $dump . ')'; }
		if ($enc !== 0) { return 'encrypting the dump failed (openssl exit ' . $enc . ')'; }
		if ($bytes < self::MIN_ARCHIVE_BYTES) {
			return 'the dump is ' . $bytes . ' bytes — nothing was dumped. Refusing to record an empty backup';
		}
		return '';
	}

	/**
	 * The bits a restore needs that are not in the project tree: the site's
	 * SHAPE, the Apache virtualhost, and a note of what this run was. Small, and
	 * rewritten every run rather than made incremental — there is nothing to save.
	 *
	 * The virtualhost travels for reference, not for reinstallation. A restore
	 * always regenerates the serving config from the platform's own templates
	 * and only keeps this copy beside the live file when the two differ, because
	 * a container's internal virtualhost on a plain server is a site with no
	 * HTTPS — which is exactly how a rebuild drill lost its certificate.
	 */
	private static function build_meta(array $plan, $chain_d, $seq, $key_file) {
		$stage = $chain_d . '/.meta-' . getmypid();
		if (!@mkdir($stage . '/apache_config', 0700, true)) {
			return null;
		}

		$vhost_captured = false;
		foreach (array(
			'/etc/apache2/sites-available/' . $plan['project'] . '.conf',
			'/etc/httpd/conf.d/' . $plan['project'] . '.conf',
		) as $vhost) {
			if (is_readable($vhost)) {
				$vhost_captured = @copy($vhost, $stage . '/apache_config/' . basename($vhost));
				break;
			}
		}

		// shape.json: the machine-readable answer to "what was this site running
		// on". A restore reads it to say what it is landing on versus what it came
		// from, and never has to guess. Written by the same script that reads it
		// back on the way in, so the archive path and the chain path cannot
		// describe a site differently.
		$shaper = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/reconcile_site.sh';
		if (is_file($shaper)) {
			$shape_cmd = 'bash ' . escapeshellarg($shaper)
				. ' ' . escapeshellarg($plan['project'])
				. ' --print-shape'
				. ' --site-dir ' . escapeshellarg(PathHelper::getSiteRoot())
				. ' --vhost-captured ' . ($vhost_captured ? 'yes' : 'no')
				. ' --out ' . escapeshellarg($stage . '/shape.json');
			$sh_out = array(); $sh_rc = 0;
			exec($shape_cmd . ' 2>&1', $sh_out, $sh_rc);
			if ($sh_rc !== 0) {
				// A backup without a shape is restorable — the restore treats it as
				// shape-unknown and reconciles against the target anyway — so this
				// is never a reason to fail the run.
				error_log('BackupRunner: could not record the site shape; continuing without it.');
			}
		}

		@file_put_contents($stage . '/backup_info.txt',
			"Project: {$plan['project']}\nSlug: {$plan['slug']}\nRun: {$seq}\n"
			. 'Taken: ' . gmdate('Y-m-d H:i:s') . " UTC\n");

		$target = $chain_d . '/' . BackupChain::artifact_name('meta', $seq);
		$cmd = '( set -o pipefail; tar -czf - -C ' . escapeshellarg($stage) . ' . '
			 . '| openssl enc -aes-256-cbc -salt -pbkdf2 -pass fd:3 -out ' . escapeshellarg($target)
			 . ' ) 3< ' . escapeshellarg($key_file);

		$out = array(); $rc = 0;
		exec('bash -c ' . escapeshellarg($cmd) . ' 2>&1', $out, $rc);
		PathHelper::deleteTree($stage);

		if ($rc !== 0 || !is_file($target)) {
			error_log('BackupRunner: metadata artifact failed; continuing without it.');
			return null;
		}
		@chmod($target, 0600);

		return array(
			'name'   => basename($target),
			'path'   => $target,
			'bytes'  => (int)filesize($target),
			'sha256' => hash_file('sha256', $target),
			'kind'   => 'meta',
		);
	}

	/**
	 * Tell the management node's broker the run is done: every object it
	 * wrote, with its size and sha256, and the chain it extended. Called once
	 * everything is uploaded and before the run is committed here, so a run
	 * the broker did not record is a failed run — undone like any other — and
	 * its retry signs the same names again. A plan with no broker has nothing
	 * to tell.
	 */
	private static function finish_broker_run(array $plan, $chain_id) {
		if (empty($plan['broker'])) {
			return;
		}
		try {
			$plan['broker']->finish((string)$chain_id);
		} catch (\Throwable $e) {
			throw new BackupRunnerException('Backup storage did not record this run, so it is not kept: ' . $e->getMessage());
		}
	}

	/**
	 * Upload what a run made on disk plus the manifest; streamed artifacts pass
	 * through keyed. The manifest goes up under $stored_name (a version-3 run's
	 * own manifest-{seq}.json) and is ledgered under manifest.json, the name
	 * every staged chain reads it by, so each run's manifest is one more
	 * version of that one name.
	 */
	private static function upload_chain(array $plan, $chain_id, array $artifacts, $manifest_path, $stored_name) {
		$to_send = array_values($artifacts);
		$to_send[] = array(
			'name'        => (string)$stored_name,
			'ledger_name' => BackupChain::MANIFEST_NAME,
			'path'        => $manifest_path,
			'bytes'       => (int)filesize($manifest_path),
			'kind'        => 'manifest',
		);
		return self::upload($plan, $to_send, $chain_id . '/');
	}

	/**
	 * Retention over CHAINS, not runs.
	 *
	 * A chain is kept or deleted whole. Deleting the oldest few runs of a chain
	 * would leave incrementals whose full is gone — which is not a smaller
	 * backup, it is no backup, and it would look like a restore point right up
	 * until someone needed it.
	 *
	 * What the window finds surplus goes only as BackupSafety allows: the
	 * newest verified restore point and everything newer stay, the newest
	 * chain stays, and a chain is deleted only once a pass CONFIRM_HOURS
	 * earlier found it surplus too (bkh_surplus_time on its rows).
	 *
	 * A plan that does not prune the bucket (the manager profile) removes the
	 * records only, by the window alone: the management node deletes the
	 * objects under its own rules, so this site's list must stop naming them.
	 * Records removed that way are not counted as pruned — this machine
	 * deleted nothing.
	 *
	 * $now is the clock the decision reads, for a test that runs two passes a
	 * day apart.
	 */
	public static function enforce_chain_retention(array $plan, ?array &$pruned_indexes = null, $now = null) {
		if (($plan['broker'] ?? null) instanceof ServicesShelfBroker) {
			return self::reconcile_service_records($plan, $now);
		}
		if (empty($plan['keep_days'])) {
			return 0;
		}
		$now = ($now === null) ? time() : (int)$now;
		$targets = array();
		$deletes = !empty($plan['prunes_cloud']);
		list($points, $chains) = self::retention_points($plan, true);
		$surplus = self::surplus($points, $plan['keep_days'], $now);
		if ($deletes) {
			list($other, $runs) = self::retention_points($plan, false);
			$decision = BackupSafety::confirm($points, $surplus, self::listed_before($chains), $now, $other,
				function (string $item) use ($plan, $chains, $runs, &$targets) { return self::is_stored($plan, $chains[$item] ?? $runs[$item], $targets); });
			self::say_unseen($decision);
			self::stamp_surplus($chains, $decision['listed']);
			$surplus = $decision['delete'];
		}
		if (!$surplus) {
			return 0;
		}

		$pruned = 0;
		$until = microtime(true) + self::PRUNE_PASS_SECONDS;
		foreach ($surplus as $cid) {
			if (microtime(true) > $until) { break; }
			$folders = array();
			try {
				$runs = self::runs_of($chains[$cid]);
				// A chain is deleted whole or not at all: while object lock holds
				// any of its runs it stays surplus for a pass after that date (F8).
				$held = 0;
				foreach ($deletes ? $runs : array() as $row) {
					$held = max($held, $row->held_until());
				}
				if ($held > $now || ($deletes && self::chain_folder_held($plan, $runs, $cid, $targets, $now))) {
					continue;
				}
				// Each run is deleted from the target it went to, never "the
				// current one": after a switch the old chains are still on the
				// old target, and a 404 from the wrong bucket is not a deletion.
				foreach ($deletes ? $runs : array() as $row) {
					$rplan = self::row_plan($plan, $row, $targets);
					// A run kept in getjoinery's backup storage is pruned there,
					// whatever this site backs up to now: its records go below.
					if ($rplan['target'] instanceof BackupTarget && $rplan['target']->is_service()) {
						continue;
					}
					// Read what this run's index names BEFORE it goes: the object
					// family is pruned by exactly that, per target
					// (enforce_object_retention).
					if ($pruned_indexes !== null) {
						$tid = (int)($rplan['target']->key ?? 0);
						$pruned_indexes[$tid] = ($pruned_indexes[$tid] ?? array()) + self::index_entries_of_rows($rplan, array($row));
					}
					self::delete_row_objects($rplan, $row);
					foreach ($row->object_keys() as $key) {
						if (basename(dirname($key)) === $cid) {
							$folders[dirname($key) . '/'] = $rplan;
						}
					}
				}
				// A run that failed and was never retried at that number left
				// objects no row names — a manifest, an artifact a lock kept
				// from being discarded: everything in the chain's folder goes
				// with the chain. One still locked keeps the chain for a later
				// pass, so nothing is left behind unnamed.
				foreach ($folders as $folder => $rplan) {
					$creds = $rplan['target']->get_credentials();
					$bucket = trim((string)$rplan['target']->get('bkt_bucket'));
					foreach (S3Signer::list($creds, $bucket, ltrim($folder, '/')) as $o) {
						$key = (string)($o['key'] ?? '');
						if (dirname($key) . '/' !== ltrim($folder, '/')) {
							continue;
						}
						$resp = S3Signer::delete($creds, $bucket, '/' . $key);
						$status = (int)($resp['status'] ?? 0);
						if (($status < 200 || $status >= 300) && $status !== 404) {
							throw new BackupRunnerException('HTTP ' . $status . ' deleting ' . $key . ' from the chain\'s folder: '
								. (S3Signer::extract_error((string)($resp['body'] ?? '')) ?: 'refused'));
						}
					}
				}
				// Only once every object of the chain is gone are its rows
				// marked deleted — a half-deleted chain must keep looking like
				// a chain that still needs deleting, not like one that is done.
				// Pruned as well as deleted so the history shows a cleaned-up
				// chain rather than dropping it (a manual hide sets only delete).
				$stamp = gmdate('Y-m-d H:i:s');
				foreach ($runs as $row) {
					$row->set('bkh_pruned_time', $stamp);
					$row->set('bkh_delete_time', $stamp);
					$row->save();
				}
				PathHelper::deleteTree(self::chain_dir($plan, $cid));
				$pruned++;
			} catch (\Throwable $e) {
				self::could_not('chain retention failed for ' . $cid, $e->getMessage());
			}
		}
		return $deletes ? $pruned : 0;
	}

	/**
	 * Whether object lock still holds anything in a chain's folder on a target
	 * that locks — a failed run's leftover is written after the last run that
	 * succeeded, so the rows alone can say free too early. Judged from the
	 * listing's newest LastModified (BackupTarget::held_until()); a chain held
	 * waits quietly, surplus, as one its rows hold does.
	 */
	private static function chain_folder_held(array $plan, array $rows, $cid, array &$targets, $now) {
		$folders = array();
		foreach ($rows as $row) {
			try {
				$rplan = self::row_plan($plan, $row, $targets);
			} catch (\Throwable $e) {
				return false;   // the delete path reports it
			}
			if (!($rplan['target'] instanceof BackupTarget) || $rplan['target']->lock_days() <= 0) {
				continue;
			}
			foreach ($row->object_keys() as $key) {
				if (basename(dirname($key)) === $cid) {
					$folders[dirname($key) . '/'] = $rplan['target'];
				}
			}
		}
		foreach ($folders as $folder => $target) {
			try {
				$newest = 0;
				foreach (S3Signer::list($target->get_credentials(), trim((string)$target->get('bkt_bucket')), ltrim($folder, '/')) as $o) {
					$newest = max($newest, (int)strtotime((string)($o['last_modified'] ?? '')));
				}
				if ($newest && $target->held_until($newest) > (int)$now) {
					return true;
				}
			} catch (\Throwable $e) {
				return false;
			}
		}
		return false;
	}

	/**
	 * One family of this plan's offsite restore points, newest first, for
	 * retention: chains (each point a chain, started when its oldest run
	 * did, verified when any of its runs passed a verify) or standalone runs
	 * (each point one row). A chain is a whole site, a standalone run what its
	 * row says. Every point is complete: a run whose files were deleted is no
	 * longer among the rows read, and is_stored() looks at the ones a decision
	 * leans on. Returns [points, item => rows], the rows as
	 * BackupHistory::kept_offsite() reads them; runs_of() loads the ones acted
	 * on. Every kept run is read, however many: a cut-off list would keep all
	 * that lies past it for ever.
	 */
	private static function retention_points(array $plan, $chained) {
		$groups = array();
		foreach (BackupHistory::kept_offsite((string)$plan['slug'], (string)$plan['profile'], (bool)$chained) as $r) {
			$item = $chained ? (string)$r['chain_id'] : (string)$r['id'];
			if ($item === '') { continue; }
			$groups[$item][] = $r;
		}
		$points = array();
		foreach ($groups as $item => $group) {
			$verified = false;
			foreach ($group as $r) {
				if ((string)$r['verify_outcome'] === 'pass') { $verified = true; }
			}
			// Rows came back newest first: the last is where the point started.
			$points[] = array('item' => (string)$item, 'verified' => $verified, 'complete' => true,
				'type' => $chained ? 'project' : (string)$group[0]['type'],
				'time' => (int)strtotime(end($group)['start_time'] . ' UTC'));
		}
		return array($points, $groups);
	}

	/**
	 * Whether every object a restore point's rows name is in its storage: the
	 * rows do not know of a delete made in the bucket by hand. Asked by
	 * BackupSafety::confirm() of the few points that would let others go. A
	 * point whose target this site no longer has, or that getjoinery keeps,
	 * cannot be seen from here and lets nothing go; null when storage did not
	 * answer.
	 */
	private static function is_stored(array $plan, array $rows, array &$targets): ?bool {
		$listed = array();
		foreach (self::runs_of($rows) as $row) {
			try {
				$target = self::row_plan($plan, $row, $targets)['target'];
			} catch (\Throwable $e) {
				return false;
			}
			$keys = $row->object_keys();
			if (!$keys || ($target instanceof BackupTarget && $target->is_service())) {
				return false;
			}
			foreach ($keys as $key) {
				$key = ltrim((string)$key, '/');
				// A chain's folder once; a standalone run's files by their own
				// names, since its folder is the whole site's.
				$prefix = $row->get('bkh_chain_id') ? dirname($key) . '/' : $key;
				$at = (int)($target->key ?? 0) . '|' . $prefix;
				if (!isset($listed[$at])) {
					try {
						$listed[$at] = array_column(S3Signer::list($target->get_credentials(), trim((string)$target->get('bkt_bucket')), $prefix), 'size', 'key');
					} catch (\Throwable $e) {
						return null;
					}
				}
				if (!isset($listed[$at][$key])) {
					return false;
				}
			}
		}
		return true;
	}

	/** Say it when a retention pass let nothing go because storage did not answer. */
	private static function say_unseen(array $decision): void {
		if (in_array('unseen', $decision['held'], true)) {
			self::could_not('retention', 'the newest backups could not be looked at in backup storage, so none was let go');
		}
	}

	/** The runs behind one retention point's rows, as models. */
	private static function runs_of(array $rows): array {
		$runs = array();
		foreach ($rows as $r) {
			$runs[] = new BackupHistory((int)$r['id'], TRUE);
		}
		return $runs;
	}

	/**
	 * How long one retention family deletes for in one run. A site with years of
	 * surplus runs has thousands of objects to delete, one request each, while
	 * its backup lock is held; the next run goes on with what is left.
	 */
	const PRUNE_PASS_SECONDS = 900;

	/** When each point was first found surplus, from its rows: item => unix time. */
	private static function listed_before(array $groups) {
		$listed = array();
		foreach ($groups as $item => $rows) {
			foreach ($rows as $r) {
				$t = trim((string)$r['surplus_time']);
				if ($t !== '') {
					$listed[$item] = (int)strtotime($t . ' UTC');
					break;
				}
			}
		}
		return $listed;
	}

	/**
	 * Write this pass's surplus listing onto the rows: a point still surplus
	 * keeps (or gets) its first-found time, and any other point loses one.
	 */
	private static function stamp_surplus(array $groups, array $listed) {
		foreach ($groups as $item => $rows) {
			$want = isset($listed[$item]) ? gmdate('Y-m-d H:i:s', (int)$listed[$item]) : null;
			foreach ($rows as $r) {
				$have = trim((string)$r['surplus_time']);
				if ($want === null && $have === '') { continue; }
				if ($want !== null && $have !== '') { continue; }
				try {
					$run = new BackupHistory((int)$r['id'], TRUE);
					$run->set('bkh_surplus_time', $want);
					$run->save();
				} catch (\Throwable $e) {
					error_log('BackupRunner: could not record history ' . $r['id'] . ' as surplus: ' . $e->getMessage());
				}
			}
		}
	}

	// ------------------------------------------------------------------ full

	private static function execute_full(array $plan, BackupHistory $history) {
		$dir = $plan['output_dir'];
		if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
			throw new BackupRunnerException("The backup directory {$dir} does not exist and could not be created.");
		}
		if (!is_writable($dir)) {
			throw new BackupRunnerException("The backup directory {$dir} is not writable by " . self::whoami() . '.');
		}

		$refusal = self::preflight_refusal(self::local_need($plan, array(), ''), self::free_bytes($plan, $dir), 0);
		if ($refusal !== '') {
			throw new BackupRunnerException($refusal);
		}

		$objects = null;
		if ($plan['type'] === 'project') {
			// The archive is named before it is made (its envelope is minted for
			// the name), so the index that goes with it can be named here too.
			$name     = $plan['project'] . '-' . gmdate('Ymd_His', BackupChain::stamp_time());
			$objects  = self::begin_objects($plan, $name . '.tar.gz.enc');
			// The index is written once the archive is in backup storage and
			// before the envelope, whose tamper tag covers both.
			$write_index = !$objects ? null : function ($archive_name) use ($plan, &$objects, $dir) {
				return self::write_index_artifact($plan, $objects, $dir . '/' . BackupNaming::index_for_archive($archive_name));
			};
			try {
				$artifacts = self::stream_standalone_project($plan, $dir, $name, $objects ? $objects['exclude'] : '', $write_index);
			} finally {
				if ($objects && $objects['exclude'] !== '') { @unlink($objects['exclude']); }
			}
		} else {
			$artifacts = self::stream_standalone_database($plan, $dir);
		}
		$archive_name  = $artifacts[0]['name'];
		$archive_bytes = (int)$artifacts[0]['bytes'];

		$uploaded = self::upload($plan, $artifacts);
		self::finish_broker_run($plan, '');
		$history->set_artifacts($uploaded);
		$history->set('bkh_upload_time', gmdate('Y-m-d H:i:s'));
		$history->set('bkh_outcome', 'success');
		$history->set('bkh_finish_time', gmdate('Y-m-d H:i:s'));
		$history->set('bkh_message', 'Backed up ' . $archive_name . ($objects ? self::objects_note($objects) : ''));
		$unrecorded = self::record_stored($history);

		if ($plan['delete_local']) {
			// A streamed archive has no local copy; what is left is the envelope
			// sidecar beside where it would have been, and the objects index.
			foreach ($artifacts as $a) {
				if (!empty($a['path'])) { @unlink($a['path']); }
			}
		}

		$released = $objects ? self::finish_objects($plan, $objects) : 0;
		self::write_ledger_file($plan, $history, $uploaded, $objects);
		$cleaned = self::clean_up($plan, 'restore point');

		$msg = 'Backed up ' . $archive_name . ' (' . self::human($archive_bytes) . ')'
			. ' to ' . $plan['target']->get('bkt_name');
		if ($objects) { $msg .= self::objects_message($objects, $released); }
		$msg .= $cleaned . $unrecorded;

		// A standalone archive is whole by construction: level 0.
		return array('status' => 'success', 'message' => $msg, 'level' => 0, 'bytes' => $archive_bytes);
	}

	/**
	 * What every finished run does last. Only now, with the run safely offsite
	 * and its row saying so, is it sound to delete anything.
	 *
	 * Both retention families run on every backup, so a site switched between
	 * modes still ages its old backups out. Each pass only ever sees its own
	 * kind: cloud retention skips chain rows entirely, so it can never delete a
	 * chain's full out from under its incrementals. Objects are a third family,
	 * pruned by what the first two pruned.
	 *
	 * Never throws. The run is already stored and recorded as good, and a
	 * failure to tidy up after it must not turn it into a failed one: the part
	 * that failed is logged and named in the run's message, the others still
	 * run, and the next run does it again. What stays undone run after run is
	 * kept with since when (BackupCleanup), and said where backups are looked at.
	 *
	 * $what is what this kind of run calls the things it prunes. Returns the
	 * clauses for the run's message.
	 */
	private static function clean_up(array $plan, string $what): string {
		$undone = array();
		$part = function (string $name, callable $do) use (&$undone) {
			self::$not_done = array();
			$did = null;
			try {
				$did = $do();
			} catch (\Throwable $e) {
				self::could_not('cleaning up ' . $name . ' failed', $e->getMessage());
			}
			if (self::$not_done) {
				$more = count(self::$not_done) - 1;
				$undone[$name] = self::$not_done[0] . ($more ? ', and ' . $more . ' more' : '');
			}
			return $did;
		};
		$pruned_indexes = array();
		$pruned = (int)$part('old backups', function () use ($plan, &$pruned_indexes) {
			return self::enforce_chain_retention($plan, $pruned_indexes);
		});
		$pruned += (int)$part('old standalone backups', function () use ($plan, &$pruned_indexes) {
			return self::enforce_cloud_retention($plan, $pruned_indexes);
		});
		$objects = (int)$part('offloaded files', function () use ($plan, &$pruned_indexes) {
			return self::enforce_object_retention($plan, $pruned_indexes);
		});
		$swept  = (int)$part('files on this server', function () use ($plan) { return self::sweep_local($plan); });
		$hidden = (string)$part('hidden versions', function () use ($plan) { return self::sweep_hidden_versions($plan); });
		BackupCleanup::note((string)$plan['output_dir'], $undone);

		$msg = '';
		if ($pruned)  { $msg .= "; pruned {$pruned} old {$what}" . ($pruned === 1 ? '' : 's'); }
		if ($objects) { $msg .= "; removed {$objects} offloaded file" . ($objects === 1 ? '' : 's') . ' no kept backup names'; }
		if ($swept)   { $msg .= "; swept {$swept} local file" . ($swept === 1 ? '' : 's'); }
		if ($hidden !== '') { $msg .= '; ' . $hidden; }
		if ($undone) {
			$said = array();
			foreach ($undone as $name => $why) { $said[] = $name . ': ' . $why; }
			$msg .= '; cleaning up did not finish and is tried again by the next run (' . implode('; ', $said) . ')';
		}
		return $msg;
	}

	/** What the clean-up part under way could not do and went on past: one stubborn object must not stop the rest. */
	private static array $not_done = array();

	/** Log what a clean-up part could not do, and keep the reason for clean_up() to say. */
	private static function could_not(string $what, string $why): void {
		error_log('BackupRunner: ' . $what . ': ' . $why);
		self::$not_done[] = self::in_one_line($why);
	}

	/**
	 * A standalone whole-site archive, streamed: backup_project.sh archives the
	 * staged dump, apache_config/ and shape.json together with the LIVE tree in
	 * one tar, piped through openssl to stdout, and stream_engine() puts it in
	 * the bucket as it flows. No copy of the site is made and no archive lands
	 * on disk; the staging directory holds the compressed dump for the length
	 * of the tar and is removed with it.
	 *
	 * The object is named here, before the engine runs, so the envelope can be
	 * minted for it and its sidecar written beside where the archive would
	 * have been — the sidecar is the one artifact of this run that is a file.
	 *
	 * $write_index, when the run has offloaded files, takes the archive's name
	 * and writes the index that goes with it; the envelope's tamper tag covers
	 * the archive and that index.
	 *
	 * Returns [archive artifact (streamed: key, no path), envelope artifact (path)],
	 * then the index artifact when one was written.
	 */
	private static function stream_standalone_project(array $plan, $dir, $name = '', $exclude_file = '', ?callable $write_index = null) {
		$tools  = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools';
		if ($name === '') { $name = $plan['project'] . '-' . gmdate('Ymd_His', BackupChain::stamp_time()); }
		$object = $name . '.tar.gz.enc';

		$mint     = BackupEnvelope::mint_tagged($object, $plan['recipients']);
		$key_file = $dir . '/.jy_selfbackup_' . getmypid() . '.key';
		$report   = $dir . '/.project-report-' . getmypid();
		self::write_private($key_file, $mint['data_key']);

		$cmd = 'bash ' . escapeshellarg($tools . '/backup_project.sh')
			. ' ' . escapeshellarg($plan['project'])
			. ' --non-interactive --output-dir ' . escapeshellarg($dir)
			. ' --key-file ' . escapeshellarg($key_file)
			. ' --name ' . escapeshellarg($name)
			. ' --archive - --report ' . escapeshellarg($report);
		if (!empty($plan['project_dir'])) {
			$cmd .= ' --project-dir ' . escapeshellarg($plan['project_dir']);
		}
		foreach (self::extra_excludes() as $x) {
			$cmd .= ' --exclude ' . escapeshellarg($x);
		}
		if ($exclude_file !== '') {
			$cmd .= ' --exclude-from ' . escapeshellarg($exclude_file);
		}

		try {
			$artifact = self::stream_engine($plan, $cmd, $report, '', $object, 'archive',
				function (array $r, $bytes) {
					$tar = (int)($r['TAR_RC'] ?? 2);
					$enc = (int)($r['ENC_RC'] ?? 1);
					if ($enc !== 0) { return 'encrypting the archive failed (openssl exit ' . $enc . ')'; }
					if ($tar !== 0 && $tar !== 1) { return 'the archive failed (tar exit ' . $tar . ')'; }
					if ($bytes < self::MIN_ARCHIVE_BYTES) {
						return 'the archive is ' . $bytes . ' bytes — nothing was archived (tar exit ' . $tar
							. '). Refusing to record an empty backup';
					}
					return '';
				});
		} finally {
			self::shred($key_file);
		}
		unset($artifact['report']);

		$index = $write_index ? $write_index($artifact['name']) : null;
		$sidecar = $dir . '/' . $object . BackupEnvelope::SIDECAR_SUFFIX;
		BackupEnvelope::write_sidecar($sidecar, self::tagged_envelope($mint, $artifact, $index));

		$out = array(
			$artifact,
			array('name' => basename($sidecar), 'path' => $sidecar,
			      'bytes' => (int)@filesize($sidecar), 'kind' => 'envelope'),
		);
		if ($index) { $out[] = $index; }
		return $out;
	}

	/** A standalone archive's envelope with its tamper tag over the archive, and the index beside it. */
	private static function tagged_envelope(array $mint, array $archive, ?array $index = null) {
		try {
			return BackupEnvelope::with_archive_tag($mint['envelope'], $mint['data_key'], $archive, $index);
		} catch (BackupTagException $e) {
			throw new BackupRunnerException($e->getMessage());
		}
	}

	/**
	 * A standalone database dump, streamed: named the way the engine names a
	 * dump ({database}-{stamp}.sql.gz.enc), so nothing that reads backup storage can
	 * tell it from one the engine wrote. The envelope is minted for the name up
	 * front and its sidecar is the run's one file.
	 *
	 * Returns [archive artifact (streamed: key, no path), envelope artifact (path)].
	 */
	private static function stream_standalone_database(array $plan, $dir) {
		$db     = $plan['database'] ?? self::database_name();
		$object = $db . '-' . gmdate('Ymd_His', BackupChain::stamp_time()) . '.sql.gz.enc';

		$mint     = BackupEnvelope::mint_tagged($object, $plan['recipients']);
		$key_file = $dir . '/.jy_selfbackup_' . getmypid() . '.key';
		$report   = $dir . '/.db-report-' . getmypid();
		self::write_private($key_file, $mint['data_key']);

		try {
			$artifact = self::stream_engine($plan, self::database_stream_command($plan, $key_file, $report),
				$report, '', $object, 'archive', array(__CLASS__, 'accept_dump'));
		} finally {
			self::shred($key_file);
		}
		unset($artifact['report']);

		$sidecar = $dir . '/' . $object . BackupEnvelope::SIDECAR_SUFFIX;
		BackupEnvelope::write_sidecar($sidecar, self::tagged_envelope($mint, $artifact));

		return array(
			$artifact,
			array('name' => basename($sidecar), 'path' => $sidecar,
			      'bytes' => (int)@filesize($sidecar), 'kind' => 'envelope'),
		);
	}

	/**
	 * Where a run's objects go: the target's credentials, its bucket, and the
	 * key prefix every artifact of this profile is filed under.
	 *
	 * The profile segment is what stops two parties' backups landing in one
	 * pile: without it a listing cannot tell whose backup is whose, and
	 * neither party's retention can reason about backup storage it is responsible
	 * for.
	 */
	private static function destination(array $plan) {
		$target = $plan['target'];
		// A site's own target writes through its write credential, which locks
		// what it puts when the target says so (F8); a broker run is its own.
		$creds  = ($target instanceof BackupTarget) ? $target->write_credentials() : $target->get_credentials();
		if (empty($creds)) {
			throw new BackupRunnerException('The backup target has no stored credentials.');
		}
		$bucket = trim((string)$target->get('bkt_bucket'));
		if ($bucket === '') {
			throw new BackupRunnerException('The backup target has no bucket configured.');
		}
		$prefix = BackupTarget::normalise_prefix((string)$target->get('bkt_path_prefix'));
		$base_key = $prefix . '/' . $plan['slug'] . '/' . BackupProfile::path_segment($plan['profile']) . '/';
		return array($creds, $bucket, $base_key);
	}

	/**
	 * Upload a run's file artifacts and return every artifact keyed, in order.
	 * An artifact that streamed to the bucket already carries its key and no
	 * path; it is passed through as it is.
	 */
	private static function upload(array $plan, array $artifacts, $sub = '') {
		list($creds, $bucket, $base_key) = self::destination($plan);

		$out = array();
		$unledgered = array();
		foreach ($artifacts as $a) {
			if (!empty($a['key'])) {
				$out[] = $a;
				continue;
			}
			$key = $base_key . $sub . $a['name'];
			try {
				$resp = S3Signer::put_file($creds, $bucket, '/' . ltrim($key, '/'), $a['path']);
			} catch (S3ObjectExistsException $e) {
				// Nothing is written twice. These very bytes there is this
				// artifact stored; other bytes under its name is a name taken.
				if ((string)$e->sha256 === '' || !hash_equals((string)$e->sha256, (string)hash_file('sha256', $a['path']))) {
					throw new BackupRunnerNameTakenException($a['name'] . ' is already in backup storage with other bytes, '
						. 'so this chain is not extended; the next run starts a new one.');
				}
				$resp = array('status' => 200, 'body' => '');
			}
			$status = (int)($resp['status'] ?? 0);
			if ($status < 200 || $status >= 300) {
				$msg = S3Signer::failure_text($resp);
				throw new BackupRunnerException('Upload of ' . $a['name'] . ' failed: ' . $msg);
			}

			// Record what went up, hashed from the file that went up, on the
			// machine that made it. This is the only moment the bytes and the
			// name are together somewhere no management node has ever been, so
			// it is the only moment a record of the pairing is worth anything.
			// The relative name is what a later download will ask for, chain
			// subdirectory included.
			if (!BackupLedger::record($plan['profile'], $sub . ($a['ledger_name'] ?? $a['name']), $a['path'], $key)) {
				$unledgered[] = $a['name'];
			}

			$a['key'] = $key;
			if (empty($a['sha256'])) {
				$a['sha256'] = (string)hash_file('sha256', $a['path']);
			}
			$out[] = $a;
		}

		if ($unledgered) {
			self::report_unledgered($unledgered);
		}

		return $out;
	}

	/** Where a run's ledger file goes in the site's own bucket: {prefix}/{slug}/ledger/{history id}.json. */
	public static function ledger_file_key(array $plan, $history_id) {
		return BackupTarget::normalise_prefix((string)$plan['target']->get('bkt_path_prefix')) . '/' . $plan['slug']
			. '/ledger/' . (int)$history_id . '.json';
	}

	/**
	 * The run's ledger file in this site's own bucket (specs/storage_targets.md
	 * F4): every object the run put there, with key, bytes and sha256, and the
	 * run's time, profile and chain, written with this site's key once the run
	 * is committed. With the site's database lost, it is where the manifest's
	 * hash comes from for a shell restore. A run through a management node's
	 * broker has its ledger file written there, by the bucket's owner. A
	 * failure is logged and never fails a run that is already offsite.
	 */
	private static function write_ledger_file(array $plan, BackupHistory $history, array $uploaded, $objects = null) {
		if (!empty($plan['broker']) || empty($plan['prunes_cloud']) || empty($plan['target'])) {
			return;
		}
		try {
			list($creds, $bucket, $base_key) = self::destination($plan);
			$entries = array();
			foreach ($uploaded as $a) {
				if (!empty($a['key'])) {
					$entries[] = array('key' => (string)$a['key'], 'bytes' => (int)($a['bytes'] ?? 0), 'sha256' => (string)($a['sha256'] ?? ''));
				}
			}
			foreach ((array)($objects['stored'] ?? array()) as $name => $e) {
				$entries[] = array('key' => $base_key . BackupObjects::object_relname((string)$e['epoch'], (string)$name),
					'bytes' => (int)($e['object_bytes'] ?? 0), 'sha256' => (string)($e['object_sha256'] ?? ''));
			}
			$body = json_encode(array(
				'version'  => 1,
				'run_id'   => (int)$history->key,
				'kind'     => 'backup',
				'owner'    => (string)$plan['slug'],
				'profile'  => BackupProfile::path_segment($plan['profile']),
				'chain'    => (string)$history->get('bkh_chain_id'),
				'started'  => (string)$history->get('bkh_start_time'),
				'finished' => (string)$history->get('bkh_finish_time'),
				'objects'  => $entries,
			), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
			$tmp = tempnam(sys_get_temp_dir(), 'jy_ledger_');
			try {
				file_put_contents($tmp, $body);
				$resp = S3Signer::put_file($creds, $bucket, '/' . self::ledger_file_key($plan, $history->key), $tmp, 'application/json');
			} finally {
				@unlink($tmp);
			}
			$status = (int)($resp['status'] ?? 0);
			if ($status < 200 || $status >= 300) {
				throw new BackupRunnerException('HTTP ' . $status . ' ' . S3Signer::extract_error($resp['body'] ?? ''));
			}
		} catch (\Throwable $e) {
			error_log('BackupRunner: the ledger file of run ' . (int)$history->key . ' could not be written: ' . $e->getMessage());
		}
	}

	/**
	 * Said out loud rather than logged quietly. An artifact that reached the
	 * bucket but was not recorded here is a real backup that cannot be
	 * restored over the agent channel — the node refuses an archive it has
	 * no record of making — and the operator should learn that now rather
	 * than during a restore. The usual cause is a backup run by an
	 * unprivileged user: the ledger is root-owned on purpose.
	 */
	private static function report_unledgered(array $names) {
		error_log('BackupRunner: uploaded but NOT recorded in the integrity ledger ('
			. BackupLedger::dir() . ' is not writable by ' . self::whoami() . '): '
			. implode(', ', $names)
			. ' — these archives cannot be restored over the agent channel.');
	}

	// ---------------------------------------------------------------- objects

	/**
	 * The object-store steps a run takes BEFORE its archive, for a profile
	 * that stores offloaded files (plan['objects']): what backup storage holds, the
	 * archive's exclude list, the store step, and — site profile, after a
	 * recovery-key rotation — the re-seal of older epoch envelopes.
	 *
	 * Returns the run's objects context, or null when this run does not carry
	 * them (a database-only backup; a manager run whose request did not ask).
	 * Anything thrown here fails the run under the existing discard rule;
	 * objects already uploaded stay, content-addressed and correct, and the
	 * next run finds them held.
	 */
	private static function begin_objects(array $plan, $run_label) {
		if (empty($plan['objects'])) {
			return null;
		}
		$as_of   = BackupObjects::as_of();
		$objects = BackupObjects::cloud_objects();
		$picture = BackupObjects::held($plan, self::previous_index_key($plan), $objects, $as_of);
		$held    = $picture['held'];

		// The envelope of each epoch in backup storage: the site profile reads
		// them off its listing, the manager profile reads the ones its request
		// linked. $examined says the run looked, whatever it found.
		$envelopes = array();
		$examined = false;
		if (($plan['objects_source'] ?? 'listing') === 'listing') {
			if (!empty($picture['shelf']['envelopes'])) {
				$envelopes = BackupObjects::envelopes_site($plan, $picture['shelf']);
			}
			$examined = is_array($picture['shelf'] ?? null);
		} elseif (!empty($plan['epoch_envelope_urls'])) {
			$envelopes = BackupObjects::envelopes_from_links($plan, $plan['epoch_envelope_urls']);
			$examined = true;
		}

		// What is held under an epoch this machine's own key does not open is
		// stored again. The key was replaced since (lost, or this is the site
		// restored on another machine), and a copy only a recovery key opens
		// is one the site can neither check nor bring back by itself. It is
		// not counted as held for the store step; until the run has stored it
		// again, the index and held.json go on naming the copy from before.
		$unopened_epochs = BackupObjects::unopened_epochs($envelopes);
		$unopened = BackupObjects::held_under($held, $unopened_epochs);
		$held = array_diff_key($held, $unopened);

		$project_dir = $plan['project_dir'] ?? PathHelper::getSiteRoot();
		$exclude = BackupObjects::write_exclude_file($plan, $objects, $project_dir);

		$epoch = null;
		// Nothing is stored under an epoch whose envelope in backup storage
		// this machine's key does not open, whatever the node's own record of
		// that epoch opens with: a copy made again there would be the same
		// copy, and made again by every run after.
		$lost_epochs = array_values(array_unique(array_merge($picture['lost_epochs'], $unopened_epochs)));
		$epoch_fn = function () use ($plan, &$epoch, $lost_epochs) {
			if ($epoch === null) { $epoch = BackupObjects::epoch($plan, $lost_epochs); }
			return $epoch;
		};
		// What backup storage has no copy of at all goes first; the copies
		// made again take what the budget leaves.
		$store = BackupObjects::store_missing($plan, $epoch_fn, $objects, $held,
			self::OBJECT_STORE_BUDGET_BYTES, self::OBJECT_STORE_BUDGET_SECONDS, $picture['unhashed'], $unopened);
		$store['stored'] = array_map(function ($entry) use ($as_of) { return $entry + array('as_of' => $as_of); }, $store['stored']);

		// The current epoch's envelope belongs on this destination, so every
		// object stored here opens from here alone. A site that switched targets
		// keeps its epoch, and the offload tick may already have stored objects
		// under it on the new target; the listing says which envelopes the
		// destination holds, and a missing one is put there now.
		if (is_array($picture['shelf'] ?? null)) {
			// An epoch minted by this run put its own envelope there already.
			$current = $epoch ?? BackupObjects::read_epoch($plan);
			$minted = $epoch !== null && $epoch['reason'] !== '';
			if ($current && !$minted && empty($picture['shelf']['envelopes'][$current['id']])) {
				BackupObjects::upload_envelope($plan, $current['id'], $current['envelope']);
			}
		}

		// Older epochs sealed to a previous recovery key are re-sealed to the
		// current one, from the envelopes read above.
		$resealed = $envelopes
			? BackupObjects::reseal_epochs($plan, $envelopes)
			: array('resealed' => array(), 'unopenable' => array());
		// What Recovery Readiness reports: the epochs only a retired recovery
		// key opens, as this run found them. Written whenever the run looked.
		if ($examined) {
			try {
				BackupObjects::write_retired_epochs($plan, $resealed['unopenable']);
			} catch (\Throwable $e) {
				error_log('BackupRunner: could not record the retired epochs: ' . $e->getMessage());
			}
		}

		// A manager run whose request carried the object store: from here the
		// manager profile holds local bytes until its backup storage has them.
		if ($plan['profile'] === BackupProfile::MANAGER) {
			BackupObjects::mark_enabled($plan);
		}

		// A proven-missing object this run could not store again (the site
		// has no copy left, or the budget ran out) keeps its entry in the
		// index, at the location backup storage lost: the set still names
		// what it lacks, and the backup storage check keeps saying so. It is
		// not held — held.json never names it, so its local bytes are kept.
		$still_lost = array_diff_key($picture['lost_entries'], $store['stored']);
		// One that changed, and could not be stored again, keeps the copy from
		// before in the index and in held.json, as of the time it was right: a
		// later run goes on trying, and its local bytes are kept.
		$still_outdated = array_diff_key($picture['outdated'], $store['stored']);
		// One under an epoch this machine's key does not open, not stored
		// again yet (the budget ran out, or the site has no copy to read),
		// keeps the copy from before in the index and in held.json: backup
		// storage has it and a recovery key opens it. A later run goes on.
		$still_unopened = array_diff_key($unopened, $store['stored']);
		$listed = array();
		foreach ($objects as $obj) { $listed[(string)$obj['name']] = true; }

		return array(
			'label'     => (string)$run_label,
			'objects'   => $objects,
			'held'      => $held,
			'still_lost' => $still_lost,
			'still_outdated' => $still_outdated,
			'still_unopened' => $still_unopened,
			// Of this run's copies, the ones made again for that reason; and
			// of the site's files, the ones still waiting for it.
			'copied_again'  => count(array_intersect_key($store['stored'], $unopened)),
			'unopened_left' => count(array_intersect_key($still_unopened, $listed)),
			'as_of'     => $as_of,
			'held_file' => $picture['file'],
			'stored'    => $store['stored'],
			'store'     => $store,
			'exclude'   => $exclude,
			'epoch'     => $epoch,
			'resealed'  => $resealed,
			// The site profile reads the names off its listing; the manager
			// profile has no listing, and takes them from the links it was sent.
			'envelopes' => BackupObjects::current_envelope_names($plan, $resealed['resealed'],
				(($plan['objects_source'] ?? 'listing') === 'listing')
					? (array)($picture['shelf']['envelope_names'] ?? array())
					: BackupObjects::envelope_names_from_links((array)($plan['epoch_envelope_urls'] ?? array()))),
			'index'     => null,
		);
	}

	/** Step 6: the index, from the enumeration, what was held and what this run stored. */
	private static function write_index_artifact(array $plan, array &$ctx, $path) {
		$index = BackupObjects::build_index($plan, $ctx['label'], $ctx['objects'],
			$ctx['held'] + $ctx['still_lost'] + $ctx['still_outdated'] + $ctx['still_unopened'], $ctx['stored'],
			$ctx['envelopes'] ?? array(), $ctx['as_of']);
		$ctx['index'] = $index;
		return BackupObjects::write_index($index, $path);
	}

	/**
	 * Steps 8 and 9, after the run is committed: held.json from what was held
	 * plus what this run stored, then the release of every cloud blob's local
	 * bytes that every enabled profile now holds. Returns how many were
	 * released. Never fails a run that is already offsite.
	 */
	private static function finish_objects(array $plan, array $ctx) {
		try {
			BackupObjects::write_held($plan, $ctx['stored'] + $ctx['held'] + $ctx['still_outdated'] + $ctx['still_unopened'],
				array_keys($ctx['held_file']), $ctx['as_of']);
		} catch (\Throwable $e) {
			error_log('BackupRunner: could not record the held set: ' . $e->getMessage());
		}
		try {
			// Listed anew: a file that came home while the run was going is no
			// longer the backup's to release, and one that changed is not held.
			return BackupObjects::release_waiting(BackupObjects::cloud_objects(), BackupProfile::enabled(), $plan['base_dir']);
		} catch (\Throwable $e) {
			error_log('BackupRunner: could not release local copies of offloaded files: ' . $e->getMessage());
			return 0;
		}
	}

	/** What the history row says about the run's offloaded files. */
	private static function objects_note(array $ctx) {
		$total  = count($ctx['objects']);
		if ($total === 0) {
			return '';
		}
		$store  = $ctx['store'];
		$stored = count($ctx['stored']);
		$on_shelf = 0;
		foreach (($ctx['index']['objects'] ?? array()) as $e) { if (!empty($e['stored'])) { $on_shelf++; } }
		$note = ' — ' . $on_shelf . ' of ' . $total . ' offloaded file' . ($total === 1 ? '' : 's') . ' in backup storage';
		if ($stored) { $note .= ', ' . $stored . ' copied this run (' . self::human($store['bytes']) . ')'; }
		if (!empty($store['budget_hit'])) { $note .= ', budget reached'; }
		if (!empty($ctx['unopened_left'])) { $note .= ', ' . $ctx['unopened_left'] . ' still under a key this machine no longer holds'; }
		if (!empty($store['failed'])) { $note .= ', ' . $store['failed'] . ' failed'; }
		if (!empty($store['fetch_failed'])) { $note .= ', ' . $store['fetch_failed'] . ' not in the file store'; }
		return $note;
	}

	/** The task message's clause about offloaded files. */
	private static function objects_message(array $ctx, $released) {
		$msg = '';
		$stored = count($ctx['stored']);
		if ($stored) {
			$msg .= "; copied {$stored} offloaded file" . ($stored === 1 ? '' : 's') . ' (' . self::human($ctx['store']['bytes']) . ') to backup storage';
		}
		if (!empty($ctx['copied_again'])) {
			$msg .= '; ' . $ctx['copied_again'] . ' of them copied again, because this machine\'s own backup key does not open the copy from before';
		}
		if (!empty($ctx['unopened_left'])) {
			$n = (int)$ctx['unopened_left'];
			$msg .= "; {$n} offloaded file" . ($n === 1 ? '' : 's') . ' still in backup storage only under a key this machine no longer holds, '
				. 'to be copied again by the next runs';
		}
		if (!empty($ctx['store']['budget_hit'])) {
			$left = 0;
			foreach (($ctx['index']['objects'] ?? array()) as $e) { if (empty($e['stored'])) { $left++; } }
			// None left when only copies to make again were waiting: said above.
			if ($left) { $msg .= "; {$left} still to copy (budget reached)"; }
		}
		if (!empty($ctx['store']['fetch_failed'])) {
			$msg .= '; ' . $ctx['store']['fetch_failed'] . ' offloaded file' . ($ctx['store']['fetch_failed'] === 1 ? '' : 's')
				. ' could not be read from the file store';
		}
		if ($released) { $msg .= "; released {$released} local cop" . ($released === 1 ? 'y' : 'ies'); }
		if (!empty($ctx['resealed']['resealed'])) { $msg .= '; re-sealed ' . count($ctx['resealed']['resealed']) . ' epoch envelope(s) to the current recovery key'; }
		if (!empty($ctx['resealed']['unopenable'])) {
			$n = count($ctx['resealed']['unopenable']);
			$msg .= "; {$n} epoch envelope" . ($n === 1 ? '' : 's') . ' (' . implode(', ', $ctx['resealed']['unopenable'])
				. ') open' . ($n === 1 ? 's' : '') . ' only with a retired recovery key — keep that key';
		}
		return $msg;
	}

	/**
	 * The bucket key of the newest objects index this profile committed, from
	 * this site's own history — chain runs and standalone fulls alike — or ''
	 * when there is none. Read from history rather than from the local chain
	 * manifest so a machine restored from a backup (backups/ is in no archive)
	 * still finds the hashes its backup storage's objects were recorded with.
	 *
	 * Read back a page at a time until one is found: a database-only backup
	 * carries none, and a site can have made any number of those since.
	 */
	private static function previous_index_key(array $plan) {
		$page = 50;
		for ($from = 0; ; $from += $page) {
			$rows = new MultiBackupHistory(
				array('outcome' => 'success', 'offsite' => true, 'deleted' => false, 'slug' => $plan['slug'],
				      'profile' => $plan['profile']),
				array('bkh_start_time' => 'DESC', 'bkh_backup_history_id' => 'DESC'), $page, $from);
			foreach ($rows as $r) {
				foreach ($r->artifacts() as $a) {
					if (($a['kind'] ?? '') === 'objects' && !empty($a['key'])) {
						return (string)$a['key'];
					}
				}
			}
			if (count($rows) < $page) {
				return '';
			}
		}
	}

	/** The stored objects of every objects index these history rows carry, keyed by shelf location (epoch/name). */
	private static function index_entries_of_rows(array $plan, array $rows) {
		if (empty($plan['objects'])) {
			return array();
		}
		$out = array();
		foreach ($rows as $row) {
			foreach ($row->artifacts() as $a) {
				if (($a['kind'] ?? '') !== 'objects' || empty($a['key'])) { continue; }
				$index = BackupObjects::fetch_index_key($plan, (string)$a['key']);
				if ($index !== null) {
					$out += BackupObjects::index_locations($index);
				}
			}
		}
		return $out;
	}

	/**
	 * Site shelf, third retention family: once chains and standalone fulls
	 * have been pruned, every object their indexes named that no retained
	 * run's index names is deleted. Driven by this site's own records, as its
	 * other retention is. Returns objects deleted.
	 */
	public static function enforce_object_retention(array $plan, array $pruned_indexes) {
		if (empty($plan['prunes_cloud']) || empty($plan['objects'])) {
			return 0;
		}
		// A target owed a delete an earlier pass could not make (object lock,
		// a refusal) is offered again with nothing new (BackupObjects::prune_site).
		foreach (BackupObjects::unpruned_targets($plan) as $tid) {
			$pruned_indexes[$tid] = $pruned_indexes[$tid] ?? array();
		}
		if (!$pruned_indexes) {
			return 0;
		}
		// Per target: what the pruned runs on a target named, against what the
		// retained runs on that same target still name. Objects are stored per
		// target, so another target's runs can neither keep nor free them.
		$deleted = 0;
		$refused = array();
		foreach ($pruned_indexes as $tid => $candidates) {
			try {
				if ((int)$tid === 0) {
					// Storage handed with the run, not a target row: the plan's own.
					$deleted += BackupObjects::prune_site($plan, $candidates, self::retained_index_keys($plan), null, $refused);
					continue;
				}
				$target = new BackupTarget((int)$tid, TRUE);
				// getjoinery's backup storage prunes its own objects.
				if (!$target->key || $target->get('bkt_delete_time') || $target->is_service()) {
					continue;
				}
				$deleted += BackupObjects::prune_site(self::plan_for_target($plan, $target), $candidates,
					self::retained_index_keys($plan, (int)$tid), null, $refused);
			} catch (\Throwable $e) {
				self::could_not('object retention failed on target ' . (int)$tid, $e->getMessage());
			}
		}
		foreach ($refused as $why) { self::could_not('object retention', $why); }
		return $deleted;
	}

	/**
	 * Bucket keys of the retained runs' indexes: the newest index of each
	 * retained chain first, then every standalone full's, then the older chain
	 * runs — so a live object is usually cleared by the first few reads. Every
	 * retained run's, however many: one left out names files nothing else may.
	 */
	private static function retained_index_keys(array $plan, $target_id = null) {
		$first = array(); $rest = array(); $seen_chain = array();
		foreach (BackupHistory::kept_offsite((string)$plan['slug'], (string)$plan['profile']) as $r) {
			if ($target_id !== null && (int)$r['target_id'] !== (int)$target_id) {
				continue;
			}
			if (!$r['index_keys']) { continue; }
			$cid = (string)$r['chain_id'];
			if ($cid === '' || !isset($seen_chain[$cid])) {
				$first = array_merge($first, $r['index_keys']);
				if ($cid !== '') { $seen_chain[$cid] = true; }
			} else {
				$rest = array_merge($rest, $r['index_keys']);
			}
		}
		return array_merge($first, $rest);
	}

	// -------------------------------------------------------------- retention

	/**
	 * Keep the restore points the retention window needs offsite; delete the
	 * objects belonging to anything older (surplus()).
	 *
	 * Driven by history rather than by a bucket listing, so it can only ever
	 * delete objects this site recorded itself as having written. A bucket
	 * listing would also sweep up another site's objects if two sites were ever
	 * pointed at one slug, and "delete everything under this prefix that looks
	 * old" is not a mistake worth risking.
	 *
	 * STANDALONE backups only. Chain rows are excluded here because deleting
	 * them one row at a time — oldest first — would take a chain's full before
	 * its incrementals, leaving restore points that look fine and restore
	 * nothing. Chains are pruned whole by enforce_chain_retention.
	 */
	public static function enforce_cloud_retention(array $plan, ?array &$pruned_indexes = null, $now = null) {
		// getjoinery's backup storage: its records follow what getjoinery
		// holds (enforce_chain_retention() reconciles them, chains and
		// standalone runs alike).
		if (($plan['broker'] ?? null) instanceof ServicesShelfBroker) {
			return 0;
		}
		if (empty($plan['keep_days'])) {
			return 0;
		}
		$now = ($now === null) ? time() : (int)$now;
		// Records only for a plan that does not prune the bucket, as for chains;
		// what may go is BackupSafety's decision, as for chains.
		$targets = array();
		$deletes = !empty($plan['prunes_cloud']);
		list($points, $runs) = self::retention_points($plan, false);
		$surplus = self::surplus($points, $plan['keep_days'], $now);
		if ($deletes) {
			list($other, $chains) = self::retention_points($plan, true);
			$decision = BackupSafety::confirm($points, $surplus, self::listed_before($runs), $now, $other,
				function (string $item) use ($plan, $chains, $runs, &$targets) { return self::is_stored($plan, $runs[$item] ?? $chains[$item], $targets); });
			self::say_unseen($decision);
			self::stamp_surplus($runs, $decision['listed']);
			$surplus = $decision['delete'];
		}
		if (!$surplus) {
			return 0;
		}

		$pruned = 0;
		$until = microtime(true) + self::PRUNE_PASS_SECONDS;
		foreach ($surplus as $item) {
			if (microtime(true) > $until) { break; }
			try {
				$old = self::runs_of($runs[$item])[0];
				if ($deletes && $old->held_until() > $now) {
					// Object lock still holds it: surplus, kept whole, and deleted
					// by the first pass after its date (F8).
					continue;
				}
				$rplan = $deletes ? self::row_plan($plan, $old, $targets) : null;
				// A run kept in getjoinery's backup storage is pruned there (see
				// enforce_chain_retention): only its record goes.
				if ($rplan !== null && $rplan['target'] instanceof BackupTarget && $rplan['target']->is_service()) {
					$rplan = null;
				}
				if ($rplan !== null) {
					// From the target this run went to (see enforce_chain_retention).
					if ($pruned_indexes !== null) {
						$tid = (int)($rplan['target']->key ?? 0);
						$pruned_indexes[$tid] = ($pruned_indexes[$tid] ?? array()) + self::index_entries_of_rows($rplan, array($old));
					}
					self::delete_row_objects($rplan, $old);
				}
				$stamp = gmdate('Y-m-d H:i:s');
				// Soft-deleted so every "what still exists" query stops counting it,
				// and stamped pruned so the history can still show it as cleaned up
				// rather than let it vanish (a manual hide sets only delete_time).
				$old->set('bkh_pruned_time', $stamp);
				$old->set('bkh_delete_time', $stamp);
				$old->save();
				$pruned++;
			} catch (\Throwable $e) {
				// One stubborn object must not stop the sweep, and must not
				// leave a row marked pruned while its objects are still there.
				self::could_not('retention failed for history ' . $item, $e->getMessage());
			}
		}
		return $deletes ? $pruned : 0;
	}

	/**
	 * The plan pointed at the target a run went to, cached per target for one
	 * retention pass. A site plan reaches each run on the target its row names,
	 * and throws when that is gone; any other plan has only the storage it was
	 * handed with the run, and uses that.
	 */
	private static function row_plan(array $plan, BackupHistory $row, array &$cache) {
		if (($plan['destination'] ?? '') !== 'target') {
			return $plan;
		}
		$target = $row->stored_target();
		if (!$target) {
			throw new BackupRunnerException('history ' . $row->key . ' did not go to one of this site\'s targets');
		}
		$tid = (int)$target->key;
		if (!isset($cache[$tid])) {
			$cache[$tid] = self::plan_for_target($plan, $target);
		}
		return $cache[$tid];
	}

	/**
	 * A site's runs in getjoinery's backup storage stay on its list exactly
	 * while getjoinery still holds them. getjoinery prunes by its own rule
	 * (whole chains, the newest verified one kept), so this site deletes
	 * nothing there and ages nothing out by its own window: a chain whose
	 * folder getjoinery no longer lists, or a standalone run none of whose
	 * archives it lists, is marked pruned, a chain only as a whole.
	 *
	 * One small listing per point, not the whole site: the offloaded-file
	 * store (most of the keys on a site with many files) is never listed
	 * here. Each listing names the point below the profile segment and
	 * getjoinery answers it in every space, so a run recorded before a move
	 * still matches. A listing that fails, or that a storage space did not
	 * answer, concludes nothing about its point; a run newer than
	 * RECONCILE_GRACE_SECONDS is left for the next pass.
	 *
	 * @return int runs and chains marked pruned
	 */
	private static function reconcile_service_records(array $plan, $now = null) {
		$now = ($now === null) ? time() : (int)$now;
		$broker = $plan['broker'];
		$bucket = (string)$plan['target']->get('bkt_bucket');
		$segment = '/' . BackupProfile::path_segment(BackupProfile::SITE) . '/';
		$base = $broker->base() . ltrim($segment, '/');
		// A key's name below the profile segment ({chain}/{name}, or a
		// standalone archive's name), '' when it has none.
		$below = function ($key) use ($segment) {
			$key = '/' . ltrim((string)$key, '/');
			$at = strrpos($key, $segment);
			return $at === false ? '' : substr($key, $at + strlen($segment));
		};
		$groups = array();
		foreach (BackupHistory::kept_offsite((string)$plan['slug'], BackupProfile::SITE) as $row) {
			if ((int)$row['target_id'] !== (int)$plan['target']->key) {
				continue;
			}
			$cid = (string)$row['chain_id'];
			$groups[$cid !== '' ? 'chain:' . $cid : 'run:' . (int)$row['id']][] = $row;
		}
		$pruned = 0;
		foreach ($groups as $gid => $group) {
			$newest = 0;
			foreach ($group as $row) {
				$newest = max($newest, (int)strtotime((string)$row['start_time'] . ' UTC'));
			}
			if ($newest > $now - self::RECONCILE_GRACE_SECONDS) {
				continue;
			}
			// What to ask about: a chain's folder, or a standalone run's archives.
			$names = array();
			if (strpos($gid, 'chain:') === 0) {
				$names[] = substr($gid, 6) . '/';
			} else {
				foreach (self::runs_of($group) as $row) {
					foreach ($row->object_keys() as $key) {
						$names[] = $below($key);
					}
				}
			}
			// Nothing to ask about is nothing concluded.
			if (!$names) {
				continue;
			}
			$held = false;
			foreach ($names as $name) {
				// A key that cannot be placed is not proof of absence.
				if ($name === '' || $name === '/') {
					$held = true;
					break;
				}
				try {
					$listed = S3Signer::list($broker, $bucket, $base . $name, 1);
				} catch (\Throwable $e) {
					error_log('BackupRunner: could not ask getjoinery about ' . $name . ': ' . $e->getMessage());
					$held = true;
					break;
				}
				if ($listed || !$broker->listing_complete()) {
					$held = true;
					break;
				}
			}
			if ($held) {
				continue;
			}
			$stamp = gmdate('Y-m-d H:i:s');
			foreach (self::runs_of($group) as $row) {
				$row->set('bkh_pruned_time', $stamp);
				$row->set('bkh_delete_time', $stamp);
				$row->save();
			}
			if (strpos($gid, 'chain:') === 0) {
				PathHelper::deleteTree(self::chain_dir($plan, substr($gid, 6)));
			}
			$pruned++;
		}
		return $pruned;
	}

	/** A run in getjoinery's storage this new is not reconciled yet: its finish may still be landing. */
	const RECONCILE_GRACE_SECONDS = 7200;

	/**
	 * Delete every object a run recorded, from the target in the plan, which is
	 * the run's own. A 404 is success: the object is not there, which is the
	 * state being asked for, and in the run's own bucket that means it is gone.
	 */
	private static function delete_row_objects(array $rplan, BackupHistory $row) {
		$creds  = $rplan['target']->get_credentials();
		$bucket = trim((string)$rplan['target']->get('bkt_bucket'));
		foreach ($row->object_keys() as $key) {
			$resp = S3Signer::delete($creds, $bucket, '/' . ltrim($key, '/'));
			$status = (int)($resp['status'] ?? 0);
			if (($status < 200 || $status >= 300) && $status !== 404) {
				throw new BackupRunnerException('HTTP ' . $status . ' deleting ' . $key);
			}
		}
	}

	/**
	 * Finish what earlier deletes only hid, in this site's own folder on every
	 * target it prunes (HiddenVersionSweep: daily, within a budget). A plan that
	 * does not prune the bucket sweeps nothing: the management node sweeps its
	 * own. Returns the sentence for the run's message, '' when nothing was done.
	 */
	private static function sweep_hidden_versions(array $plan) {
		if (empty($plan['prunes_cloud']) || empty($plan['target']) || !($plan['target'] instanceof BackupTarget)) {
			return '';
		}
		$targets = array((int)$plan['target']->key => $plan['target']);
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT DISTINCT bkh_bkt_backup_target_id FROM bkh_backup_history
			WHERE bkh_slug = ? AND bkh_destination = 'target' AND bkh_bkt_backup_target_id IS NOT NULL");
		$q->execute(array($plan['slug']));
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			if (!isset($targets[(int)$id])) {
				$t = new BackupTarget((int)$id, TRUE);
				if ($t->key) { $targets[(int)$id] = $t; }
			}
		}
		$said = array();
		foreach ($targets as $t) {
			// getjoinery's backup storage sweeps its own buckets.
			if ($t->is_service()) {
				continue;
			}
			try {
				$folder = BackupTarget::normalise_prefix((string)$t->get('bkt_path_prefix')) . '/' . $plan['slug'] . '/';
				$line = HiddenVersionSweep::sentence(HiddenVersionSweep::run($t, $folder), (string)$t->get('bkt_name'));
				if ($line !== '') { $said[] = $line; }
				// The last sweep's, which a run less than a day after it did not
				// repeat. Where object lock is on, a refusal is what is expected.
				$problem = $t->lock_days() > 0 ? '' : HiddenVersionSweep::last_problem($t, $folder);
				if ($problem !== '') { self::could_not('the hidden-version sweep of ' . $t->get('bkt_name'), $problem); }
			} catch (\Throwable $e) {
				self::could_not('the hidden-version sweep of ' . $t->get('bkt_name') . ' failed', $e->getMessage());
			}
		}
		return implode('; ', $said);
	}

	/**
	 * Which restore points are surplus, given the newest-first points and how
	 * many days of history to keep. Pure, and separated from the deleting
	 * because this is the decision that can lose data: it has to be checkable
	 * without a bucket, and "keep at least one, always" has to be true even when
	 * the caller passes nonsense.
	 *
	 * Each point is `['item' => mixed, 'time' => unix start]`, and the surplus
	 * comes back as the items, newest first. A point that started inside the
	 * window is kept, and so is the newest one that started before it: a
	 * restore to the window's first day replays from that one. One marked
	 * `'complete' => false` (files a restore needs are missing) cannot be that
	 * one: it is passed over, and the next takes the place. The window is
	 * days rather than a count because a count is spent by whatever starts
	 * points — every code-tree swap starts a chain, and a count of chains
	 * shrinks to a few days of history once releases come daily.
	 */
	public static function surplus(array $points, $keep_days, $now) {
		$cutoff = (int)$now - max(1, (int)$keep_days) * 86400;
		$surplus = array();
		// The first point started before the window covers its first day, and
		// when that is the newest point it covers the whole window by itself.
		$covered = false;
		foreach ($points as $p) {
			if ((int)$p['time'] >= $cutoff) { continue; }
			if (!$covered) { $covered = $p['complete'] ?? true; continue; }
			$surplus[] = $p['item'];
		}
		return $surplus;
	}

	/**
	 * Prune the local directory by age. Covers the auto_pre_* snapshots restores
	 * leave behind, which is most of what accumulates: nothing else ever deleted
	 * them, and they are the same size as a full backup.
	 *
	 * The local copy is a convenience, not the archive — it lets a restore skip
	 * the download. This window says how long that convenience is worth the disk.
	 *
	 * Chain runs are swept here too, and have to be: they write one directory
	 * down (chain-<id>/files-0003.tar.gz.enc), where a single-level glob never
	 * sees them. The only other code that removes a local chain file is
	 * enforce_chain_retention(), and that returns early unless this machine
	 * prunes the bucket — which a managed node deliberately does not do, since
	 * backup storage belongs to the management node and the credential it is handed
	 * cannot delete. Age those artifacts out only here and a node running
	 * incrementals keeps every archive it has ever made, reporting 'swept 0' on
	 * every run while the disk fills.
	 *
	 * What is NOT swept from a chain directory is the point: manifest.json and
	 * the .snar snapshot are what let the chain be EXTENDED, and both are small.
	 * Without the manifest the next run reads no_chain, without the snapshot it
	 * reads snar_lost, and either way it silently starts a fresh full every
	 * night — expensive, and it looks like nothing is wrong because the backups
	 * still succeed. BackupNaming::list_dir() matches archive suffixes only, so
	 * neither is a candidate; the snapshot is not even in the directory.
	 *
	 * Age is per file, not per chain, so an old chain's early runs go while its
	 * recent runs stay. The emptied directory stays as well: deciding a chain is
	 * finished is enforce_chain_retention()'s job and belongs in one place.
	 *
	 * A window of 0 means never sweep.
	 *
	 * A backup file written after the newest run of its own kind that
	 * finished uploading is kept whatever its age (specs/storage_targets.md
	 * F2): while uploads are failing, it may be the only copy there is. A
	 * failed run records no artifacts, so this goes by time, not by row:
	 * everything older than that upload either went offsite with a run or
	 * belongs to one a newer off-site run of the same kind supersedes.
	 */
	public static function sweep_local(array $plan) {
		// Temporaries of the object store — one object's ciphertext a budget or
		// an interrupt left behind — are not backups and go by their own age,
		// whatever the window says.
		$swept = BackupObjects::sweep_tmp($plan);

		$days = $plan['keep_local'];
		if ($days <= 0) {
			return $swept;
		}
		$cutoff = time() - ($days * 86400);
		$dir = $plan['output_dir'];

		// Backup files, each with the kind of run that would have taken it
		// offsite: a standalone run's archives by their type, and its objects
		// index, which ages out with the project archive it names; then every
		// chain's files.
		$backups = array();
		foreach (BackupNaming::list_dir($dir) as $p) {
			$backups[$p] = array('chained' => false, 'type' => BackupNaming::restore_type(basename($p)));
		}
		foreach (glob($dir . '/*' . BackupNaming::INDEX_SUFFIX) ?: array() as $p) {
			if (is_file($p)) { $backups[$p] = array('chained' => false, 'type' => 'project'); }
		}
		foreach (glob($dir . '/' . BackupChain::DIR_PREFIX . '*', GLOB_ONLYDIR) ?: array() as $chain_d) {
			foreach (BackupNaming::list_dir($chain_d) as $p) { $backups[$p] = array('chained' => true); }
			foreach (glob($chain_d . '/objects-*.json.gz') ?: array() as $p) {
				if (is_file($p)) { $backups[$p] = array('chained' => true); }
			}
		}
		// Pre-restore dumps. NOTHING WRITES THESE ANY MORE — a restore keeps
		// nothing of what it replaces (owner, 2026-08-30; see
		// restore_database.sh stage 2) — but machines that restored before that
		// decision are still carrying them, and each is a full copy of a
		// database. They are not backups and BackupNaming does not know their
		// shape, so they are swept by name until the fleet has aged them out.
		//
		// `auto_pre_*` is the older dashboard-prepended kind;
		// `*-pre-restore.sql.gz[.enc]` is the one the engine briefly wrote.
		$dumps = array();
		foreach (array('/auto_pre_*', '/*-pre-restore.sql.gz', '/*-pre-restore.sql.gz.enc') as $pattern) {
			foreach (glob($dir . $pattern) ?: array() as $p) {
				if (is_file($p)) { $dumps[] = $p; }
			}
		}
		$proven = array();   // kind => time, read once per kind

		$swept += self::sweep_staged_restores($plan, $cutoff) + self::sweep_verify_work($plan);
		$candidates = $backups;
		// A pre-restore dump also carries a backup suffix; it is still not a backup.
		foreach (array_unique($dumps) as $p) { $candidates[$p] = null; }
		foreach ($candidates as $path => $kind) {
			if (!is_file($path) || filemtime($path) >= $cutoff) {
				continue;
			}
			if ($kind !== null) {
				$k = json_encode($kind);
				if (!isset($proven[$k])) { $proven[$k] = self::offsite_until($plan, $kind); }
				if (filemtime($path) > $proven[$k]) {
					continue;
				}
			}
			// An archive and its envelope go together. Deleting the archive and
			// leaving the envelope accumulates files that look like restore
			// points to anyone reading the directory.
			$sidecar = $path . BackupEnvelope::SIDECAR_SUFFIX;
			if (@unlink($path)) {
				$swept++;
				if (is_file($sidecar)) { @unlink($sidecar); }
			} else {
				self::could_not('the local sweep', 'could not delete ' . $path);
			}
		}
		return $swept;
	}

	/**
	 * The time up to which local backup files of one kind are proven offsite:
	 * the upload time of the newest run of that kind that finished off-site,
	 * or PHP_INT_MIN when none ever did. A file is judged by runs of its own
	 * kind — a chain's files by chain runs, a standalone archive by standalone
	 * runs of its type — so a database run uploading never vouches for a
	 * project archive that did not.
	 */
	private static function offsite_until(array $plan, array $kind) {
		// A plan that names no site cannot ask about its own runs, and another
		// site's upload vouches for nothing here.
		if (trim((string)($plan['slug'] ?? '')) === '' || trim((string)($plan['profile'] ?? '')) === '') {
			return PHP_INT_MIN;
		}
		$rows = new MultiBackupHistory(array_merge(
			array('outcome' => 'success', 'offsite' => true, 'deleted' => false, 'slug' => $plan['slug'],
			      'profile' => $plan['profile']), $kind),
			array('bkh_upload_time' => 'DESC'), 1, 0);
		foreach ($rows as $r) {
			$t = strtotime((string)$r->get('bkh_upload_time') . ' UTC');
			if ($t !== false) { return (int)$t; }
		}
		return PHP_INT_MIN;
	}

	/**
	 * Prefix of a staged chain restore's working directory, under the backup
	 * BASE. It is `restore_` plus the chain id, and the agent derives the same
	 * name from its own side (primitives/restore_paths.go,
	 * `chainWorkspacePrefix`) — the two have to agree or a staged chain is
	 * invisible to the restore that needs it.
	 */
	const STAGED_RESTORE_PREFIX = 'restore_';

	/**
	 * Remove staged chain restores nobody came back for.
	 *
	 * `stage_chain` downloads a whole chain — the full, every incremental, the
	 * database dump — and recovers the chain data key beside them, so an
	 * operator can approve a restore against artifacts already verified on the
	 * node. Nothing removed them afterwards, and nothing removed them when the
	 * restore was never approved at all: a staged-and-abandoned chain is the
	 * ordinary outcome of a person looking at an approval screen and deciding
	 * not to. On the node this measured 67MB for a small site.
	 *
	 * SWEPT AS A UNIT, by the directory's own age, rather than by folding its
	 * files into the list above. Two reasons: the workspace holds `chain.key`,
	 * a recovered plaintext data key that `BackupNaming` does not recognise and
	 * would therefore have left behind — which is the worse half of the leak —
	 * and removing files one by one would leave an empty directory that still
	 * reads as a staged restore.
	 *
	 * It lives under the backup BASE, not the profile directory: that is where
	 * stage_chain puts it and where restore_chain.sh looks, so it is resolved
	 * here rather than from the plan's own output_dir, which for a
	 * manager-profile run is a level deeper and would never have matched.
	 */
	private static function sweep_staged_restores(array $plan, $cutoff) {
		// From the PLAN, which already carries it — a manager-profile run's
		// output_dir is a level deeper than the base, so resolving it from
		// there would never match.
		$base = (string)($plan['base_dir'] ?? '');
		if ($base === '') {
			try { $base = self::output_dir(); } catch (\Throwable $e) { return 0; }
		}
		$base = rtrim($base, '/');

		$swept = 0;
		$pattern = $base . '/' . self::STAGED_RESTORE_PREFIX . BackupChain::DIR_PREFIX . '*';
		foreach (glob($pattern, GLOB_ONLYDIR) ?: array() as $work) {
			// The directory's own mtime, which the last download moved. A
			// workspace a restore is still using is minutes old; one past the
			// retention window is one nobody came back for.
			$age = @filemtime($work);
			if ($age === false || $age >= $cutoff) {
				continue;
			}
			foreach (glob($work . '/*') ?: array() as $f) {
				if (is_file($f)) { @unlink($f); }
			}
			if (@rmdir($work)) {
				$swept++;
			} else {
				self::could_not('the local sweep', 'could not delete ' . $work);
			}
		}
		return $swept;
	}

	/**
	 * How old a verify working directory must be before the sweep takes it. A
	 * verify removes its own directory on every exit path, including a fatal;
	 * this is for the one it could not — a kill, a power loss — and a day is
	 * longer than any verify runs.
	 */
	const VERIFY_WORK_MAX_AGE = 86400;

	/**
	 * Remove verify working directories nobody is using.
	 *
	 * A verify (utils/verify_backup.php) stages the whole set a restore of the
	 * run depends on under `verify-<pid>/` in the profile's directory, and
	 * level 3 replays the tree beneath it. It removes all of that itself when it
	 * finishes, however it finishes — but a process that is killed outright runs
	 * no shutdown handler, and a leftover set is gigabytes on a machine that may
	 * already be tight. So the sweep takes any such directory older than a day,
	 * on every run, regardless of the local retention window: these are not
	 * backups and the window does not apply to them.
	 */
	private static function sweep_verify_work(array $plan) {
		$dir = rtrim((string)($plan['output_dir'] ?? ''), '/');
		if ($dir === '') { return 0; }
		$cutoff = time() - self::VERIFY_WORK_MAX_AGE;
		$swept = 0;
		foreach (glob($dir . '/' . BackupVerifier::WORK_PREFIX . '*', GLOB_ONLYDIR) ?: array() as $work) {
			$age = @filemtime($work);
			if ($age === false || $age >= $cutoff) {
				continue;
			}
			BackupVerifier::remove_tree($work);
			if (!is_dir($work)) { $swept++; } else { self::could_not('the local sweep', 'could not delete ' . $work); }
		}
		return $swept;
	}

	// --------------------------------------------------------------- internals

	/**
	 * What $do returns, tried once more on a fresh connection when it throws:
	 * a full disk or a PostgreSQL restart takes the connection with it, and
	 * nothing this process does later works until it has another.
	 */
	private static function with_reconnect(callable $do) {
		try {
			return $do();
		} catch (\Throwable $e) {
			error_log('BackupRunner: a database step failed, reconnecting once: ' . $e->getMessage());
		}
		DbConnector::get_instance()->reconnect();
		return $do();
	}

	/**
	 * Save the outcome of a run that is in backup storage. Never throws: the
	 * backup is there and whoever holds the storage has it on record, so a row
	 * that cannot be saved is said in the run's message (the clause returned,
	 * '' when it was saved) and stays as it was, `running`. Nothing marks it
	 * failed, and a management node takes no verdict from a run its node still
	 * calls running.
	 */
	private static function record_stored(BackupHistory $history): string {
		try {
			self::with_reconnect(function () use ($history) { $history->save(); });
			return '';
		} catch (\Throwable $e) {
			error_log('BackupRunner: run ' . (int)$history->key . ' is in backup storage but could not be recorded: ' . $e->getMessage());
			return '; this backup is in backup storage, but this site could not record it, so its own list does not show it as stored ('
				. self::in_one_line($e->getMessage()) . ')';
		}
	}

	/** An error's own words on one line: a database's run over several, and a management node reads a run's message as one. */
	private static function in_one_line(string $why): string {
		return trim((string)preg_replace('/\s+/', ' ', $why));
	}

	/**
	 * Record a run as failed, over a fresh connection when the one it had is
	 * gone: what ended the run is often what killed that too. A row left
	 * `running` is invisible to SiteBackupNotice until it ages out, which is
	 * the backstop for a process that wrote nothing at all.
	 */
	private static function fail(BackupHistory $history, $message) {
		$history->set('bkh_outcome', 'failed');
		$history->set('bkh_finish_time', gmdate('Y-m-d H:i:s'));
		$history->set('bkh_message', mb_substr((string)$message, 0, 4000));
		try {
			self::with_reconnect(function () use ($history) { $history->save(); });
		} catch (\Throwable $e) {
			error_log('BackupRunner: could not record failure: ' . $e->getMessage());
		}
	}

	/**
	 * Read a setting straight from stg_settings, falling back to the settings
	 * singleton (which also serves file-config values).
	 *
	 * Direct because the singleton memoizes non-blank values for the life of the
	 * process, and the Backups page writes these rows with its own SQL: a caller
	 * that saves a target and then asks what the target is — the page, a CLI
	 * run, a test — must see what it just wrote, not what was true at boot.
	 */
	/** backup_retention_days, as settings.json ships it. */
	const DEFAULT_KEEP_DAYS = 28;

	/** backup_local_retention_days, as settings.json ships it. */
	const DEFAULT_KEEP_LOCAL_DAYS = 7;

	/** backup_full_interval_days, as settings.json ships it. */
	const DEFAULT_FULL_INTERVAL_DAYS = 7;

	/**
	 * Days of backups kept offsite. A blank setting is the shipped default,
	 * never a one-day window: code can land before its settings are seeded, and
	 * a run in that gap must not prune a month of history down to a day. So is
	 * one that is not a number, which no page saves.
	 */
	public static function keep_days() {
		return max(1, LibraryFunctions::whole_number(self::setting('backup_retention_days'), self::DEFAULT_KEEP_DAYS));
	}

	/**
	 * Days a file a run leaves on this server is kept. 0 never sweeps, and is a
	 * choice someone typed: a blank is the shipped default, or the snapshots a
	 * restore leaves, each the size of a full backup, would pile up unasked.
	 */
	public static function keep_local_days() {
		return LibraryFunctions::whole_number(self::setting('backup_local_retention_days'), self::DEFAULT_KEEP_LOCAL_DAYS);
	}

	/**
	 * Days a chain runs before a fresh full. 0 is a choice someone typed: age
	 * alone never starts one. A blank is the shipped default, and so is one
	 * that is not a number, or a chain nobody meant to keep would never end by
	 * age.
	 */
	public static function full_interval_days() {
		return LibraryFunctions::whole_number(self::setting('backup_full_interval_days'), self::DEFAULT_FULL_INTERVAL_DAYS);
	}

	/**
	 * Days between scheduled verifications of the newest backup. 0 never
	 * verifies, and is a choice someone typed; a blank or one that is not a
	 * number is the shipped default.
	 */
	public static function verify_every_days() {
		return LibraryFunctions::whole_number(self::setting('backup_verify_every_days'), BackupSafety::DEFAULT_VERIFY_EVERY_DAYS);
	}

	private static function setting($name) {
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$q = $db->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
			$q->execute(array($name));
			$v = $q->fetchColumn();
			if ($v !== false) {
				return (string)$v;
			}
		} catch (\Throwable $e) {
			error_log('BackupRunner: setting read failed for ' . $name . ': ' . $e->getMessage());
		}
		return (string)Globalvars::get_instance()->get_setting($name, true, true);
	}

	/** Create a directory, or say who could not. */
	private static function ensure_dir($dir) {
		if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
			throw new BackupRunnerException("The directory {$dir} does not exist and could not be created.");
		}
		if (!is_writable($dir)) {
			throw new BackupRunnerException("The directory {$dir} is not writable by " . self::whoami() . '.');
		}
	}

	/** Parse KEY=value lines from an engine's machine-readable output. */
	private static function parse_kv($output) {
		$out = array();
		foreach (explode("\n", (string)$output) as $line) {
			if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $m)) {
				$out[$m[1]] = $m[2];
			}
		}
		return $out;
	}

	private static function write_private($path, $contents) {
		$old = umask(0077);
		$ok = @file_put_contents($path, $contents);
		umask($old);
		if ($ok === false) {
			throw new BackupRunnerException('Could not write the run key to ' . $path . '.');
		}
		@chmod($path, 0600);
	}

	/** Destroy the plaintext key. Best effort, but always attempted. */
	private static function shred($path) {
		if (!is_file($path)) { return; }
		if (function_exists('exec')) {
			@exec('shred -u ' . escapeshellarg($path) . ' 2>/dev/null');
		}
		if (is_file($path)) { @unlink($path); }
	}

	private static function database_name() {
		$name = trim((string)self::setting('dbname'));
		if ($name === '') {
			throw new BackupRunnerException('The database name is not configured.');
		}
		return $name;
	}

	private static function whoami() {
		if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
			$u = posix_getpwuid(posix_geteuid());
			return $u['name'] ?? 'this user';
		}
		return 'this user';
	}

	/** The end of engine output — where the reason for a failure actually is. */
	private static function tail($output, $lines = 12) {
		$parts = array_slice(explode("\n", trim((string)$output)), -$lines);
		return trim(implode(' | ', $parts));
	}

	/**
	 * A byte count as backup pages state it. Decimal units — a GB is 10^9
	 * bytes — because that is how backup storage measures and bills what it
	 * holds, so a size read here matches the provider's own console. Every
	 * page that shows a backup's size formats it here.
	 */
	public static function human($bytes) {
		$units = array('B', 'KB', 'MB', 'GB', 'TB');
		$i = 0;
		$bytes = (float)$bytes;
		while ($bytes >= 1000 && $i < count($units) - 1) { $bytes /= 1000; $i++; }
		return round($bytes, $i ? 1 : 0) . ' ' . $units[$i];
	}
}
