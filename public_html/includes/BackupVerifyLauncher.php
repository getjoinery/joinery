<?php
/**
 * BackupVerifyLauncher — this site verifying its own backups.
 *
 * No agent, no management node. A site with a configured target and a proven
 * recovery key can prove one of its own backups restorable exactly the way a
 * management node proves a node's: by signing links to the backup's objects
 * from its own target and handing them to utils/verify_backup.php, which
 * stages the set, opens it with this site's own key and reads it to the end —
 * or rehearses a restore into scratch. This is the site side of the same
 * proof; server_manager drives OTHER machines and is not involved.
 *
 * Links are signed here, with S3Signer::presign_get, and expire with the
 * verify. No credential ever reaches the script: it receives signatures, one
 * object each, the same as a node does.
 *
 * Two ways to run it. The scheduled task (tasks/BackupVerify.php) runs a level
 * 2 synchronously and reports the result; the Backups page starts either
 * level in the background the way Run now starts a backup, and the result
 * lands on the run's own history row where Recent backups shows it.
 *
 * @version 1.7 - a standalone backup is verified as a chain is: newest_run() is the newest backup of either kind, and
 *                request() names a standalone one by its archive; last_passed_whole_site() is what encrypting the
 *                disk asks; due() says a backup was verified only of that backup
 * @version 1.6 - php() is PhpCli's: the CLI php found beside this one, not PATH's when the web tier runs php-fpm
 * @version 1.5 - the folder is BackupTarget::normalise_prefix(), the rule the engine writes by (WP4 review L12)
 * @version 1.4 - note_verified() / cooldown_left(): every verify leaves a machine-wide stamp, and the site's own
 *                scheduled verify waits out COOLDOWN_SECONDS after any verify, so a management node's verify and the
 *                site's never read back to back (the provider's inbound-traffic alert averages over 2 hours)
 * @version 1.3 - a run is verified on the target it went to (BackupRunner::plan_for_run()), not the one configured now
 * @version 1.2 - offloaded files travel with the request (specs/implemented/backup_offloaded_files.md § Verification):
 *                the run's index is read from backup storage, a link is signed for each epoch envelope it
 *                names, and a rehearsal's request also carries the sample — object_links() is the
 *                pure part, shared in shape with the management node's builder
 * @version 1.1 - due() has no settling wait on a never-verified site (the daily backup was always
 *                newer than a day, so the first verify never came); detach() hands the request to the background verify on an explicit descriptor:
 *                a backgrounded job's stdin is /dev/null in non-interactive bash, so the verify
 *                read nothing and refused, and both page buttons were silent no-ops
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/BackupRunner.php'));
require_once(PathHelper::getIncludePath('includes/BackupVerifier.php'));
require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));
require_once(PathHelper::getIncludePath('includes/S3Signer.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
require_once(PathHelper::getIncludePath('data/backup_history_class.php'));

class BackupVerifyLauncherException extends Exception {}

class BackupVerifyLauncher {

	/**
	 * How long the signed links live: the verify's own ceiling. A link that
	 * outlived the verify would be a standing read on this site's backups.
	 */
	const LINK_SECONDS = 10800;

	/**
	 * The site's newest backup of its own that a verify can open: the newest
	 * successful offsite site-profile run still kept, a run of a chain or a
	 * standalone backup, a whole site or its database alone. Null when the
	 * site has none. A caller that needs a chain asks for one itself
	 * (BackupObjectRestoreLauncher::newest_run()).
	 *
	 * @return BackupHistory|null
	 */
	public static function newest_run() {
		$rows = new MultiBackupHistory(
			array('profile' => BackupProfile::SITE, 'outcome' => 'success', 'offsite' => true, 'deleted' => false),
			array('bkh_start_time' => 'DESC'), 1, 0);
		foreach ($rows as $row) { return $row; }
		return null;
	}

	/**
	 * When this site's own backups were last verified, from the history rows:
	 * the newest site-profile row carrying a stamp, whatever its outcome.
	 *
	 * @return BackupHistory|null
	 */
	public static function last_verified() {
		$rows = new MultiBackupHistory(
			array('profile' => BackupProfile::SITE, 'verified' => true, 'deleted' => false),
			array('bkh_verify_time' => 'DESC'), 1, 0);
		foreach ($rows as $row) { return $row; }
		return null;
	}

	/**
	 * The whole-site backup of this site's own that last passed a verify, or
	 * null: what a disk encrypted where it stands could be rebuilt from
	 * (DataRootStatus::verified_backup_recent()). A database-only backup holds
	 * no files, so its verify counts for nothing here and hides nothing. A
	 * whole-site backup that failed since is the last word, and answers null.
	 *
	 * @return BackupHistory|null
	 */
	public static function last_passed_whole_site() {
		$rows = new MultiBackupHistory(
			array('profile' => BackupProfile::SITE, 'type' => 'project', 'verified' => true, 'deleted' => false),
			array('bkh_verify_time' => 'DESC'), 1, 0);
		foreach ($rows as $row) {
			return (string)$row->get('bkh_verify_outcome') === BackupVerifier::RESULT_PASS ? $row : null;
		}
		return null;
	}

	/** How long after any verify finished the site's own scheduled verify holds off. */
	const COOLDOWN_SECONDS = 21600;   // 6 hours

	/** The stamp every finished verify leaves; its mtime is when. */
	private static function stamp_path() {
		return rtrim(BackupRunner::output_dir(), '/') . '/.jy_last_verify';
	}

	/** A verify (anyone's) has just read from backup storage. */
	public static function note_verified() {
		@touch(self::stamp_path());
	}

	/** Seconds until the site's own scheduled verify may start; 0 when it may. */
	public static function cooldown_left($now = null) {
		$path = self::stamp_path();
		$mtime = file_exists($path) ? filemtime($path) : false;
		if ($mtime === false) {
			return 0;
		}
		return max(0, $mtime + self::COOLDOWN_SECONDS - ($now ?? time()));
	}

	/**
	 * Whether the scheduled verify is due. The same rule the fleet applies to a
	 * node: the interval is on, there is a backup to verify, and either nothing
	 * has ever been verified or the last verify — pass or fail — is older than
	 * the interval and was of another backup than the newest. Which backup it
	 * was of is read from its row, not from the times: a chain's last run
	 * verified this morning is not last night's standalone backup.
	 *
	 * No settling wait on a never-verified site: a successful offsite run's
	 * row is written after its upload landed, and the two tasks run daily, so
	 * "wait until the newest backup is a day old" would never be satisfied —
	 * each morning's backup would be newer than that. The verify takes the
	 * backup locks, so it never reads a set a run is still writing.
	 *
	 * @return array{due:bool, reason:string, run:BackupHistory|null}
	 */
	public static function due($every_days, $now = null) {
		$every = max(0, (int)$every_days);
		$now_ts = strtotime(($now ?: gmdate('Y-m-d H:i:s')) . ' UTC');
		if ($every <= 0) {
			return array('due' => false, 'reason' => 'Verification is switched off (backup_verify_every_days is 0).', 'run' => null);
		}
		$run = self::newest_run();
		if ($run === null) {
			return array('due' => false, 'reason' => 'This site has no backup of its own in backup storage, so there is nothing '
				. 'to verify. A management node\'s backups of it are verified from there.', 'run' => null);
		}
		$last = self::last_verified();
		if ($last === null) {
			return array('due' => true, 'reason' => 'never verified', 'run' => $run);
		}
		$last_ts = strtotime((string)$last->get('bkh_verify_time') . ' UTC');
		if ((int)$last->key === (int)$run->key) {
			return array('due' => false, 'reason' => 'The newest backup is the one last verified ('
				. BackupVerifier::when_words((string)$last->get('bkh_verify_time')) . ').', 'run' => $run);
		}
		if ($last_ts !== false && ($now_ts - $last_ts) < $every * 86400) {
			$next = gmdate('Y-m-d', $last_ts + $every * 86400);
			return array('due' => false, 'reason' => 'Last verified ' . BackupVerifier::when_words((string)$last->get('bkh_verify_time'))
				. '; the next verification is due on ' . $next . '.', 'run' => $run);
		}
		return array('due' => true, 'reason' => 'the last verification is older than ' . $every . ' days', 'run' => $run);
	}

	/**
	 * The request utils/verify_backup.php takes, for one of this site's own
	 * backups: which one, the level, and a signed link to every file it is made
	 * of on this site's own target. A run of a chain is named by chain_id and
	 * seq, a standalone backup by the name of its archive (filename). Credentials
	 * are read from the site's plan and never leave this process.
	 *
	 * @param int|null $seq a chain's run, the row's own when null; a standalone backup has none
	 * @throws BackupVerifyLauncherException
	 */
	public static function request(BackupHistory $run, $level, $seq = null) {
		if (!BackupVerifier::is_runnable_level($level)) {
			throw new BackupVerifyLauncherException('A verify is level 2 (open and read) or 3 (rehearse a restore).');
		}
		$chain_id = trim((string)$run->get('bkh_chain_id'));
		$filename = $chain_id === '' ? self::archive_of($run) : '';
		if ($filename === '' && !preg_match(BackupStaging::CHAIN_ID_PATTERN, $chain_id)) {
			throw new BackupVerifyLauncherException('That backup is not one this site can verify: it is neither part of a set nor an encrypted archive.');
		}
		// The run is read where it went, never from the target configured now.
		try {
			$plan = BackupRunner::plan_for_run($run);
		} catch (BackupRunnerException $e) {
			throw new BackupVerifyLauncherException($e->getMessage());
		}
		$target = $plan['target'];
		$creds  = $target->get_credentials();
		$bucket = trim((string)$target->get('bkt_bucket'));
		if (empty($creds) || $bucket === '') {
			throw new BackupVerifyLauncherException('The backup target has no bucket or no stored credentials, so no link can be signed.');
		}
		$prefix = BackupTarget::normalise_prefix((string)$target->get('bkt_path_prefix'));
		$slug   = (string)($run->get('bkh_slug') ?: $plan['slug']);
		$base   = $prefix . '/' . $slug . '/' . BackupProfile::path_segment(BackupProfile::SITE) . '/';
		$sign   = function ($relname) use ($creds, $bucket, $base) {
			return S3Signer::presign_get($creds, $bucket, '/' . ltrim($base . $relname, '/'), self::LINK_SECONDS);
		};

		$request = array('profile' => BackupProfile::SITE, 'level' => (int)$level);
		if ($filename !== '') {
			$request['filename'] = $filename;
			$request['artifact_urls'] = self::archive_links($creds, $bucket, $base, $filename, $sign);
			$folder = '';
			$index_name = BackupNaming::index_for_archive($filename);
		} else {
			$request['chain_id'] = $chain_id;
			$request += self::chain_links($creds, $bucket, $base, $chain_id, $sign);
			$request['seq'] = ($seq === null) ? (int)$run->get('bkh_chain_seq') : (int)$seq;
			$folder = $chain_id . '/';
			$index_name = BackupChain::artifact_name('objects', $request['seq']);
		}

		// The run's offloaded files: its index, read from backup storage, says which
		// epoch envelopes the verify must open and — for a rehearsal — which
		// objects to open. A run with no index in backup storage gets no links;
		// the verify then fails on the missing artifact, by name.
		$index = null;
		if (isset($request['artifact_urls'][$index_name])) {
			try {
				$resp = S3Signer::get($creds, $bucket, '/' . ltrim($base . $folder . $index_name, '/'));
				if ((int)($resp['status'] ?? 0) === 200) {
					$index = BackupObjects::decode_index((string)($resp['body'] ?? ''), $index_name);
				}
			} catch (\Throwable $e) {
				error_log('BackupVerifyLauncher: could not read ' . $index_name . ': ' . $e->getMessage());
			}
		}
		if ($index !== null) {
			$request = array_merge($request, self::object_links($index, (int)$level, $sign));
		}
		return $request;
	}

	/** The archive a standalone run stored, by its bare name; '' when its record names no encrypted one. */
	private static function archive_of(BackupHistory $run) {
		foreach ($run->artifacts() as $a) {
			$name = (string)($a['name'] ?? '');
			if (BackupNaming::is_encrypted($name) && preg_match(BackupStaging::LINK_NAME_PATTERN, $name)) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * The links of a standalone backup: its archive, its key file, and its
	 * offloaded-files index when there is one. Every site backup of this kind
	 * lies in one folder, so only names that start like this one, up to the
	 * dot, are listed and only these three are signed. A key file or an index
	 * that is not there gets no link, and the verify fails on it by name.
	 *
	 * @throws BackupVerifyLauncherException when the archive is not there
	 */
	private static function archive_links($creds, $bucket, $base, $filename, callable $sign) {
		$stem = substr($filename, 0, -strlen(BackupNaming::extension_of($filename)));
		$stored = array_column(S3Signer::list($creds, $bucket, $base . $stem . '.'), 'key');
		$links = array();
		foreach (array($filename, BackupEnvelope::sidecar_name($filename), BackupNaming::index_for_archive($filename)) as $name) {
			if (in_array($base . $name, $stored, true)) {
				$links[$name] = $sign($name);
			}
		}
		if (!isset($links[$filename])) {
			throw new BackupVerifyLauncherException('The archive of that backup, ' . $filename
				. ', was not found in backup storage, so there is nothing to verify.');
		}
		return $links;
	}

	/**
	 * The links of a chain: its newest manifest, and every artifact beside it.
	 *
	 * @return array{manifest_url:string, artifact_urls:array}
	 * @throws BackupVerifyLauncherException
	 */
	private static function chain_links($creds, $bucket, $base, $chain_id, callable $sign) {
		$chain_key = $base . $chain_id;
		$listing = S3Signer::list($creds, $bucket, $chain_key . '/');
		if (empty($listing) || !is_array($listing)) {
			throw new BackupVerifyLauncherException('Nothing is stored under that backup on the target, so there is nothing to verify.');
		}

		$names = array();
		foreach ($listing as $object) {
			$key = (string)($object['key'] ?? $object['Key'] ?? '');
			if ($key === '' || strpos($key, $chain_key . '/') !== 0) { continue; }
			$name = substr($key, strlen($chain_key) + 1);
			if ($name === '' || strpos($name, '/') !== false) { continue; }
			$names[] = $name;
		}
		// The newest manifest names every run; a version-3 chain's others stay put.
		$manifest_name = BackupChain::newest_manifest_name($names);
		$manifest_url = '';
		$artifact_urls = array();
		foreach ($names as $name) {
			if (BackupChain::is_manifest_name($name) && $name !== $manifest_name) { continue; }
			if ($name === $manifest_name) {
				$manifest_url = $sign($chain_id . '/' . $name);
			} elseif (preg_match(BackupStaging::LINK_NAME_PATTERN, $name)) {
				$artifact_urls[$name] = $sign($chain_id . '/' . $name);
			}
		}
		if ($manifest_url === '') {
			throw new BackupVerifyLauncherException('That backup has no manifest on the target, so its archives cannot be identified.');
		}
		if (!$artifact_urls) {
			throw new BackupVerifyLauncherException('That backup has a manifest but no archives on the target.');
		}
		return array('manifest_url' => $manifest_url, 'artifact_urls' => $artifact_urls);
	}

	/**
	 * The object-store links a verify request carries, from the run's index:
	 * a link per epoch envelope the index names, and at level 3 a link per
	 * sampled object (BackupVerifier::sample_objects). $sign turns a name
	 * relative to the profile's base key (objects/{epoch}/…) into a signed
	 * URL. Pure but for the sample's draw; the management node's builder
	 * composes the same two maps with its own signer.
	 *
	 * @return array{epoch_envelope_urls?:array, object_urls?:array}
	 */
	public static function object_links(array $index, $level, callable $sign) {
		$out = array();
		$entries = BackupObjects::index_entries($index);
		$epochs = array();
		foreach ($entries as $e) {
			if (preg_match(BackupStaging::EPOCH_ID_PATTERN, (string)$e['epoch'])) { $epochs[(string)$e['epoch']] = true; }
		}
		ksort($epochs);
		foreach (array_keys($epochs) as $epoch) {
			$out['epoch_envelope_urls'][$epoch] = $sign(BackupObjects::envelope_relname_in($index, $epoch));
		}
		if ((int)$level === BackupVerifier::LEVEL_REHEARSE) {
			foreach (BackupVerifier::sample_objects($index) as $name) {
				$out['object_urls'][$name] = $sign(BackupObjects::object_relname((string)$entries[$name]['epoch'], $name));
			}
		}
		return $out;
	}

	/**
	 * Run a verify of this site's newest backup now, in this process, and
	 * return the parsed contract. What the scheduled task calls.
	 *
	 * @throws BackupVerifyLauncherException
	 */
	public static function run(BackupHistory $run, $level, $seq = null) {
		$request = self::request($run, $level, $seq);
		$script  = PathHelper::getIncludePath('utils/verify_backup.php');
		$descriptors = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
		$proc = @proc_open(self::php() . ' ' . escapeshellarg($script), $descriptors, $pipes);
		if (!is_resource($proc)) {
			throw new BackupVerifyLauncherException('Could not start the verify.');
		}
		fwrite($pipes[0], json_encode($request));
		fclose($pipes[0]);
		$out = stream_get_contents($pipes[1]);
		$err = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$rc = proc_close($proc);

		$result = BackupVerifier::parse_contract((string)$out);
		if (!preg_match('/^VERIFY_RESULT=/m', (string)$out)) {
			$result['result'] = BackupVerifier::RESULT_FAIL;
			$result['reason'] = 'the verify exited ' . (int)$rc . ' without a result'
				. (trim((string)$err) !== '' ? ': ' . trim(substr((string)$err, -400)) : '');
		}
		return $result;
	}

	/**
	 * Start a verify in the background, the way Run now starts a backup: the
	 * request crosses on stdin (never argv, never a file — it carries signed
	 * links) to a detached process, and the result lands on the run's history
	 * row for Recent backups to show.
	 *
	 * @throws BackupVerifyLauncherException
	 */
	public static function start(BackupHistory $run, $level, $seq = null) {
		$request = self::request($run, $level, $seq);
		self::detach(PathHelper::getIncludePath('utils/verify_backup.php'), json_encode($request));
		return true;
	}

	/**
	 * Run a PHP script detached from this process, with $payload as the whole
	 * of its stdin.
	 *
	 * bash is asked to fork the script and return at once. The payload crosses
	 * on a pipe, and the pipe is handed to the script on fd 3 explicitly:
	 * a job bash puts in the background (`&`) gets /dev/null as its stdin
	 * unless told otherwise, so the script would read nothing and refuse.
	 * `<&3` overrides that; `3<&-` closes the spare descriptor so the script
	 * holds the pipe on stdin only. setsid puts it in its own session so the
	 * web request ending does not end it.
	 *
	 * @throws BackupVerifyLauncherException
	 */
	public static function detach($script, $payload) {
		$cmd = 'bash -c ' . escapeshellarg('exec 3<&0; setsid nohup ' . self::php() . ' ' . escapeshellarg($script)
			. ' <&3 3<&- > /dev/null 2>&1 &');
		$descriptors = array(0 => array('pipe', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w'));
		$proc = @proc_open($cmd, $descriptors, $pipes);
		if (!is_resource($proc)) {
			throw new BackupVerifyLauncherException('Could not start the verify.');
		}
		fwrite($pipes[0], (string)$payload);
		fclose($pipes[0]);
		proc_close($proc);
	}

	/** The CLI php, quoted: cron and the web tier launch the same one (PhpCli). */
	private static function php() {
		return PhpCli::command();
	}
}
