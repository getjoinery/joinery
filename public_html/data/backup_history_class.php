<?php
/**
 * BackupHistory — one row per backup run this site made.
 *
 * This is the primary answer to "what backups exist and did they work". Reading
 * it beats listing the bucket: listing needs working credentials and a reachable
 * provider, tells you nothing about runs that FAILED (the ones worth knowing
 * about), and cannot distinguish an archive that uploaded from one that was
 * written locally and never left. Bucket listing stays the reconciliation and
 * disaster-recovery path — the source of truth about the bucket — but it is not
 * the source of truth about this site's backups.
 *
 * A run is recorded even when it fails, and especially then: a site whose
 * backups have been failing for a month looks identical to a healthy one if only
 * successes are written down.
 *
 * @version 1.15 - kept_offsite() reads each run's type: retention lets a whole-site backup go only for another
 * @version 1.14 - kept_offsite(): every run of one profile still in backup storage, as plain columns, for retention
 * @version 1.13 - the update time is stamped on every save (stamp_on_save)
 * @version 1.11 - held_until(): when object lock lets this run's objects be deleted (F8)
 * @version 1.10 - bkh_remote_space_id: the management node's storage space a brokered run went to
 *                 (specs/storage_targets.md WP5)
 * @version 1.9 - bkh_surplus_time: when retention first found this run surplus; it is deleted only once a pass
 *                CONFIRM_HOURS later still finds it so (specs/storage_targets.md F3)
 * @version 1.8 - bkh_destination (local | target | service, never null) and bkh_remote_run_id; stored_target()
 *                is the target a run's objects are in, for every reader (specs/storage_targets.md WP3)
 * @version 1.7 - a stale comment about a shared 'bkt' prefix is gone (BookingType is bty)
 * @version 1.6 - the 'verify_attempted' collection filter selects runs whose newest verify proved
 *                nothing either way (a skip or a refusal stamps the message only)
 * @version 1.5 - bkh_verify_time / _level / _outcome / _message: when this run was last proven
 *                restorable, at what level (2 opened and read, 3 rehearsed), and how it went.
 *                Stamped by the node on the run it verified; the 'verified' collection filter
 *                selects rows that have or have not been proven
 * @version 1.4 - bkh_pruned_time distinguishes a backup retention has cleaned up from one an admin
 *                hid, and the 'include_pruned' collection filter shows present and cleaned-up runs
 *                together while still excluding hidden ones
 * @version 1.3 - manager_coverage() and the 'finished_since' collection filter: the run
 *                proving a management node currently backs this site up, so the setup step
 *                and dashboards can read fleet custody from local history instead of
 *                calling the site un-backed-up
 * @version 1.2 - bkh_profile and bkh_recovery_fpr: a site can be backed up by more than one
 *                party, and every query that decides what to extend or delete has to be
 *                asking about one party's runs
 * @version 1.1 - 'chained' collection filter, so retention can address chain runs and
 *                standalone backups as separate families
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));

class BackupHistoryException extends SystemBaseException {}

class BackupHistory extends SystemBase {
	public static $prefix = 'bkh';
	public static $tablename = 'bkh_backup_history';
	public static $access_class = 'config';
	public static $pkey_column = 'bkh_backup_history_id';

	public static $json_vars = array('bkh_artifacts');

	public static $field_specifications = array(
		'bkh_backup_history_id'            => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),

		// project | database — what was backed up.
		'bkh_type'          => array('type'=>'varchar(20)', 'is_nullable'=>false, 'required'=>true,
		                             'allowed_values'=>array('project', 'database')),

		// running | success | failed. A row is inserted as 'running' before the
		// engine starts, so a run killed mid-flight (OOM, reboot, deploy) leaves
		// evidence instead of vanishing.
		'bkh_outcome'       => array('type'=>'varchar(20)', 'is_nullable'=>false, 'default'=>'running',
		                             'allowed_values'=>array('running', 'success', 'failed')),

		'bkh_start_time'    => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'bkh_finish_time'   => array('type'=>'timestamp(6)'),

		// Which target it went to, and the slug it was filed under. Kept as
		// values rather than only a foreign key: a target can be deleted and
		// reconfigured, and the history still has to say where a backup went.
		'bkh_bkt_backup_target_id' => array('type'=>'int8',
		                             'foreign_key'=>array('table'=>'bkt_backup_targets', 'column'=>'bkt_backup_target_id',
		                                                  'on_delete'=>'SET NULL')),
		'bkh_target_name'   => array('type'=>'varchar(100)'),

		// Where this run went, never null (specs/storage_targets.md §3):
		//   local    kept on this machine only; there is nothing to point at
		//   target   this site's own target, used directly: bkh_bkt_backup_target_id
		//   service  a management node's storage (a Managed run, or a customer of
		//            backup storage): bkh_remote_run_id is the management node's run
		//            id once the broker records one, bkh_remote_space_id the storage
		//            space the broker took it in, bkh_target_name says which
		// Every reader of a run's objects (retention, verify, Bring files back,
		// restore) uses the target recorded here, never "the current one".
		'bkh_destination'   => array('type'=>'varchar(20)', 'is_nullable'=>false, 'default'=>'local',
		                             'allowed_values'=>array('local', 'target', 'service')),
		'bkh_remote_run_id' => array('type'=>'int8'),
		// The management node's storage space: a chain stays in one, and a run
		// the broker takes in another starts a new chain.
		'bkh_remote_space_id' => array('type'=>'int8'),
		'bkh_slug'          => array('type'=>'varchar(255)'),

		// Every object this run put in backup storage: [{name, key, bytes,
		// sha256, kind, ...}]. A standalone run's kinds are archive, envelope
		// and objects (its offloaded-files index); a chain run's are the
		// chain's own (data, code, db, meta, objects) and manifest.
		'bkh_artifacts'     => array('type'=>'jsonb'),
		'bkh_bytes'         => array('type'=>'int8', 'default'=>0),

		// Set once the objects are confirmed in the bucket. A successful run with
		// no upload time is a local-only backup, which is a real and different
		// state from "backed up offsite".
		'bkh_upload_time'   => array('type'=>'timestamp(6)'),

		// Set when retention removed this backup's objects (cloud, and the local
		// copy with them). The row is still soft-deleted like any pruned run, so
		// every "what still exists" query is unchanged; this column is only what
		// lets the history tell a backup that is still present from one that has
		// been cleaned up, instead of the two looking identical once gone. NULL on
		// a manually hidden row, which is why a hide and a prune read differently.
		'bkh_pruned_time'   => array('type'=>'timestamp(6)'),

		// Chain this run belongs to (Phase 3). Null means a standalone full
		// backup, which is every run until chains land.
		'bkh_chain_id'      => array('type'=>'varchar(64)'),
		'bkh_chain_seq'     => array('type'=>'int4'),

		'bkh_encrypted'     => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'bkh_message'       => array('type'=>'text'),

		// Whose backup this was: 'site' (this site's own) or 'manager' (a management
		// node's copy of it). Load-bearing rather than descriptive — chain
		// extension, chain retention and cloud retention all ask history what
		// exists, and a query that spanned both profiles would extend one party's
		// chain with another party's run, or count somebody else's copies towards
		// this party's retention.
		'bkh_profile'       => array('type'=>'varchar(20)', 'default'=>'site',
		                             'allowed_values'=>array('site', 'manager')),

		// Fingerprint of the recovery key this run sealed to. Recorded per run
		// rather than inferred from settings, because settings say what would
		// happen today and a restore needs to know what happened then — which
		// private key opens THIS backup.
		'bkh_recovery_fpr'  => array('type'=>'varchar(64)'),

		// When this run was last proven restorable, and how. The node stamps
		// these on the row of the run it verified, whichever profile took the
		// run; the site's Backups page reads them directly and the management
		// node learns them from the job result and the status report. Level is
		// 2 (opened and read) or 3 (rehearsed); outcome is pass or fail, and a
		// verify that was skipped stamps nothing.
		'bkh_verify_time'    => array('type'=>'timestamp(6)'),
		'bkh_verify_level'   => array('type'=>'int4'),
		'bkh_verify_outcome' => array('type'=>'varchar(20)',
		                              'allowed_values'=>array('pass', 'fail')),
		'bkh_verify_message' => array('type'=>'text'),

		// When retention first found this run surplus, and every pass since
		// has agreed. A run is deleted only once this is BackupSafety::
		// CONFIRM_HOURS old; a pass that keeps it clears it.
		'bkh_surplus_time'   => array('type'=>'timestamp(6)'),

		'bkh_create_time'   => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'bkh_update_time'   => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'bkh_delete_time'   => array('type'=>'timestamp(6)'),
	);

	// What happens to these rows when a referenced parent is deleted — docs/deletion_system.md
	//
	// Deleting a target must NOT erase the record of backups sent to it: those
	// objects still exist in a bucket somebody has to account for, and the
	// target name is denormalised onto the row precisely so the history still
	// reads correctly once the target is gone. Hence 'null', not 'cascade'.
	protected static $foreign_key_actions = array(
		'bkh_bkt_backup_target_id' => array('action' => 'null'),
	);

	function prepare() {
		if (!in_array($this->get('bkh_type'), array('project', 'database'), true)) {
			throw new BackupHistoryException('A backup history row needs a type of project or database.');
		}
		// A row with no profile is a site-profile row. Defaulting here as well as
		// in the column keeps rows written by an older code path readable by the
		// queries that now filter on it.
		if (trim((string)$this->get('bkh_profile')) === '') {
			$this->set('bkh_profile', BackupProfile::SITE);
		}
	}

	/**
	 * The target this run's objects are in, when it went to one of this site's
	 * own targets: that row, switched on or off. Null for a run kept locally or
	 * sent to a management node. Throws when the target it went to has been
	 * deleted, which a target holding runs refuses (BackupTarget::delete_refusal()).
	 */
	/**
	 * When the objects of this run can be deleted from the target it went to,
	 * or 0 when nothing holds them (BackupTarget::held_until()): from the last
	 * moment the run wrote anything.
	 */
	public function held_until(): int {
		$target = $this->stored_target();
		if (!$target) {
			return 0;
		}
		$written = 0;
		foreach (array('bkh_start_time', 'bkh_finish_time', 'bkh_upload_time') as $col) {
			$t = trim((string)$this->get($col));
			if ($t !== '') {
				$written = max($written, (int)strtotime($t . ' UTC'));
			}
		}
		return $target->held_until($written);
	}

	public function stored_target(): ?BackupTarget {
		if ((string)$this->get('bkh_destination') !== 'target') {
			return null;
		}
		$id = (int)$this->get('bkh_bkt_backup_target_id');
		$target = $id ? new BackupTarget($id, TRUE) : null;
		if (!$target || !$target->key || $target->get('bkt_delete_time')) {
			throw new BackupHistoryException('This backup went to "' . $this->get('bkh_target_name')
				. '", a backup target that has since been deleted, so its objects cannot be reached from here.');
		}
		return $target;
	}

	/** Whose backup this was. Rows predating profiles are the site's own. */
	public function profile() {
		$p = trim((string)$this->get('bkh_profile'));
		return ($p === '') ? BackupProfile::SITE : $p;
	}

	/** Artifacts as an array, whatever shape the column came back in. */
	public function artifacts() {
		$a = $this->get('bkh_artifacts');
		if (is_string($a)) {
			$a = json_decode($a, true);
		}
		return is_array($a) ? $a : array();
	}

	/** Record the objects this run produced and their total size. */
	public function set_artifacts(array $artifacts) {
		$bytes = 0;
		foreach ($artifacts as $a) {
			$bytes += (int)($a['bytes'] ?? 0);
		}
		$this->set('bkh_artifacts', $artifacts);
		$this->set('bkh_bytes', $bytes);
		return $this;
	}

	/** Did this run reach the bucket? */
	public function is_offsite() {
		return $this->get('bkh_outcome') === 'success' && !empty($this->get('bkh_upload_time'));
	}

	/**
	 * Days after which a management node's newest proven run stops counting as
	 * live coverage — long enough to ride out a weekend outage on the management
	 * node, short enough that abandoned coverage does not read as protection.
	 */
	const MANAGER_COVERAGE_DAYS = 7;

	/**
	 * The run proving another party currently backs this site up: the newest
	 * manager-profile row that reached its bucket within MANAGER_COVERAGE_DAYS.
	 * Null means no live coverage — whatever a management node once did, this
	 * site cannot currently point to a recent archive it did not make itself.
	 *
	 * @return BackupHistory|null
	 */
	public static function manager_coverage() {
		$since = LibraryFunctions::time_shift(
			gmdate('Y-m-d H:i:s'), '-' . self::MANAGER_COVERAGE_DAYS . ' days', 'Y-m-d H:i:s');
		$rows = new MultiBackupHistory(
			array(
				'deleted' => false,
				'profile' => BackupProfile::MANAGER,
				'outcome' => 'success',
				'offsite' => true,
				'finished_since' => $since,
			),
			array('bkh_finish_time' => 'DESC'), 1, 0);
		foreach ($rows as $row) {
			return $row;
		}
		return null;
	}

	/**
	 * Every run of one profile that is still in backup storage, newest first,
	 * as plain columns: id, type, chain_id, target_id, start_time,
	 * verify_outcome, surplus_time, and index_keys (the bucket keys of its
	 * offloaded-files indexes). All of them, and in one read: retention that sees only the
	 * newest rows deletes nothing older, and an index it does not see names
	 * files it would let go. Columns, not models: a site that backs up hourly
	 * keeps tens of thousands. The runs are the ones the collection's outcome
	 * 'success', offsite and deleted FALSE options select.
	 *
	 * @param bool|null $chained only chain runs, only standalone ones, or both
	 */
	public static function kept_offsite(string $slug, string $profile, ?bool $chained = null): array {
		$sql = "SELECT bkh_backup_history_id AS id, bkh_type AS type, bkh_chain_id AS chain_id, bkh_bkt_backup_target_id AS target_id,
				bkh_start_time AS start_time, bkh_verify_outcome AS verify_outcome, bkh_surplus_time AS surplus_time,
				jsonb_path_query_array(bkh_artifacts, 'strict $.** ? (@.kind == \"objects\").key', '{}', true) AS index_keys
			FROM bkh_backup_history
			WHERE bkh_outcome = 'success' AND bkh_upload_time IS NOT NULL AND bkh_delete_time IS NULL AND bkh_slug = ?";
		$sql .= BackupProfile::normalize($profile) === BackupProfile::SITE
			? " AND (bkh_profile = ? OR bkh_profile IS NULL)" : " AND bkh_profile = ?";
		if ($chained !== null) {
			$sql .= $chained ? " AND bkh_chain_id IS NOT NULL" : " AND bkh_chain_id IS NULL";
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare($sql . " ORDER BY bkh_start_time DESC, bkh_backup_history_id DESC");
		$q->execute(array($slug, BackupProfile::normalize($profile)));
		$rows = array();
		while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
			$keys = json_decode((string)$r['index_keys'], true);
			$r['index_keys'] = is_array($keys) ? array_values(array_filter($keys, function ($k) { return is_string($k) && $k !== ''; })) : array();
			$rows[] = $r;
		}
		return $rows;
	}

	/**
	 * The object keys this run owns, for retention to delete. Envelopes are
	 * included deliberately: deleting an archive and leaving its envelope behind
	 * accumulates orphans that look like restore points in a bucket listing.
	 */
	public function object_keys() {
		$keys = array();
		foreach ($this->artifacts() as $a) {
			if (!empty($a['key'])) {
				$keys[] = (string)$a['key'];
			}
		}
		return $keys;
	}
}

class MultiBackupHistory extends SystemMultiBase {
	protected static $model_class = 'BackupHistory';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['type'])) {
			$filters['bkh_type'] = [$this->options['type'], PDO::PARAM_STR];
		}

		if (isset($this->options['outcome'])) {
			$filters['bkh_outcome'] = [$this->options['outcome'], PDO::PARAM_STR];
		}

		if (isset($this->options['target_id'])) {
			$filters['bkh_bkt_backup_target_id'] = [$this->options['target_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['slug'])) {
			$filters['bkh_slug'] = [$this->options['slug'], PDO::PARAM_STR];
		}

		// Whose runs. Every caller that decides what to extend or what to delete
		// must pass this — the alternative is one party's retention counting the
		// other's copies, or a chain extended with a run sealed to a different
		// key. Rows written before the column existed are the site's own, so the
		// site filter has to accept a null as well as the literal.
		if (isset($this->options['profile'])) {
			$profile = BackupProfile::normalize($this->options['profile']);
			if ($profile === BackupProfile::SITE) {
				$filters['(bkh_profile'] = "= 'site' OR bkh_profile IS NULL)";
			} else {
				$filters['bkh_profile'] = [$profile, PDO::PARAM_STR];
			}
		}

		if (isset($this->options['chain_id'])) {
			$filters['bkh_chain_id'] = [$this->options['chain_id'], PDO::PARAM_STR];
		}

		// Chain runs vs standalone backups. Retention passes MUST separate the
		// two: chains are only ever deleted whole, so a pass that counted and
		// deleted individual rows would take a chain's full before its
		// incrementals.
		if (isset($this->options['chained'])) {
			$filters['bkh_chain_id'] = $this->options['chained'] ? "IS NOT NULL" : "IS NULL";
		}

		// Runs that actually reached the bucket — what retention counts, and what
		// "am I backed up?" means.
		if (isset($this->options['offsite'])) {
			$filters['bkh_upload_time'] = $this->options['offsite'] ? "IS NOT NULL" : "IS NULL";
		}

		// Runs that have (or have not) been proven restorable, at any level and
		// with any outcome. The outcome itself is a column filter.
		if (isset($this->options['verified'])) {
			$filters['bkh_verify_time'] = $this->options['verified'] ? "IS NOT NULL" : "IS NULL";
		}

		// Runs whose newest verify proved nothing either way — skipped, or
		// refused before it read anything. Such a verify stamps the message
		// only, in BackupVerifier::note_history's words, and the last real
		// outcome stands beside it.
		if (!empty($this->options['verify_attempted'])) {
			$filters['bkh_verify_message'] = "LIKE 'Could not %'";
		}

		// A display view that keeps cleaned-up runs visible. Retention soft-deletes
		// a pruned run AND stamps bkh_pruned_time; a manual hide only soft-deletes.
		// So "present OR cleaned up, but not hidden" is delete_time IS NULL (still
		// present) OR pruned_time IS NOT NULL (cleaned up by retention). Do not pass
		// the 'deleted' option alongside this — this condition IS the delete filter.
		if (!empty($this->options['include_pruned'])) {
			$filters['(bkh_delete_time'] = "IS NULL OR bkh_pruned_time IS NOT NULL)";
		}

		// Runs finished on or after a UTC moment — how "is coverage live?" is
		// asked. Validated because it lands in the SQL as a literal condition.
		if (isset($this->options['finished_since'])) {
			$since = (string)$this->options['finished_since'];
			if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since)) {
				throw new BackupHistoryException('finished_since must be a UTC timestamp (Y-m-d H:i:s).');
			}
			$filters['bkh_finish_time'] = SqlCondition::bind('>= ?', $since);
		}


		return $this->_get_resultsv2('bkh_backup_history', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
