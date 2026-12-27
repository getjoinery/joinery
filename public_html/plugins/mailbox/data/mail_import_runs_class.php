<?php
/**
 * MailImportRun - one attempt at bringing an existing mail archive into a mailbox.
 *
 * The counterpart to an IMAP feed: a feed pulls from a live account forever, a run
 * reads a dead archive once. The user picks a source file, says which mailbox it
 * goes into and which addresses were theirs, chooses what to bring, and the run
 * grinds through it in batches.
 *
 * The state machine is the whole contract, and nothing advances except through the
 * RunMailImports task:
 *
 *   queued -> scanning -> scanned -> importing -> done
 *
 * `scanned` is a genuine stop: the scan has written one mie_ entry per message it
 * found but no mail at all, and the run waits there until the user confirms what
 * they want. `failed` is reachable from any state and carries its reason in
 * mir_error; `undone` follows a reversal and keeps its entries, so the report of
 * what happened survives the undo.
 *
 * Counters are a copy of what the entries say (recount()): each entry's own
 * state is written as it is decided, and after every batch the run's counters
 * are recounted from those states, so mir_processed against mir_total_entries is
 * a live progress bar that a batch dying part way cannot leave short. Every
 * processed entry is in exactly one of stored, dedup, failed or skipped; an
 * entry still pending once the run is done is the one a human must look at.
 *
 * See specs/mail_archive_import.md.
 *
 * @version 1.5 - lockForChoice() and endBeforeChoice(): a run is chosen from or ended, never both
 * @version 1.4 - workDir(): a run unpacks into the site's own private folder
 * @version 1.3 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.2 - recount() replaces addCounts(): counters are recounted from the entries' states,
 *   so a batch that died after storing messages no longer leaves them uncounted (B68)
 * @version 1.1
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class MailImportRunException extends SystemBaseException {}

class MailImportRun extends SystemBase {
	public static $prefix = 'mir';
	public static $tablename = 'mir_mail_import_runs';
	public static $access_class = 'personal';
	public static $pkey_column = 'mir_mail_import_run_id';

	// Retention: runs age by when they FINISHED, and what is reclaimed is the
	// archive each one holds — so the rule is anchored here, not in Drive, which
	// is only where the bytes live. 0 in the setting means never reclaim.
	public static $retention_policy = array(
		'label'          => 'Mail import archives',
		'purge_method'   => 'purgeExpiredArchives',
		'window_setting' => 'mailbox_import_archive_retention_days',
	);

	const STATE_QUEUED    = 'queued';
	const STATE_SCANNING  = 'scanning';
	const STATE_SCANNED   = 'scanned';
	const STATE_IMPORTING = 'importing';
	const STATE_DONE      = 'done';
	const STATE_FAILED    = 'failed';
	const STATE_UNDONE    = 'undone';

	/** The states the task is allowed to pick up and push forward. */
	const ACTIVE_STATES = array(self::STATE_QUEUED, self::STATE_SCANNING, self::STATE_IMPORTING);

	/**
	 * The states that mean a run is genuinely UNDERWAY, which is what the
	 * concurrency cap counts. A queued run is not consuming anything — counting it
	 * would mean that once more runs are waiting than the cap allows, none of them
	 * could ever start.
	 */
	const IN_FLIGHT_STATES = array(self::STATE_SCANNING, self::STATE_IMPORTING);

	protected static $foreign_key_actions = array(
		// Deleting the mailbox takes its imported mail with it, so the runs that
		// brought that mail in go too — there is nothing left for them to report on.
		// permanent_delete, not cascade: import runs own child entry rows — a flat
		// cascade strands them.
		'mir_iea_inbound_email_alias_id' => array('action' => 'permanent_delete'),
		// The person leaving does not erase what was imported into a mailbox other
		// people may still hold. Same treatment a deleted user's files get.
		'mir_usr_user_id'                => array('action' => 'set_value', 'value' => User::USER_DELETED),
		// NOT cascade (the default): tidying away the source archive must not delete
		// the record of the import that read it. The file is disposable once the run
		// is done; the report is not.
		'mir_fil_file_id'                => array('action' => 'null'),
	);

	public static $field_specifications = array(
		'mir_mail_import_run_id'         => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		// The mailbox the mail is filed into. Independent of the address recorded on
		// each message (iem_recipient), which stays the honest delivery address.
		'mir_iea_inbound_email_alias_id' => array('type'=>'int8', 'is_nullable'=>false, 'index'=>true),
		'mir_usr_user_id'                => array('type'=>'int8', 'is_nullable'=>false, 'index'=>true),
		// The archive. A Drive-picked file belongs to the user and is never touched;
		// an uploaded one is the importer's to clean up when the run is dismissed.
		// Nullable so a finished run survives its source being tidied away.
		'mir_fil_file_id'                => array('type'=>'int8'),
		'mir_source_name'                => array('type'=>'varchar(500)'),
		// The reader key that claimed the file — mbox, eml_dir, eml, zip, tar.
		'mir_format'                     => array('type'=>'varchar(40)'),
		'mir_state'                      => array('type'=>'varchar(20)', 'is_nullable'=>false, 'default'=>'queued', 'index'=>true),
		// Newline-separated, as the user declared them. Drives sent-vs-received and
		// which address each message is recorded as having been delivered to.
		'mir_own_addresses'              => array('type'=>'text'),
		// {"folders": [...], "include_spam": bool, "include_trash": bool} — what the
		// user ticked on the scanned screen.
		'mir_selection'                  => array('type'=>'jsonb'),
		// Where the scan got to. The shape belongs to the reader that wrote it — a
		// byte offset for an mbox, a member index for a container — and nothing
		// outside the reader interprets it. This is what lets a 50GB archive be
		// walked across as many task passes as it takes.
		'mir_scan_state'                 => array('type'=>'jsonb'),
		'mir_total_entries'              => array('type'=>'int4', 'default'=>0, 'is_nullable'=>false),
		'mir_processed'                  => array('type'=>'int4', 'default'=>0, 'is_nullable'=>false),
		'mir_stored'                     => array('type'=>'int4', 'default'=>0, 'is_nullable'=>false),
		'mir_dedup'                      => array('type'=>'int4', 'default'=>0, 'is_nullable'=>false),
		'mir_failed'                     => array('type'=>'int4', 'default'=>0, 'is_nullable'=>false),
		'mir_skipped'                    => array('type'=>'int4', 'default'=>0, 'is_nullable'=>false),
		'mir_bytes_total'                => array('type'=>'int8'),
		'mir_error'                      => array('type'=>'text'),
		// Working area for a format that cannot be read in place (gzipped tar is
		// sequential-access only). Held for the life of the run, removed on finish.
		'mir_work_dir'                   => array('type'=>'varchar(500)'),
		// Claim stamp — the atomic conditional UPDATE the task uses to make sure two
		// cron passes never work the same run.
		'mir_claim_time'                 => array('type'=>'timestamp(6)'),
		'mir_create_time'                => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'mir_start_time'                 => array('type'=>'timestamp(6)'),
		'mir_finish_time'                => array('type'=>'timestamp(6)'),
		'mir_update_time'                => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'mir_delete_time'                => array('type'=>'timestamp(6)'),
	);


	/** The declared addresses, lowercased and de-duplicated. */
	function ownAddresses(): array {
		return self::parseAddressList((string)$this->get('mir_own_addresses'));
	}

	/**
	 * Split a user-typed address list into clean lowercase addresses. Accepts the
	 * newline-separated form the field stores plus commas and semicolons, because
	 * people paste from wherever they had the list.
	 */
	static function parseAddressList(string $raw): array {
		$parts = preg_split('/[\s,;]+/', $raw) ?: array();
		$out = array();
		foreach ($parts as $p) {
			$p = strtolower(trim($p, " \t\n\r\0\x0B<>\"'"));
			if ($p !== '' && strpos($p, '@') !== false) {
				$out[$p] = true;
			}
		}
		return array_keys($out);
	}

	/** The user's selection, as an array (never null). */
	function selection(): array {
		return self::decodeJson($this->get('mir_selection'));
	}

	/** Where the scan got to, as the reader left it (never null). */
	function scanState(): array {
		return self::decodeJson($this->get('mir_scan_state'));
	}

	/** A jsonb column read back as an array, whether the driver decoded it or not. */
	private static function decodeJson($value): array {
		if (is_array($value)) {
			return $value;
		}
		$decoded = json_decode((string)$value, true);
		return is_array($decoded) ? $decoded : array();
	}

	/**
	 * Move the run to a new state, stamping the matching timestamp.
	 *
	 * A TARGETED update, not a full model save. The counters on this row are
	 * recounted from the entries after every batch (recount()), so a save() would write back
	 * whatever this in-memory copy was holding when it was loaded and silently
	 * undo a batch's worth of progress. Writing only the columns a state change
	 * owns makes that impossible rather than merely unlikely.
	 */
	function moveTo(string $state, ?string $error = null): void {
		$columns = array('mir_state' => $state, 'mir_update_time' => gmdate('Y-m-d H:i:s'));

		if ($state === self::STATE_SCANNING && !$this->get('mir_start_time')) {
			$columns['mir_start_time'] = gmdate('Y-m-d H:i:s');
		}
		if (in_array($state, array(self::STATE_DONE, self::STATE_FAILED, self::STATE_UNDONE), true)) {
			$columns['mir_finish_time'] = gmdate('Y-m-d H:i:s');
		}
		if ($error !== null) {
			$columns['mir_error'] = $error;
		}

		$this->writeColumns($columns);
	}

	/**
	 * Write specific columns and mirror them onto this copy.
	 *
	 * Every write to a live run goes through here rather than save(), for the
	 * reason moveTo() gives: the counters advance underneath any model instance
	 * that has been held for more than an instant, and a full save would roll them
	 * back without anything noticing.
	 */
	function writeColumns(array $columns): void {
		if (!$columns || !$this->key) {
			return;
		}
		$columns['mir_update_time'] = gmdate('Y-m-d H:i:s');

		$sets = array();
		$params = array();
		foreach ($columns as $col => $value) {
			$sets[] = $col . ' = ?';
			$params[] = $value;
		}
		$params[] = intval($this->key);

		$db = DbConnector::get_instance()->get_db_link();
		$db->prepare('UPDATE mir_mail_import_runs SET ' . implode(', ', $sets)
			. ' WHERE mir_mail_import_run_id = ?')->execute($params);

		// Keep this copy consistent with the row, so a caller that reads back
		// immediately sees what it just asked for.
		foreach ($columns as $col => $value) {
			$this->set_as_stored($col, $value);
		}
	}

	/**
	 * Hold the run's row for the rest of the open transaction, and say whether
	 * it can still be chosen from: false once somebody chose, or it is over.
	 */
	function lockForChoice(): bool {
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT mir_state FROM mir_mail_import_runs WHERE mir_mail_import_run_id = ? AND mir_delete_time IS NULL FOR UPDATE');
		$stmt->execute(array(intval($this->key)));
		return in_array((string)$stmt->fetchColumn(), self::BEFORE_CHOICE_STATES, true);
	}

	/**
	 * End the run as failed, unless somebody has chosen from it, is choosing (its
	 * row is locked), or a pass of the task is working on it (a claim younger than
	 * $claim_seconds). One statement, so none of these can begin in between.
	 * Returns whether it ended the run.
	 */
	function endBeforeChoice(string $reason, int $claim_seconds): bool {
		$in = "'" . implode("','", self::BEFORE_CHOICE_STATES) . "'";
		$now = gmdate('Y-m-d H:i:s');
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE mir_mail_import_runs SET mir_state = ?, mir_error = ?, mir_finish_time = ?, mir_update_time = ?
			 WHERE mir_mail_import_run_id = (
				SELECT mir_mail_import_run_id FROM mir_mail_import_runs
				WHERE mir_mail_import_run_id = ? AND mir_state IN ($in) AND mir_delete_time IS NULL
				  AND (mir_claim_time IS NULL OR mir_claim_time < now() - make_interval(secs => ?))
				FOR UPDATE SKIP LOCKED)");
		$stmt->execute(array(self::STATE_FAILED, $reason, $now, $now, intval($this->key), $claim_seconds));
		return $stmt->rowCount() === 1;
	}

	/** True while the task still has work to do on this run. */
	function isActive(): bool {
		return in_array((string)$this->get('mir_state'), self::ACTIVE_STATES, true);
	}

	/** Progress as a 0-100 integer; 0 before the scan has counted anything. */
	function percent(): int {
		$total = intval($this->get('mir_total_entries'));
		if ($total <= 0) {
			return 0;
		}
		return min(100, intval(round(intval($this->get('mir_processed')) * 100 / $total)));
	}

	/**
	 * Set the run's counters from its entries' states, in one UPDATE, and return
	 * them. The importer calls this after every batch and after the selection:
	 * the entries are the record (each one's outcome is written the moment it is
	 * decided), so counting them is right even when an earlier batch died after
	 * storing messages and before it could add them up. One statement, so a
	 * reader of the progress bar never sees counters that disagree.
	 *
	 * @return array{total:int,pending:int,stored:int,dedup:int,failed:int,skipped:int}
	 */
	static function recount(int $runId): array {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare("UPDATE mir_mail_import_runs r SET
				mir_total_entries = c.total, mir_processed = c.total - c.pending,
				mir_stored = c.stored, mir_dedup = c.dedup, mir_failed = c.failed, mir_skipped = c.skipped,
				mir_update_time = now()
			FROM (SELECT COUNT(*) AS total,
					COUNT(*) FILTER (WHERE mie_state = 'pending') AS pending,
					COUNT(*) FILTER (WHERE mie_state = 'stored')  AS stored,
					COUNT(*) FILTER (WHERE mie_state = 'dedup')   AS dedup,
					COUNT(*) FILTER (WHERE mie_state = 'failed')  AS failed,
					COUNT(*) FILTER (WHERE mie_state = 'skipped') AS skipped
				FROM mie_mail_import_entries WHERE mie_mir_mail_import_run_id = ?) c
			WHERE r.mir_mail_import_run_id = ?
			RETURNING c.total, c.pending, c.stored, c.dedup, c.failed, c.skipped");
		$stmt->execute(array($runId, $runId));
		$row = $stmt->fetch(PDO::FETCH_ASSOC) ?: array();
		$out = array();
		foreach (array('total', 'pending', 'stored', 'dedup', 'failed', 'skipped') as $k) {
			$out[$k] = intval($row[$k] ?? 0);
		}
		return $out;
	}

	/** States where the run is over and its archive is no longer working material. */
	const FINISHED_STATES = array(self::STATE_DONE, self::STATE_FAILED, self::STATE_UNDONE);

	/**
	 * Every state in which a run is still going on — the complement of
	 * FINISHED_STATES. Wider than ACTIVE_STATES, because `scanned` is a run that is
	 * still going even though nothing is moving: it has stopped to ask the user a
	 * question, and it resumes the moment they answer. That is why the one-import-
	 * at-a-time rule counts it.
	 */
	const UNFINISHED_STATES = array(
		self::STATE_QUEUED, self::STATE_SCANNING, self::STATE_SCANNED, self::STATE_IMPORTING);

	/** The states before anybody has said what to bring in. */
	const BEFORE_CHOICE_STATES = array(self::STATE_QUEUED, self::STATE_SCANNING, self::STATE_SCANNED);

	/** True when the run has finished, however it finished. */
	function isFinished(): bool {
		return in_array((string)$this->get('mir_state'), self::FINISHED_STATES, true);
	}

	/**
	 * Runs whose archive can be discarded: finished at least $days ago and still
	 * holding a file.
	 *
	 * The grace period is the point. Deleting an archive the moment a run completes
	 * would be tidier and wrong — undoing an import and running it again is a
	 * normal thing to do, and it needs the same bytes. The window is how long that
	 * remains possible.
	 *
	 * @return int[] run ids
	 */
	static function finishedBefore(int $days): array {
		$db = DbConnector::get_instance()->get_db_link();
		$in = "'" . implode("','", self::FINISHED_STATES) . "'";
		$stmt = $db->prepare(
			"SELECT mir_mail_import_run_id FROM mir_mail_import_runs
			 WHERE mir_state IN ($in)
			   AND mir_fil_file_id IS NOT NULL
			   AND mir_finish_time IS NOT NULL
			   AND mir_finish_time < now() - (INTERVAL '1 day' * ?)
			 ORDER BY mir_mail_import_run_id");
		$stmt->execute(array(max(0, $days)));
		return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
	}

	/**
	 * How many runs are actually underway deployment-wide. The concurrency cap
	 * reads this so one enthusiastic user with a 50GB archive cannot starve the
	 * mail stack — while runs merely waiting their turn stay free to start.
	 */
	static function inFlightCount(): int {
		$db = DbConnector::get_instance()->get_db_link();
		$in = "'" . implode("','", self::IN_FLIGHT_STATES) . "'";
		$stmt = $db->query('SELECT COUNT(*) FROM mir_mail_import_runs
			WHERE mir_state IN (' . $in . ') AND mir_delete_time IS NULL');
		return intval($stmt->fetchColumn());
	}

	/** Archives reclaimed per pass, so a backlog cannot hold the sweep open. */
	const PURGE_MAX_PER_RUN = 50;

	/** A working directory older than this with no live run is litter. */
	const ORPHAN_DIR_AGE_SECONDS = 86400;

	/**
	 * Reclaim what finished imports leave behind.
	 *
	 * A GRACE PERIOD, not deletion on completion. Undoing an import and running
	 * it again is a normal thing to do — a reader improves, a folder was missed
	 * — and it needs the same bytes.
	 *
	 * Only ever deletes files the IMPORTER created (fil_source =
	 * mail_import_archive). An archive picked from the user's own Drive is
	 * theirs, counts against their quota, and may still be wanted, so it is
	 * released rather than removed — which frees nothing here, and is counted
	 * separately so the report does not overstate the work.
	 *
	 * @param int $days  Retention window from the setting
	 * @return array     removed, message
	 */
	static function purgeExpiredArchives($days) {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/import/MailArchiveImporter.php'));

		$purged = 0; $freed = 0; $failed = 0; $released = 0;

		foreach (array_slice(self::finishedBefore((int)$days), 0, self::PURGE_MAX_PER_RUN) as $run_id) {
			try {
				$run = new self($run_id, TRUE);
				if (!$run->key) {
					continue;
				}
				$result = (new MailArchiveImporter($run))->discardArchive();
				if (empty($result['ok'])) {
					$failed++;
					error_log('MailImportRun::purgeExpiredArchives: run ' . $run_id . ' — ' . $result['message']);
					continue;
				}
				if ((int)$result['freed'] > 0) {
					$purged++;
					$freed += (int)$result['freed'];
				} else {
					$released++;
				}
			} catch (Throwable $e) {
				$failed++;
				error_log('MailImportRun::purgeExpiredArchives: run ' . $run_id . ' failed: ' . $e->getMessage());
			}
		}

		$dirs = self::sweepOrphanedWorkDirs();

		$message = sprintf(
			'%d archive(s) freeing %s, %d user-owned file(s) released, %d orphaned director%s, %d failure(s)',
			$purged, MailArchiveImporter::formatBytes($freed), $released,
			$dirs, $dirs === 1 ? 'y' : 'ies', $failed
		);
		return array('removed' => $purged + $released + $dirs, 'message' => $message);
	}

	/**
	 * Remove working directories with no live run behind them.
	 *
	 * Bundled with the archive reclamation rather than standing as its own rule:
	 * it is keyed on the run id embedded in the directory name and checks
	 * mir_state before removing anything, so it is this table's own litter. A
	 * directory an import is still reading from is never touched. Age is a
	 * second guard for the case where the name cannot be parsed at all.
	 */
	private static function sweepOrphanedWorkDirs(): int {
		// The second name is where a run unpacked before it had a folder of the site's own.
		$dirs = array_merge(glob(self::workRoot() . '/*', GLOB_ONLYDIR) ?: array(),
			glob(sys_get_temp_dir() . '/joinery-mail-import-*', GLOB_ONLYDIR) ?: array());
		if (!$dirs) {
			return 0;
		}

		$db = DbConnector::get_instance()->get_db_link();
		$removed = 0;

		foreach ($dirs as $dir) {
			// A link is nobody's working area: what it points at is not ours to clear.
			if (is_link($dir) || !preg_match('/^(?:joinery-mail-import-)?(\d+)$/', basename($dir), $m)) {
				continue;
			}

			$stmt = $db->prepare('SELECT mir_state FROM mir_mail_import_runs
				WHERE mir_mail_import_run_id = ?');
			$stmt->execute(array((int)$m[1]));
			$state = $stmt->fetchColumn();

			// A run still in flight owns its directory, whatever its age.
			if ($state !== false && in_array((string)$state, self::ACTIVE_STATES, true)) {
				continue;
			}
			// A run waiting on the user keeps its scan working area too.
			if ((string)$state === self::STATE_SCANNED) {
				continue;
			}
			// Nothing is racing an unknown run, but give a just-created directory
			// the benefit of the doubt in case a run is mid-insert.
			if ($state === false && (time() - (int)@filemtime($dir)) < self::ORPHAN_DIR_AGE_SECONDS) {
				continue;
			}

			if (self::removeTree($dir)) {
				$removed++;
			}
		}

		return $removed;
	}

	/** A test's own place for working areas: it may run as another user than the site. */
	public static $root_for_tests = null;

	/**
	 * Every run's working area lives under here, in a folder of the site's own
	 * that no other account can open: what is unpacked is somebody's mail, and a
	 * file put there beforehand would be taken for it.
	 */
	public static function workRoot(): string {
		return self::$root_for_tests !== null ? rtrim(self::$root_for_tests, '/')
			: rtrim(PathHelper::getSiteRoot(), '/') . '/cache/mail_imports';
	}

	/** This run's working area. Named here, made by the reader that needs it. */
	public function workDir(): string {
		return self::workRoot() . '/' . intval($this->key);
	}

	/** Delete a directory and everything under it. Best-effort. */
	public static function removeTree(string $dir): bool {
		try {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST);
			foreach ($items as $item) {
				$item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
			}
			return @rmdir($dir);
		} catch (Throwable $e) {
			error_log('MailImportRun: could not remove ' . $dir . ' — ' . $e->getMessage());
			return false;
		}
	}
}

class MultiMailImportRun extends SystemMultiBase {
	protected static $model_class = 'MailImportRun';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['alias_id'])) {
			$filters['mir_iea_inbound_email_alias_id'] = array($this->options['alias_id'], PDO::PARAM_INT);
		}

		if (isset($this->options['alias_ids'])) {
			$ids = array_map('intval', (array)$this->options['alias_ids']);
			$filters['mir_iea_inbound_email_alias_id'] = SqlCondition::bind('IN (?)', $ids);
		}

		if (isset($this->options['user_id'])) {
			$filters['mir_usr_user_id'] = array($this->options['user_id'], PDO::PARAM_INT);
		}

		if (isset($this->options['state'])) {
			$filters['mir_state'] = array($this->options['state'], PDO::PARAM_STR);
		}

		if (isset($this->options['states'])) {
			$states = (array)$this->options['states'];
			$wanted = array();
			foreach ($states as $s) {
				$wanted[] = preg_replace('/[^a-z_]/', '', (string)$s);
			}
			$filters['mir_state'] = empty($wanted) ? "IN ('')" : SqlCondition::bind('IN (?)', $wanted);
		}

		if (isset($this->options['file_id'])) {
			$filters['mir_fil_file_id'] = array($this->options['file_id'], PDO::PARAM_INT);
		}


		return $this->_get_resultsv2('mir_mail_import_runs', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
