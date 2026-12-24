<?php
/**
 * BackupVerifier — proving a staged backup can be recovered without restoring it.
 *
 * A backup that has never been opened is a hope. This is the engine behind the
 * word "verified" on every page that shows a backup: given a backup already on
 * disk with its recovered key, it opens the backup and reads it to the end,
 * and — when a person asks for it — replays it into a scratch directory and a
 * throwaway database, counts what came back, and deletes both. Nothing on the
 * live site is touched at any level.
 *
 * A backup is a chain (its manifest and its artifacts; read_all, rehearse) or a
 * standalone archive that needs no other (the archive, its key file and, when
 * it has one, its offloaded-files index; read_standalone, rehearse_standalone).
 * Retention keeps a verified backup and may let older ones go, so a pass is
 * given only for a backup that would bring the site back.
 *
 * Two levels live here:
 *
 *   Level 2, "opened and read" (read_all): every artifact a restore of the run
 *   would apply is checked against the manifest's size and hash, then decrypted
 *   to a pipe with the chain key and read to the end — `tar -tz` for the files
 *   and meta archives, a full gunzip plus a header check for the database dump.
 *   Proves the set is decryptable and structurally sound with the key this
 *   machine holds.
 *
 *   Level 3, "rehearsed" (rehearse): level 2, then restore_chain.sh into a
 *   scratch tree under the working directory and restore_database.sh into a
 *   database this engine creates and drops. Proves the set is recoverable.
 *
 * A standalone whole-site archive holds its dump inside it, encrypted a second
 * time with the same key. Level 2 lists the archive to its end, requires the
 * site's files and exactly one dump in it, and reads that dump to its end too;
 * level 3 unpacks the archive into scratch and loads the dump it held.
 *
 * Level 1, "checked in backup storage", is the management node's and lives in the
 * fleet backup pass; it needs no artifact on disk.
 *
 * No network. Fetching is BackupStaging's job, so this can be driven against a
 * chain an operator downloaded by hand (maintenance_scripts/sysadmin_tools/
 * verify_backup.sh) as well as against one the node staged for itself
 * (utils/verify_backup.php). Every function returns the result as an array in
 * the shape format_contract() prints; nothing here prints, and nothing here
 * accepts a key other than the file it is pointed at.
 *
 * @version 1.11 - a rehearsal that fills the disk part way is a skip that says so, not a failed backup (failed_or_full)
 * @version 1.10 - a standalone backup at both levels (read_standalone, rehearse_standalone), its disk check, and its
 *                history row by its archive's name; the words leave out the files of a database-only backup; no room
 *                for a dump's first bytes is said as that, not as a file that is no PostgreSQL dump
 *                a dump that stops before pg_dump's last line fails, in a chain and in a standalone backup
 * @version 1.9 - text is cut between characters, never inside one: the database refuses half a character, and the save recording a failure failed itself.
 * @version 1.8 - a failed rehearsal's reason carries what the tools said and nothing a row or a file was called:
 *   the reason is stored on the management node
 * @version 1.7 - rehearse() checks the sampled objects' bytes against the index before it replays
 *                the tree or loads the dump, so a damaged sample fails at once
 * @version 1.6 - read_all() checks a tagged chain's tamper tags with the chain key before it reads an artifact
 * @version 1.5 - a pass on a site run kept in getjoinery's backup storage is reported there (shelf_verified_run):
 *                getjoinery's retention keeps the newest verified chain, and its alarm counts a customer never
 *                verified until it hears (specs/easy_signup_completion.md WP4)
 * @version 1.4 - reads per-kind plans (manifest version 2): every tree kind is read and counted, the archive
 *                root comes from the files or data archive, disk_needed() counts each tree kind's full and
 *                a physical database's raw size, and a rehearsal of a pgdata run says it cannot load one
 * @version 1.3 - offloaded files at each level (specs/implemented/backup_offloaded_files.md § Verification): level 2
 *                opens every epoch envelope the run's index names with the site key, and 'objects' /
 *                'object_bytes' count the stored objects that proved; level 3 also opens the staged
 *                sample (the 5 largest and 15 random, picked by sample_objects()) and compares each
 *                plaintext to the rehearsed database's row — fbb_sha256 where recorded, size
 *                otherwise. VERIFY_OBJECTS, VERIFY_OBJECT_BYTES and VERIFY_OBJECTS_SAMPLED join the
 *                contract; disk_needed() takes the sample's bytes
 * @version 1.2 - the objects index is read with the run's other artifacts: sized and hashed against
 *                the manifest, then opened as a gzipped index; its entry count is carried as
 *                'objects'. disk_needed() counts it. Per-object checks are backup storage's and the
 *                rehearsal's (specs/implemented/backup_offloaded_files.md § Verification)
 * @version 1.1 - stamp_history()/note_history() are the history stamp, here so the test can drive it:
 *                a skip or a refusal stamps the run's message only, so a verify a person started
 *                leaves a trace on the page whatever became of it; is_attempt_message() names one.
 *                run_command() collects a child's stderr in a file instead of a second pipe, so a
 *                child that writes more than a pipe buffer to stderr (restore_database.sh tags every
 *                command) no longer deadlocks a rehearsal until the agent kills it
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
require_once(PathHelper::getIncludePath('includes/BackupFetch.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
require_once(PathHelper::getIncludePath('includes/BackupStaging.php'));
require_once(PathHelper::getIncludePath('data/backup_history_class.php'));

class BackupVerifierException extends Exception {}

class BackupVerifier {

	const LEVEL_SHELF    = 1;
	const LEVEL_READ     = 2;
	const LEVEL_REHEARSE = 3;

	/** How each level is named where a person reads. */
	const LEVEL_NAMES = array(
		self::LEVEL_SHELF    => 'checked in backup storage',
		self::LEVEL_READ     => 'opened and read',
		self::LEVEL_REHEARSE => 'rehearsed',
	);

	const RESULT_PASS    = 'pass';
	const RESULT_FAIL    = 'fail';
	const RESULT_SKIPPED = 'skipped';

	/** How much of the decompressed dump is inspected for its header. */
	const DUMP_HEAD_BYTES = 65536;

	/** How much of a dump's end is kept, to look for the line pg_dump writes last. */
	const DUMP_TAIL_BYTES = 4096;

	/** Prefix of a verify's working directory under a profile's backup directory. */
	const WORK_PREFIX = 'verify-';

	/** Prefix of the throwaway database a rehearsal loads. */
	const DB_PREFIX = 'verify_';

	/** The tables a rehearsal counts rows in, before the largest ones. */
	const NAMED_TABLES = array('usr_users');

	/** How many of the largest tables a rehearsal counts rows in. */
	const LARGEST_TABLES = 3;

	/** Ceiling on one decrypt-and-read of one artifact. */
	const READ_TIMEOUT = 3600;

	/**
	 * The offloaded files a rehearsal opens: the largest few, because a
	 * damaged large object is the costly one to lose, and a random handful,
	 * because the largest are always the same ones. Level 2 opens the epoch
	 * envelopes only — backup storage listing already proves presence and size, and
	 * a request per object would be ten thousand requests to learn the same.
	 */
	const SAMPLE_LARGEST = 5;
	const SAMPLE_RANDOM  = 15;

	/** Name of the one plaintext a sample check holds at a time, under the working directory. */
	const SAMPLE_PLAIN = 'sample.plain';

	/**
	 * Name the dump out of a whole-site archive has while it is loaded. Its own
	 * name came out of the archive and may hold anything; this one is ours, and
	 * its ending is what restore_database.sh tells an encrypted dump by.
	 */
	const INNER_DUMP = 'inner-dump.sql.gz.enc';

	/** Free disk a loaded database is taken to need: this many times its compressed dump. */
	const DATABASE_FACTOR = 3;

	/** Free disk an unpacked tree is taken to need: this many times its compressed archive. */
	const TREE_FACTOR = 2;

	/** Tests only: fn(string $dir): int, the free space a check made during a rehearsal sees. */
	public static $free_for_tests = null;

	// ---------------------------------------------------------------- words

	/** The level's name for a person, or '' for a level that has none. */
	public static function level_name($level) {
		return self::LEVEL_NAMES[(int)$level] ?? '';
	}

	/** Is this a level this engine runs? Level 1 is the backup storage check, elsewhere. */
	public static function is_runnable_level($level) {
		return in_array((int)$level, array(self::LEVEL_READ, self::LEVEL_REHEARSE), true);
	}

	// --------------------------------------------------------------- sample

	/**
	 * The offloaded files a rehearsal of this index opens: the SAMPLE_LARGEST
	 * biggest stored objects, then SAMPLE_RANDOM more drawn at random from the
	 * rest. Names only, in the order they should be fetched (largest first, so
	 * the disk check is honest early). Pure, except for the draw.
	 *
	 * Only names a link can carry are candidates (BackupStaging::LINK_NAME_PATTERN);
	 * the launcher signs exactly these, and the node refuses any other key.
	 *
	 * @return string[] names, at most SAMPLE_LARGEST + SAMPLE_RANDOM
	 */
	public static function sample_objects(array $index, $largest = null, $random = null) {
		$largest = ($largest === null) ? self::SAMPLE_LARGEST : max(0, (int)$largest);
		$random  = ($random === null)  ? self::SAMPLE_RANDOM  : max(0, (int)$random);
		$stored = array();
		foreach (BackupObjects::index_entries($index) as $name => $e) {
			$name = (string)$name;
			if (strlen($name) <= 255 && preg_match(BackupStaging::LINK_NAME_PATTERN, $name)) {
				$stored[] = array($name, (int)$e['object_bytes']);
			}
		}
		usort($stored, function ($a, $b) { return ($b[1] <=> $a[1]) ?: strcmp($a[0], $b[0]); });
		$names = array_map(function ($s) { return $s[0]; }, $stored);
		$picked = array_slice($names, 0, $largest);
		$rest = array_slice($names, $largest);
		shuffle($rest);
		foreach (array_slice($rest, 0, $random) as $name) { $picked[] = $name; }
		return $picked;
	}

	/**
	 * Bytes a staged sample takes: every sampled object's ciphertext, plus one
	 * plaintext (the largest) held while it is hashed. From the index, so the
	 * disk check runs before the first object is fetched.
	 */
	public static function sample_bytes(array $index, array $names) {
		$entries = BackupObjects::index_entries($index);
		$sum = 0; $max = 0;
		foreach ($names as $name) {
			$b = (int)($entries[(string)$name]['object_bytes'] ?? 0);
			$sum += $b;
			if ($b > $max) { $max = $b; }
		}
		return $sum + $max;
	}

	// ----------------------------------------------------------------- disk

	/**
	 * Bytes a verify of this run needs free under the backup working area
	 * before anything is downloaded.
	 *
	 * Level 2 holds the set a restore of the run depends on, and nothing else.
	 * Level 3 holds that set, plus the replayed tree (taken as twice the
	 * recorded size of the full's files archive) and the loaded database (taken
	 * as three times the dump). The multipliers are deliberately generous:
	 * the number this defends is the disk of a machine that may already be
	 * tight, and the cost of being wrong in the other direction is a verify
	 * that fills it.
	 *
	 * $extra_bytes is what else the verify will put on disk — a rehearsal's
	 * sample of offloaded files (sample_bytes), known once the index is read.
	 * $staged says the set is already on disk, so it is not counted again:
	 * the second check, made after the download, measures free space the set
	 * has already taken.
	 */
	public static function disk_needed(array $manifest, $seq, $level, $extra_bytes = 0, $staged = false) {
		$plan = BackupChain::restore_plan($manifest, $seq);
		$set = 0;
		foreach (BackupChain::plan_artifacts($plan) as $item) { $set += (int)($item['entry']['bytes'] ?? 0); }
		$needed = ($staged ? 0 : $set) + max(0, (int)$extra_bytes);
		if ((int)$level < self::LEVEL_REHEARSE) {
			return $needed;
		}
		// The replayed tree: each tree kind's full, twice over.
		$full_tree = 0;
		foreach ($plan['trees'] as $list) { $full_tree += (int)($list[0]['bytes'] ?? 0); }
		// The database: a dump three times over; a physical backup as its
		// extracted artifacts plus the combined copy (the full's raw size).
		$database = 0;
		if (!empty($plan['database']) && $plan['database']['kind'] === 'db') {
			$database = (int)($plan['database']['artifacts'][0]['bytes'] ?? 0) * self::DATABASE_FACTOR;
		} elseif (!empty($plan['database'])) {
			foreach ($plan['database']['artifacts'] as $a) { $database += (int)($a['raw_bytes'] ?? $a['bytes'] ?? 0); }
			$database += (int)($plan['database']['artifacts'][0]['raw_bytes'] ?? $plan['database']['artifacts'][0]['bytes'] ?? 0);
		}
		return $needed + ($full_tree * self::TREE_FACTOR) + $database;
	}

	/**
	 * The refusal for a verify this machine cannot hold, or null when it can.
	 *
	 * Returned as a finished 'skipped' result so a caller prints it and stops:
	 * a skip is neither a pass nor a failure, and it says both numbers so the
	 * card can say "needs N free, has M".
	 */
	public static function disk_check(array $manifest, $seq, $level, $dir, $free = null, $extra_bytes = 0, $staged = false) {
		$needed = self::disk_needed($manifest, $seq, $level, $extra_bytes, $staged);
		return self::skip_for_disk(self::blank($manifest, $seq, $level), $needed, $dir, $free);
	}

	/**
	 * disk_needed() for a standalone backup, from the sizes the upload ledger
	 * records: the archive and its index, and for a rehearsal what the archive
	 * unpacks to (twice a whole-site archive, three times a dump) and the sample
	 * of offloaded files (sample_bytes). The dump inside a whole-site archive has
	 * no size anybody knows before it is unpacked, so rehearse_standalone()
	 * checks for it then.
	 */
	public static function standalone_disk_needed($archive, $archive_bytes, $index_bytes, $level, $sample_bytes = 0) {
		$archive_bytes = max(0, (int)$archive_bytes);
		$needed = $archive_bytes + max(0, (int)$index_bytes);
		if ((int)$level < self::LEVEL_REHEARSE) {
			return $needed;
		}
		$factor = (BackupNaming::restore_type($archive) === 'project') ? self::TREE_FACTOR : self::DATABASE_FACTOR;
		return $needed + ($archive_bytes * $factor) + max(0, (int)$sample_bytes);
	}

	/** disk_check() for a standalone backup: the finished skip, or null when it fits. */
	public static function standalone_disk_check($archive, $archive_bytes, $index_bytes, $level, $dir, $free = null, $sample_bytes = 0) {
		$needed = self::standalone_disk_needed($archive, $archive_bytes, $index_bytes, $level, $sample_bytes);
		return self::skip_for_disk(self::blank_standalone($archive, $level), $needed, $dir, $free);
	}

	/** $result as a skip that says both numbers, or null when $dir has $needed bytes free. */
	private static function skip_for_disk(array $result, $needed, $dir, $free = null) {
		if ($free === null) {
			$free = (self::$free_for_tests !== null) ? call_user_func(self::$free_for_tests, (string)$dir) : @disk_free_space($dir);
		}
		if ($free === false || $free === null) {
			return null;   // unknowable here; BackupFetch checks again per artifact
		}
		if ((float)$free >= (float)$needed) {
			return null;
		}
		$result['result']      = self::RESULT_SKIPPED;
		$result['reason']      = 'disk';
		$result['needs_bytes'] = (int)$needed;
		$result['free_bytes']  = (int)$free;
		return $result;
	}

	// -------------------------------------------------------------- level 2

	/**
	 * Open and read every artifact a restore of the run would apply.
	 *
	 * Each artifact is first checked against the manifest's recorded size and
	 * hash, then decrypted to a pipe with the chain key and read to its end.
	 * Any non-zero status, or a read that ends early, is a fail naming the
	 * artifact. Counts come back: artifacts read, bytes read, and the entries
	 * the files archives list (directories excluded, so the number reads like a
	 * file count).
	 *
	 * Offloaded files: the run's index is sized, hashed and opened like every
	 * other artifact. With $objects given (what BackupStaging::fetch_objects
	 * staged), every epoch envelope the index's stored entries name must be
	 * there and must open with this machine's own key — that is what makes
	 * the objects backup storage holds recoverable here; 'objects' and
	 * 'object_bytes' then count the stored objects that proof covers. Null
	 * means nothing about them was staged (the operator's shell entry, which
	 * holds a chain key and not the site key), and they count as unproven.
	 *
	 * @param string $work     Directory holding manifest.json and the artifacts
	 * @param array  $manifest The decoded manifest
	 * @param int|null $seq    The run; null for the newest
	 * @param string $key_file The recovered chain data key
	 * @param array|null $objects ['envelopes' => epoch => path, 'objects' => name => path]
	 */
	public static function read_all($work, array $manifest, $seq, $key_file, ?array $objects = null) {
		$started = microtime(true);
		$work = rtrim($work, '/');
		$level = self::LEVEL_READ;

		try {
			$plan = BackupChain::restore_plan($manifest, $seq);
		} catch (BackupChainException $e) {
			$result = self::blank($manifest, null, $level);
			return self::failed($result, $e->getMessage(), $started);
		}
		$result = self::blank($manifest, $plan['seq'], $level);

		if (!is_file($key_file) || !is_readable($key_file)) {
			return self::failed($result, 'the chain key at ' . basename((string)$key_file) . ' is not readable', $started);
		}

		// A chain whose key says it carries tamper tags: every run's tag,
		// before the manifest is believed about a size or a hash. This is what
		// proves the tags are good while the machine that wrote them exists.
		try {
			BackupChain::verify_tags($manifest, (string)@file_get_contents($key_file));
		} catch (BackupTagException $e) {
			return self::failed($result, $e->getMessage(), $started);
		}

		// In restore order: each tree kind from its full forward, the database,
		// the run's metadata and its objects index. Same list a restore would
		// apply, from the same code.
		$ordered = BackupChain::plan_artifacts($plan);

		$root = '';
		foreach ($ordered as $item) {
			$entry = $item['entry'];
			$name  = (string)($entry['name'] ?? '');
			$path  = $work . '/' . $name;

			// Size and hash against the manifest, before a byte is decrypted. A
			// truncated or substituted artifact is caught here by name.
			try {
				BackupChain::verify_artifact($path, $entry);
			} catch (BackupChainException $e) {
				return self::failed($result, $e->getMessage(), $started);
			}

			if ($item['kind'] === 'db') {
				$read = self::read_dump($path, $key_file);
			} elseif ($item['kind'] === 'objects') {
				$read = self::read_index($path);
			} else {
				$read = self::list_archive($path, $key_file);
			}
			if (!$read['ok']) {
				return self::failed($result, $name . ': ' . $read['error'], $started);
			}

			$result['artifacts']++;
			$result['bytes'] += (int)@filesize($path);
			if ($item['kind'] === 'objects' && $objects !== null) {
				$epochs = self::open_epochs($read['index'], $objects);
				if (!$epochs['ok']) {
					return self::failed($result, $epochs['error'], $started);
				}
				$result['objects']      = $epochs['count'];
				$result['object_bytes'] = $epochs['bytes'];
			}
			if (isset($plan['trees'][$item['kind']])) {
				$result['files'] += (int)$read['entries'];
				// The site directory's name: the files archive's root, or the
				// data archive's. The code archive's root is public_html.
				if ($root === '' && $item['kind'] !== 'code' && $read['root'] !== '') {
					$root = $read['root'];
				}
			}
		}

		$result['result']       = self::RESULT_PASS;
		$result['archive_root'] = $root;
		$result['duration']     = self::elapsed($started);
		return $result;
	}

	// -------------------------------------------------------------- level 3

	/**
	 * Level 2, then a rehearsal: replay the files into a scratch tree under
	 * $work, load the dump into a throwaway database, count what came back,
	 * and remove both. The scratch tree is removed here on every path; the
	 * database is dropped here on every path this function returns through,
	 * and drop_database() is public so a shutdown handler can finish the job
	 * after a fatal.
	 *
	 * $db names how to reach PostgreSQL: ['user', 'password', 'connect_db',
	 * 'host', 'port']. connect_db is an existing database the user may
	 * connect to in order to run CREATE DATABASE (the site's own is fine).
	 * The password crosses to the restore engine in its environment, never in
	 * argv.
	 *
	 * $project, when given, names the directory the tree is replayed as; it must
	 * be the name the archive carries (restore_chain.sh refuses any other), and
	 * left blank it is read from the archive.
	 *
	 * $objects, as for read_all(), plus the staged sample under 'objects'
	 * (name => path): each is checked against the index's hash, decrypted with
	 * its epoch key, and compared to the rehearsed database's row for that
	 * name — fbb_sha256 where the row records one, fbb_size_bytes otherwise.
	 * A run with no dump, or a row the dump lacks, still has to hash and
	 * decrypt. 'objects_sampled' counts what was opened.
	 *
	 * @return array the result; 'db_name' carries the throwaway database's name
	 */
	public static function rehearse($work, array $manifest, $seq, $key_file, array $db, $project = '', ?array $objects = null) {
		$started = microtime(true);
		$work = rtrim($work, '/');

		$result = self::read_all($work, $manifest, $seq, $key_file, $objects);
		$result['level'] = self::LEVEL_REHEARSE;
		if ($result['result'] !== self::RESULT_PASS) {
			$result['duration'] = self::elapsed($started);
			return $result;
		}
		$seq  = (int)$result['seq'];
		$plan = BackupChain::restore_plan($manifest, $seq);
		$index_path = empty($plan['objects']['name']) ? '' : $work . '/' . $plan['objects']['name'];

		// A sampled object whose bytes are not the ones the index records
		// fails now, before the tree is replayed and the dump loaded: the
		// answer needs neither, and both take the time.
		$sample_bytes = self::check_sample_bytes($index_path, $objects);
		if ($sample_bytes !== '') {
			return self::failed($result, $sample_bytes, $started);
		}

		$root = trim((string)$project) !== '' ? basename(trim((string)$project)) : (string)($result['archive_root'] ?? '');
		if ($root === '') {
			return self::failed($result, 'the files archive lists no top-level directory to replay into', $started);
		}

		// ── The tree ────────────────────────────────────────────────────
		$scratch = $work . '/scratch';
		$target  = $scratch . '/' . $root;
		self::remove_tree($scratch);
		if (!@mkdir($scratch, 0700, true)) {
			return self::failed($result, 'could not make the scratch directory at ' . $scratch, $started);
		}

		$tools = rtrim(PathHelper::getSiteRoot(), '/') . '/maintenance_scripts/sysadmin_tools';
		$cmd = 'bash ' . escapeshellarg($tools . '/restore_chain.sh')
			. ' ' . escapeshellarg($root)
			. ' --artifacts ' . escapeshellarg($work)
			. ' --key-file ' . escapeshellarg($key_file)
			. ' --seq ' . (int)$seq
			. ' --target-dir ' . escapeshellarg($target)
			. ' --skip-database --skip-reconcile --force';
		$run = self::run_command($cmd, array());
		if ($run['rc'] !== 0 || strpos($run['output'], 'RESTORE_OK') === false) {
			self::remove_tree($scratch);
			return self::failed_or_full($result, 'replaying the files into scratch failed: ' . self::said($run['output']), $run['output'], $started);
		}

		$counted = self::count_tree($target);
		$result['files'] = $counted['files'];
		$result['restored_bytes'] = $counted['bytes'];
		self::remove_tree($scratch);

		// ── The database ────────────────────────────────────────────────
		if (!empty($plan['database']) && $plan['database']['kind'] !== 'db') {
			return self::failed($result, 'this build cannot rehearse a physical database backup (pgdata); '
				. 'level 2 reads it', $started);
		}
		$dump = $plan['database']['artifacts'][0] ?? null;
		if (empty($dump['name'])) {
			// A files-only run has no dump to load; the rehearsal is the tree,
			// and the sample is opened with nothing to compare it to.
			$sample = self::open_sample($work, $index_path, $objects, null);
			if (!$sample['ok']) {
				return self::failed($result, $sample['error'], $started);
			}
			$result['objects_sampled'] = $sample['sampled'];
			$result['tables'] = 0;
			$result['rows']   = array();
			$result['result'] = self::RESULT_PASS;
			$result['duration'] = self::elapsed($started);
			return $result;
		}

		return self::rehearse_database($result, $work, $work . '/' . $dump['name'], $key_file, $db,
			self::throwaway_db_name((string)($manifest['slug'] ?? 'site')), $index_path, $objects, $started);
	}

	/**
	 * The database half of a rehearsal, the same for a chain's dump and a
	 * standalone backup's: load $dump_path into a throwaway database, count what
	 * came back, open the staged sample against its rows, and drop it.
	 *
	 * @return array $result, finished
	 */
	private static function rehearse_database(array $result, $work, $dump_path, $key_file, array $db, $db_name,
	                                          $index_path, ?array $objects, $started) {
		$tools = rtrim(PathHelper::getSiteRoot(), '/') . '/maintenance_scripts/sysadmin_tools';
		$result['db_name'] = $db_name;
		try {
			$admin = self::connect($db, (string)($db['connect_db'] ?? 'postgres'));
			$admin->exec('DROP DATABASE IF EXISTS ' . self::quote_ident($db_name));
			$admin->exec('CREATE DATABASE ' . self::quote_ident($db_name) . ' TEMPLATE template0');
			$admin = null;
		} catch (\Throwable $e) {
			$result['result']   = self::RESULT_SKIPPED;
			$result['reason']   = 'createdb';
			$result['duration'] = self::elapsed($started);
			return $result;
		}

		try {
			$cmd = 'bash ' . escapeshellarg($tools . '/restore_database.sh')
				. ' ' . escapeshellarg($db_name)
				. ' ' . escapeshellarg($dump_path)
				. ' --non-interactive'
				. ' --key-file ' . escapeshellarg($key_file)
				. ' --db-user ' . escapeshellarg((string)($db['user'] ?? 'postgres'));
			$env = array('PGPASSWORD' => (string)($db['password'] ?? ''));
			if (!empty($db['host'])) { $env['PGHOST'] = (string)$db['host']; }
			if (!empty($db['port'])) { $env['PGPORT'] = (string)$db['port']; }
			$run = self::run_command($cmd, $env);
			if ($run['rc'] !== 0 || !preg_match('/^RESTORE_OK$/m', $run['output'])) {
				$marker = preg_match('/^([A-Z_]+)$/m', $run['output'], $m) ? $m[1] : 'no marker';
				return self::failed_or_full($result, 'loading the database dump failed (' . $marker . '): '
					. self::said($run['output']), $run['output'], $started);
			}

			$counts = self::count_database($db, $db_name);
			$result['tables'] = $counts['tables'];
			$result['rows']   = $counts['rows'];

			// The sample, against the rows the dump brought back: the one
			// check that ties an object in backup storage to the file the site
			// would serve.
			$sample = self::open_sample($work, $index_path, $objects, self::connect($db, $db_name));
			if (!$sample['ok']) {
				return self::failed($result, $sample['error'], $started);
			}
			$result['objects_sampled'] = $sample['sampled'];
		} catch (\Throwable $e) {
			return self::failed($result, 'counting the rehearsed database failed: ' . $e->getMessage(), $started);
		} finally {
			self::drop_database($db, $db_name);
		}

		$result['result']   = self::RESULT_PASS;
		$result['duration'] = self::elapsed($started);
		return $result;
	}

	// ------------------------------------------------- a standalone backup

	/**
	 * Bring one standalone backup from backup storage into $work, ready for
	 * read_standalone() or rehearse_standalone(): its key file, opened with this
	 * machine's own key; its offloaded-files index; and only then, when the disk
	 * holds what the level needs, the archive itself; last the offloaded files
	 * the request links.
	 *
	 * The index is fetched when anything says there is one: a link, the key
	 * file, or this machine's own upload ledger. One that is needed and was not
	 * linked is a failure that says so.
	 *
	 * @param callable|null $progress fn('fetching'|'already staged', $name) before each file
	 * @return array ['skip' => array|null, 'key_file' => string, 'objects' => array|null]; a skip is a
	 *               finished result (too little disk), and then nothing more was fetched
	 * @throws BackupStagingException|BackupObjectsException
	 */
	public static function stage_standalone($profile, $work, $archive, $level, array $artifact_urls, array $envelope_urls,
	                                        array $object_urls, ?callable $progress = null) {
		$work = rtrim($work, '/');
		$key = BackupStaging::open_standalone_key($profile, $work, $archive, $artifact_urls, $progress);

		$index_name = BackupNaming::index_for_archive($archive);
		$recorded   = BackupLedger::lookup($profile, $index_name);
		$index = null;
		if (isset($artifact_urls[$index_name]) || !empty($key['envelope']['index']) || $recorded !== null) {
			BackupStaging::fetch_standalone($profile, $work, $archive, array($index_name), $artifact_urls, $progress);
			$index = BackupObjects::read_index_file($work . '/' . $index_name);
		} elseif ($object_urls) {
			throw new BackupStagingException('the request links offloaded files, but ' . $archive . ' carries no index of them',
				BackupStagingException::MALFORMED);
		}

		$archived = BackupLedger::lookup($profile, $archive);
		$skip = self::standalone_disk_check($archive, (int)($archived['bytes'] ?? 0), (int)($recorded['bytes'] ?? 0), $level, $work, null,
			$index === null ? 0 : self::sample_bytes($index, array_keys($object_urls)));
		if ($skip !== null) {
			return array('skip' => $skip, 'key_file' => $key['key_file'], 'objects' => null);
		}

		BackupStaging::fetch_standalone($profile, $work, $archive, array($archive), $artifact_urls, $progress);
		$objects = ($index === null) ? null
			: BackupStaging::fetch_objects($work, $index, $envelope_urls, $object_urls, $progress);
		return array('skip' => null, 'key_file' => $key['key_file'], 'objects' => $objects);
	}

	/**
	 * Level 2 for a standalone backup in $work: the archive, its key file and
	 * its index when it has one.
	 *
	 * The archive and the index are checked against the key file's tamper tag
	 * before a byte is decrypted. A key from before tags owes none, and the
	 * upload ledger's hash, checked when the file was fetched, stands for it.
	 * An index the key file names and nobody brought is a failure: without it
	 * the backup's offloaded files cannot be found again.
	 *
	 * A database-only archive is read as a chain's dump is. A whole-site one is
	 * listed to its end and must hold the site's files and exactly one dump,
	 * which is then read to its own end: retention lets older backups go once
	 * this one is verified, so an archive with no database in it must not pass.
	 *
	 * @param array|null $objects as for read_all()
	 */
	public static function read_standalone($work, $archive, $key_file, ?array $objects = null) {
		$started = microtime(true);
		$work    = rtrim($work, '/');
		$archive = (string)$archive;
		$result  = self::blank_standalone($archive, self::LEVEL_READ);

		if (!BackupNaming::is_encrypted($archive) || strpos($archive, '/') !== false) {
			return self::failed($result, 'that is not the name of an encrypted backup archive', $started);
		}
		$path = $work . '/' . $archive;
		if (!is_file($path)) {
			return self::failed($result, 'the archive ' . $archive . ' is not here to read', $started);
		}
		if (!is_file($key_file) || !is_readable($key_file)) {
			return self::failed($result, 'the key at ' . basename((string)$key_file) . ' is not readable', $started);
		}

		$index_name = BackupNaming::index_for_archive($archive);
		$index_path = $work . '/' . $index_name;
		$has_index  = is_file($index_path);
		try {
			$envelope = BackupEnvelope::read_sidecar(BackupEnvelope::sidecar_name($path));
			BackupEnvelope::verify_archive_tag($envelope, (string)@file_get_contents($key_file), $path, $has_index ? $index_path : null);
		} catch (\Throwable $e) {
			return self::failed($result, $archive . ': ' . $e->getMessage(), $started);
		}
		if (!$has_index && !empty($envelope['index'])) {
			return self::failed($result, 'gone: ' . $index_name . ', the offloaded-files index this backup\'s key file names, '
				. 'was not brought back', $started);
		}

		$read = (BackupNaming::restore_type($archive) === 'project')
			? self::read_site_archive($path, $key_file) : self::read_dump($path, $key_file);
		if (!$read['ok']) {
			return self::failed($result, $archive . ': ' . $read['error'], $started);
		}
		$result['artifacts'] = 1;
		$result['bytes']     = (int)@filesize($path);
		$result['files']     = (int)($read['files'] ?? 0);

		if ($has_index) {
			$index = self::read_index($index_path);
			if (!$index['ok']) {
				return self::failed($result, $index_name . ': ' . $index['error'], $started);
			}
			$result['artifacts']++;
			$result['bytes'] += (int)@filesize($index_path);
			if ($objects !== null) {
				$epochs = self::open_epochs($index['index'], $objects);
				if (!$epochs['ok']) {
					return self::failed($result, $epochs['error'], $started);
				}
				$result['objects']      = $epochs['count'];
				$result['object_bytes'] = $epochs['bytes'];
			}
		}

		$result['result']       = self::RESULT_PASS;
		$result['archive_root'] = (string)($read['root'] ?? '');
		$result['dump_member']  = (string)($read['dump'] ?? '');
		$result['unpacked']     = (int)($read['unpacked'] ?? 0);
		$result['duration']     = self::elapsed($started);
		return $result;
	}

	/**
	 * Level 3 for a standalone backup: level 2, then the archive is unpacked
	 * into scratch under $work, its site files are counted and removed, and the
	 * dump it held is loaded into a throwaway database, counted and dropped,
	 * with the staged sample opened against its rows. A database-only backup
	 * goes straight to the load. restore_project.sh is not used: it restores
	 * onto the live site.
	 *
	 * Free space is checked again before the unpack and before the load, with
	 * sizes nobody knows until then. Too little is a skip, never a failure.
	 *
	 * @param array $db as for rehearse(); the throwaway database is throwaway_db_name($archive)
	 * @param array|null $objects as for rehearse()
	 */
	public static function rehearse_standalone($work, $archive, $key_file, array $db, ?array $objects = null) {
		$started = microtime(true);
		$work    = rtrim($work, '/');
		$archive = (string)$archive;

		$result = self::read_standalone($work, $archive, $key_file, $objects);
		$result['level'] = self::LEVEL_REHEARSE;
		if ($result['result'] !== self::RESULT_PASS) {
			$result['duration'] = self::elapsed($started);
			return $result;
		}

		$index_path = $work . '/' . BackupNaming::index_for_archive($archive);
		if (!is_file($index_path)) { $index_path = ''; }
		$sample_bytes = self::check_sample_bytes($index_path, $objects);
		if ($sample_bytes !== '') {
			return self::failed($result, $sample_bytes, $started);
		}

		$dump  = $work . '/' . $archive;
		$inner = '';
		try {
			if (BackupNaming::restore_type($archive) === 'project') {
				$skip = self::skip_for_disk($result, $result['unpacked'], $work);
				if ($skip !== null) {
					$skip['duration'] = self::elapsed($started);
					return $skip;
				}
				$inner = $dump = $work . '/' . self::INNER_DUMP;
				$tree  = self::unpack_site_archive($work, $archive, $key_file, $result['archive_root'], $result['dump_member'], $inner);
				if (!$tree['ok']) {
					return self::failed_or_full($result, $archive . ': ' . $tree['error'], $tree['output'] ?? '', $started);
				}
				$result['files']          = $tree['files'];
				$result['restored_bytes'] = $tree['bytes'];
			}
			$skip = self::skip_for_disk($result, (int)@filesize($dump) * self::DATABASE_FACTOR, $work);
			if ($skip !== null) {
				$skip['duration'] = self::elapsed($started);
				return $skip;
			}
			return self::rehearse_database($result, $work, $dump, $key_file, $db, self::throwaway_db_name($archive),
				$index_path, $objects, $started);
		} finally {
			if ($inner !== '') { @unlink($inner); }
		}
	}

	/**
	 * The throwaway database's name: verify_<slug>_<pid>, made safe as an
	 * identifier and kept inside PostgreSQL's 63-byte limit.
	 */
	public static function throwaway_db_name($slug, $pid = null) {
		$pid  = ($pid === null) ? getmypid() : (int)$pid;
		$slug = strtolower(preg_replace('/[^A-Za-z0-9_]+/', '_', (string)$slug));
		$slug = trim($slug, '_');
		if ($slug === '') { $slug = 'site'; }
		$suffix = '_' . $pid;
		$room = 63 - strlen(self::DB_PREFIX) - strlen($suffix);
		return self::DB_PREFIX . substr($slug, 0, max(1, $room)) . $suffix;
	}

	/**
	 * Drop the throwaway database, ending anything still connected to it.
	 * Best effort and idempotent: called on the way out of every rehearsal and
	 * again from a shutdown handler.
	 */
	public static function drop_database(array $db, $db_name) {
		if ((string)$db_name === '' || strpos((string)$db_name, self::DB_PREFIX) !== 0) {
			return false;   // never drop anything a rehearsal did not name
		}
		try {
			$admin = self::connect($db, (string)($db['connect_db'] ?? 'postgres'));
			$q = $admin->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()');
			$q->execute(array($db_name));
			$admin->exec('DROP DATABASE IF EXISTS ' . self::quote_ident($db_name));
			return true;
		} catch (\Throwable $e) {
			error_log('BackupVerifier: could not drop ' . $db_name . ': ' . $e->getMessage());
			return false;
		}
	}

	// ------------------------------------------------------------- contract

	/**
	 * The result as the script prints it: one key per line, VERIFY_ prefixed.
	 * Keys that do not apply are left out, as the contract says.
	 */
	public static function format_contract(array $r) {
		$lines = array();
		$lines[] = 'VERIFY_RESULT=' . ($r['result'] ?? self::RESULT_FAIL);
		$lines[] = 'VERIFY_LEVEL=' . (int)($r['level'] ?? 0);
		$lines[] = 'VERIFY_RUN=' . (string)($r['run'] ?? '');
		$lines[] = 'VERIFY_RUN_TIME=' . (string)($r['run_time'] ?? '');
		$lines[] = 'VERIFY_ARTIFACTS=' . (int)($r['artifacts'] ?? 0);
		$lines[] = 'VERIFY_BYTES=' . (int)($r['bytes'] ?? 0);
		$lines[] = 'VERIFY_FILES=' . (int)($r['files'] ?? 0);
		$lines[] = 'VERIFY_OBJECTS=' . (int)($r['objects'] ?? 0);
		$lines[] = 'VERIFY_OBJECT_BYTES=' . (int)($r['object_bytes'] ?? 0);
		if ((int)($r['level'] ?? 0) === self::LEVEL_REHEARSE && isset($r['objects_sampled'])) {
			$lines[] = 'VERIFY_OBJECTS_SAMPLED=' . (int)$r['objects_sampled'];
		}
		if ((int)($r['level'] ?? 0) === self::LEVEL_REHEARSE && isset($r['tables'])) {
			$lines[] = 'VERIFY_TABLES=' . (int)$r['tables'];
			$rows = array();
			foreach ((array)($r['rows'] ?? array()) as $table => $n) {
				$rows[] = $table . ':' . (int)$n;
			}
			$lines[] = 'VERIFY_ROWS=' . implode(',', $rows);
		}
		$lines[] = 'VERIFY_DURATION=' . (int)($r['duration'] ?? 0);
		if (($r['result'] ?? '') !== self::RESULT_PASS) {
			$lines[] = 'VERIFY_REASON=' . str_replace(array("\r", "\n"), ' ', (string)($r['reason'] ?? ''));
		}
		if (($r['result'] ?? '') === self::RESULT_SKIPPED && ($r['reason'] ?? '') === 'disk') {
			$lines[] = 'VERIFY_NEEDS_BYTES=' . (int)($r['needs_bytes'] ?? 0);
			$lines[] = 'VERIFY_FREE_BYTES=' . (int)($r['free_bytes'] ?? 0);
		}
		return implode("\n", $lines) . "\n";
	}

	/**
	 * The contract read back from a script's stdout (or a job transcript).
	 * Returns the same array shape read_all()/rehearse() produce; keys absent
	 * from the text are absent from the array, except 'result', which is
	 * 'fail' when the text carries no VERIFY_RESULT line at all.
	 */
	public static function parse_contract($text) {
		$out = array();
		if (!preg_match_all('/^VERIFY_([A-Z_]+)=(.*)$/m', (string)$text, $all, PREG_SET_ORDER)) {
			return array('result' => self::RESULT_FAIL, 'reason' => 'the verify reported no result');
		}
		foreach ($all as $m) {
			$key = strtolower($m[1]);
			$val = trim($m[2]);
			switch ($key) {
				case 'level': case 'artifacts': case 'bytes': case 'files': case 'tables':
				case 'duration': case 'needs_bytes': case 'free_bytes':
				case 'objects': case 'object_bytes': case 'objects_sampled':
					$out[$key] = (int)$val;
					break;
				case 'rows':
					$rows = array();
					foreach (array_filter(explode(',', $val)) as $pair) {
						$bits = explode(':', $pair, 2);
						if (count($bits) === 2 && $bits[0] !== '') { $rows[$bits[0]] = (int)$bits[1]; }
					}
					$out['rows'] = $rows;
					break;
				default:
					$out[$key] = $val;
			}
		}
		if (!in_array($out['result'] ?? '', array(self::RESULT_PASS, self::RESULT_FAIL, self::RESULT_SKIPPED), true)) {
			$out['result'] = self::RESULT_FAIL;
			if (empty($out['reason'])) { $out['reason'] = 'the verify reported no result'; }
		}
		return $out;
	}

	/**
	 * The result in plain words, for a job record, a task message or a card:
	 * "Opened and read the backup of 2026-09-13 04:45 UTC: 3 archives, 717 MB,
	 * 1,842 files, 1,204 offloaded files (3.2 GB)" — and for a rehearsal,
	 * "…, 20 of them opened".
	 */
	public static function describe(array $r) {
		$level  = (int)($r['level'] ?? 0);
		$when   = self::when_words((string)($r['run_time'] ?? ''));
		$result = (string)($r['result'] ?? self::RESULT_FAIL);
		$verb   = ($level === self::LEVEL_REHEARSE) ? 'Rehearsed a restore of' : 'Opened and read';
		// A database-only archive holds no files to count. A chain's run is not
		// an archive's name, so its count is always said, a zero too.
		$no_files = (int)($r['files'] ?? 0) === 0 && BackupNaming::restore_type((string)($r['run'] ?? '')) === 'database';

		if ($result === self::RESULT_SKIPPED) {
			$reason = (string)($r['reason'] ?? '');
			if ($reason === 'disk') {
				return 'Could not verify the backup of ' . $when . ': needs '
					. BackupFetch::human((int)($r['needs_bytes'] ?? 0)) . ' free, has '
					. BackupFetch::human((int)($r['free_bytes'] ?? 0)) . '.';
			}
			if ($reason === 'createdb') {
				return 'Could not rehearse the backup of ' . $when . ': ' . ($no_files ? '' : 'the files replayed, but ')
					. 'a throwaway database could not be created on this machine.';
			}
			return 'Could not verify the backup of ' . $when . ': ' . $reason;
		}
		if ($result !== self::RESULT_PASS) {
			return 'Verification of the backup of ' . $when . ' failed: ' . (string)($r['reason'] ?? 'no reason given');
		}

		$parts = array();
		$n = (int)($r['artifacts'] ?? 0);
		$parts[] = $n . ' archive' . ($n === 1 ? '' : 's');
		$parts[] = BackupFetch::human((int)($r['bytes'] ?? 0));
		if (!$no_files) {
			$parts[] = number_format((int)($r['files'] ?? 0)) . ' files';
		}
		$objects = (int)($r['objects'] ?? 0);
		if ($objects > 0) {
			$parts[] = number_format($objects) . ' offloaded file' . ($objects === 1 ? '' : 's')
				. ' (' . BackupFetch::human((int)($r['object_bytes'] ?? 0)) . ')';
			if ($level === self::LEVEL_REHEARSE && (int)($r['objects_sampled'] ?? 0) > 0) {
				$parts[] = number_format((int)$r['objects_sampled']) . ' of them opened';
			}
		}
		if ($level === self::LEVEL_REHEARSE) {
			$parts[] = number_format((int)($r['tables'] ?? 0)) . ' tables';
			$rows = (array)($r['rows'] ?? array());
			if (isset($rows['usr_users'])) {
				$parts[] = number_format((int)$rows['usr_users']) . ' users';
			}
		}
		return $verb . ' the backup of ' . $when . ': ' . implode(', ', $parts) . '.';
	}

	/**
	 * Whether a verify message records an attempt that proved nothing either
	 * way — a skip, or a request refused before anything was read — as
	 * describe() and note_history() word one. The plane and the site both
	 * keep such a message beside the last real result, which stands.
	 */
	public static function is_attempt_message($message) {
		return strpos((string)$message, 'Could not ') === 0;
	}

	/**
	 * Stamp a result on this machine's own history row for the run, if it
	 * has one. The node's history is the authority for "verified".
	 *
	 * A pass or a failure stamps the time, the level, the outcome and the
	 * message. A skip stamps the MESSAGE ONLY: nothing was proven either way,
	 * so the last real result stands, and the skip's reason rides beside it
	 * where the page shows the run — a verify a person started must leave a
	 * trace whatever became of it.
	 *
	 * @return int rows stamped (0 when this machine has no row for the run)
	 */
	public static function stamp_history(array $result, $chain_id, $seq, $profile = null) {
		return self::stamp_rows(self::history_rows($chain_id, $seq, $profile), $result);
	}

	/**
	 * stamp_history() for a standalone backup: the row is found by the archive's
	 * name (standalone_rows).
	 *
	 * @return int rows stamped (0 when this machine has no row for the backup)
	 */
	public static function stamp_standalone(array $result, $archive, $profile) {
		return self::stamp_rows(self::standalone_rows($archive, $profile), $result);
	}

	/** @param BackupHistory[] $rows */
	private static function stamp_rows(array $rows, array $result) {
		$outcome = (string)($result['result'] ?? '');
		if (!in_array($outcome, array(self::RESULT_PASS, self::RESULT_FAIL, self::RESULT_SKIPPED), true)) {
			return 0;
		}
		$stamped = 0;
		foreach ($rows as $row) {
			if (empty($result['run_time'])) {
				$result['run_time'] = (string)$row->get('bkh_start_time');
			}
			if ($outcome === self::RESULT_SKIPPED) {
				$row->set('bkh_verify_message', mb_substr(self::describe($result), 0, 4000));
			} else {
				$row->set('bkh_verify_time', gmdate('Y-m-d H:i:s'));
				$row->set('bkh_verify_level', (int)($result['level'] ?? 0));
				$row->set('bkh_verify_outcome', $outcome);
				$row->set('bkh_verify_message', mb_substr(self::describe($result), 0, 4000));
			}
			$row->save();
			if ($outcome === self::RESULT_PASS) {
				self::report_to_service($row);
			}
			$stamped++;
		}
		return $stamped;
	}

	/**
	 * Tell getjoinery a site run kept in its backup storage verified: the run
	 * it opened is the one this row records. Best effort — the row here is the
	 * authority, and the next pass reports again.
	 */
	public static function report_to_service(BackupHistory $row, $client = null): bool {
		$run_id = (int)$row->get('bkh_remote_run_id');
		if ($run_id <= 0 || (string)$row->get('bkh_profile') !== BackupProfile::SITE) {
			return false;
		}
		try {
			$target = $row->stored_target();
			if ($target === null || !$target->is_service()) {
				return false;
			}
			($client ?? ServicesShelfBroker::$client_for_tests ?? new ServicesClient())->shelfVerifiedRun($run_id);
			return true;
		} catch (\Throwable $e) {
			error_log('BackupVerifier: could not tell getjoinery run ' . $run_id . ' verified: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * Record on the run's row that a verify could not start — the request was
	 * refused before anything was read. Message only, like a skip.
	 *
	 * @return int rows stamped
	 */
	public static function note_history($chain_id, $seq, $profile, $message) {
		return self::note_rows(self::history_rows($chain_id, $seq, $profile), $message);
	}

	/**
	 * note_history() for a standalone backup, on the same row stamp_standalone()
	 * would stamp.
	 *
	 * @return int rows stamped
	 */
	public static function note_standalone($archive, $profile, $message) {
		return self::note_rows(self::standalone_rows($archive, $profile), $message);
	}

	/** @param BackupHistory[] $rows */
	private static function note_rows(array $rows, $message) {
		$stamped = 0;
		foreach ($rows as $row) {
			$row->set('bkh_verify_message', mb_substr('Could not verify the backup of '
				. self::when_words((string)$row->get('bkh_start_time')) . ': ' . trim((string)$message), 0, 4000));
			$row->save();
			$stamped++;
		}
		return $stamped;
	}

	/** This machine's history row for one run of a chain: at most one. */
	private static function history_rows($chain_id, $seq, $profile = null) {
		$options = array('chain_id' => (string)$chain_id, 'bkh_chain_seq' => (int)$seq, 'deleted' => false);
		if ($profile !== null) { $options['profile'] = $profile; }
		$rows = new MultiBackupHistory($options, array('bkh_start_time' => 'DESC'), 1, 0);
		$out = array();
		foreach ($rows as $row) { $out[] = $row; }
		return $out;
	}

	/**
	 * This machine's history row for one standalone backup: the newest of the
	 * profile whose uploads name the archive, and never a chain's run. At most
	 * one. Rows from before runs carried a profile are the site's own, as
	 * MultiBackupHistory's 'profile' option has it.
	 */
	private static function standalone_rows($archive, $profile) {
		$archive = (string)$archive;
		if ($archive === '') {
			return array();
		}
		$profile = BackupProfile::normalize((string)$profile);
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT bkh_backup_history_id FROM bkh_backup_history"
			. " WHERE bkh_chain_id IS NULL AND bkh_delete_time IS NULL AND bkh_artifacts @> ?::jsonb"
			. " AND (bkh_profile = ?" . ($profile === BackupProfile::SITE ? " OR bkh_profile IS NULL" : "") . ")"
			. " ORDER BY bkh_start_time DESC NULLS LAST, bkh_backup_history_id DESC LIMIT 1");
		$q->execute(array(json_encode(array(array('name' => $archive))), $profile));
		$id = $q->fetchColumn();
		return $id ? array(new BackupHistory((int)$id, TRUE)) : array();
	}

	/** "2026-09-13 04:45 UTC" from a stored UTC time, or "an unknown time". */
	public static function when_words($utc) {
		$t = strtotime((string)$utc . ' UTC');
		return $t ? gmdate('Y-m-d H:i', $t) . ' UTC' : 'an unknown time';
	}

	// ------------------------------------------------------------ internals

	/**
	 * When the run was taken, as the manifest records it, in the platform's
	 * stored-time form (UTC, Y-m-d H:i:s). '' when the manifest does not say.
	 */
	public static function run_time(array $manifest, $seq) {
		$runs = $manifest['runs'] ?? array();
		if ($seq === null && $runs) { $seq = count($runs) - 1; }
		$time = ($seq !== null && isset($runs[$seq]['time'])) ? (string)$runs[$seq]['time'] : '';
		$t = $time !== '' ? strtotime($time) : false;
		return $t ? gmdate('Y-m-d H:i:s', $t) : '';
	}

	/**
	 * When a standalone backup was taken, in the platform's stored-time form:
	 * the UTC stamp its run put at the end of the archive's name. '' for a name
	 * that carries none.
	 */
	public static function archive_time($archive) {
		if (!preg_match('/(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})\.(?:tar|sql)\.gz(?:\.enc)?\z/', (string)$archive, $m)
				|| !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			return '';
		}
		return $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5] . ':' . $m[6];
	}

	/** A result with every counter at zero, before anything has been read. */
	private static function blank(array $manifest, $seq, $level) {
		$runs = $manifest['runs'] ?? array();
		if ($seq === null && $runs) { $seq = count($runs) - 1; }
		return self::blank_result((string)($manifest['chain_id'] ?? '') . '/' . ($seq === null ? '' : (int)$seq),
			self::run_time($manifest, $seq), ($seq === null) ? null : (int)$seq, $level);
	}

	/** blank() for a standalone backup: its run is its archive's name. */
	private static function blank_standalone($archive, $level) {
		return self::blank_result((string)$archive, self::archive_time($archive), null, $level);
	}

	private static function blank_result($run, $run_time, $seq, $level) {
		return array(
			'result'    => self::RESULT_FAIL,
			'level'     => (int)$level,
			'seq'       => $seq,
			'run'       => $run,
			'run_time'  => $run_time,
			'artifacts' => 0,
			'bytes'     => 0,
			'files'     => 0,
			'objects'   => 0,
			'object_bytes' => 0,
			'duration'  => 0,
			'reason'    => '',
		);
	}

	private static function failed(array $result, $reason, $started) {
		$result['result']   = self::RESULT_FAIL;
		$result['reason']   = (string)$reason;
		$result['duration'] = self::elapsed($started);
		return $result;
	}

	/**
	 * A step that could not be finished: a skip when its output says the disk
	 * filled, which is this machine and not the backup, else a failure. The
	 * checks for room before each step go by an estimate, so it can happen.
	 */
	private static function failed_or_full(array $result, $reason, $output, $started) {
		$result = self::failed($result, $reason, $started);
		if (stripos((string)$output, 'No space left on device') !== false) {
			$result['result'] = self::RESULT_SKIPPED;
			$result['reason'] = 'this machine ran out of disk while it was being unpacked or loaded';
		}
		return $result;
	}

	private static function elapsed($started) {
		return (int)round(microtime(true) - (float)$started);
	}

	/**
	 * Decrypt a tar archive to a pipe and list it to the end. Returns
	 * ['ok', 'error', 'entries' (directories excluded), 'root' (first
	 * entry's top segment)].
	 */
	private static function list_archive($path, $key_file) {
		$pipeline = '( set -o pipefail; '
			. 'openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 -in ' . escapeshellarg($path)
			. ' | tar -tz'
			. ' | awk \'NR==1{r=$0} !/\\/$/{n++} END{print n+0; print r}\''
			. ' ) 3< ' . escapeshellarg($key_file);
		$run = self::run_command($pipeline, array());
		if ($run['rc'] !== 0) {
			return array('ok' => false, 'error' => 'could not be decrypted and read to the end with the chain key ('
				. self::tail($run['output']) . ')', 'entries' => 0, 'root' => '');
		}
		$lines = explode("\n", trim($run['output']));
		$entries = (int)($lines[0] ?? 0);
		$first = trim((string)($lines[1] ?? ''));
		$root = $first !== '' ? explode('/', ltrim($first, './'))[0] : '';
		return array('ok' => true, 'error' => '', 'entries' => $entries, 'root' => $root);
	}

	/**
	 * Decrypt the database dump to a pipe, decompress it to the end (gunzip
	 * checks the CRC, which is what `gzip -t` checks) and look at its head:
	 * a plain dump opens with "PostgreSQL database dump"; a custom-format one
	 * with PGDMP, in which case pg_restore --list must be able to read it.
	 */
	/**
	 * Open the objects index: it is plain, so this is the gunzip and the
	 * decode, and the count of entries it names. The objects themselves are
	 * checked in backup storage and in the rehearsal, never one request at a time
	 * here.
	 */
	private static function read_index($path) {
		try {
			$index = BackupObjects::read_index_file($path);
		} catch (\Throwable $e) {
			return array('ok' => false, 'error' => $e->getMessage());
		}
		return array('ok' => true, 'entries' => count($index['objects']), 'index' => $index);
	}

	/**
	 * Level 2's proof for offloaded files: every epoch the index's stored
	 * entries name has its envelope staged, the envelope is the one minted
	 * for that epoch, and this machine's own key opens it. Returns the opened
	 * data keys by epoch (for the rehearsal's sample) with the count and
	 * bytes of the stored objects the proof covers.
	 *
	 * A missing envelope is the same failure as a missing artifact: the
	 * objects under it are in backup storage and nothing here can open them.
	 */
	private static function open_epochs(array $index, array $objects) {
		$count = 0; $bytes = 0; $epochs = array();
		foreach (BackupObjects::index_entries($index) as $e) {
			$count++;
			$bytes += (int)$e['object_bytes'];
			$epochs[(string)$e['epoch']] = ($epochs[(string)$e['epoch']] ?? 0) + 1;
		}
		$keys = array();
		ksort($epochs);
		foreach ($epochs as $epoch => $n) {
			$path = (string)($objects['envelopes'][$epoch] ?? '');
			$holds = $n . ' offloaded file' . ($n === 1 ? '' : 's');
			if ($path === '' || !is_file($path)) {
				return array('ok' => false, 'error' => 'gone: the envelope of ' . $epoch . ' is not in backup storage, so no key '
					. 'can be recovered for the ' . $holds . ' it holds');
			}
			try {
				$envelope = BackupEnvelope::read_sidecar($path);
			} catch (\Throwable $ex) {
				return array('ok' => false, 'error' => 'the envelope of ' . $epoch . ' is not readable: ' . $ex->getMessage());
			}
			$sealed_for = (string)($envelope['artifact'] ?? '');
			if ($sealed_for !== '' && $sealed_for !== (string)$epoch) {
				return array('ok' => false, 'error' => 'the envelope staged for ' . $epoch . ' was minted for '
					. $sealed_for . ' — it is not that epoch\'s, so its ' . $holds . ' cannot be opened');
			}
			try {
				$keys[(string)$epoch] = BackupEnvelope::open_as_site($envelope);
			} catch (\Throwable $ex) {
				return array('ok' => false, 'error' => 'the envelope of ' . $epoch . ' does not open with this '
					. 'machine\'s own backup key, so its ' . $holds . ' cannot be recovered here: ' . $ex->getMessage());
			}
		}
		return array('ok' => true, 'error' => '', 'keys' => $keys, 'count' => $count, 'bytes' => $bytes);
	}

	/**
	 * Each staged sample object against the run's index: named there as
	 * stored, and holding the bytes and hash it records. The reason it fails,
	 * in open_sample()'s words, or '' when every one holds or nothing is
	 * staged. A missing or unreadable index is left for open_sample() to say.
	 */
	private static function check_sample_bytes($index_path, ?array $objects) {
		$staged = ($objects !== null) ? (array)($objects['objects'] ?? array()) : array();
		if (!$staged || (string)$index_path === '') {
			return '';
		}
		try {
			$entries = BackupObjects::index_entries(BackupObjects::read_index_file($index_path));
		} catch (\Throwable $e) {
			return '';
		}
		foreach ($staged as $name => $path) {
			$name = (string)$name;
			$e = $entries[$name] ?? null;
			if ($e === null) {
				return 'the sample carries ' . $name . ', which the run\'s index does not mark stored';
			}
			try {
				BackupChain::verify_artifact((string)$path, array('bytes' => $e['object_bytes'], 'sha256' => $e['object_sha256']));
			} catch (\Throwable $ex) {
				return 'offloaded file ' . $name . ': ' . $ex->getMessage();
			}
		}
		return '';
	}

	/**
	 * Level 3's proof for offloaded files: each staged sample object is
	 * checked against the hash the index at $index_path ('' for a run with no
	 * index) records, decrypted with its epoch's key, and — when the rehearsed database has the blob's row — its
	 * plaintext compared to fbb_sha256 where the row records one, to
	 * fbb_size_bytes otherwise. One plaintext on disk at a time, removed
	 * before the next. Nothing staged means nothing sampled, and that is
	 * a pass with 0 opened, never a failure.
	 */
	private static function open_sample($work, $index_path, ?array $objects, ?PDO $pdo) {
		$staged = ($objects !== null) ? (array)($objects['objects'] ?? array()) : array();
		if (!$staged) {
			return array('ok' => true, 'error' => '', 'sampled' => 0);
		}
		if ((string)$index_path === '') {
			return array('ok' => false, 'error' => 'offloaded files were staged for a run that carries no index of them', 'sampled' => 0);
		}
		try {
			$index = BackupObjects::read_index_file($index_path);
		} catch (\Throwable $e) {
			return array('ok' => false, 'error' => $e->getMessage(), 'sampled' => 0);
		}
		$epochs = self::open_epochs($index, $objects);
		if (!$epochs['ok']) {
			return array('ok' => false, 'error' => $epochs['error'], 'sampled' => 0);
		}
		$entries = BackupObjects::index_entries($index);

		$row_of = null;
		if ($pdo !== null) {
			try {
				$row_of = $pdo->prepare('SELECT fbb_sha256, fbb_size_bytes FROM fbb_file_blobs WHERE fbb_stored_name = ?');
			} catch (\Throwable $e) {
				$row_of = null;   // a dump with no blob table: the sample still has to open
			}
		}

		$plain = rtrim($work, '/') . '/' . self::SAMPLE_PLAIN;
		$sampled = 0;
		foreach ($staged as $name => $path) {
			$name = (string)$name;
			$e = $entries[$name] ?? null;
			if ($e === null) {
				return array('ok' => false, 'error' => 'the sample carries ' . $name . ', which the run\'s index does not mark stored', 'sampled' => $sampled);
			}
			try {
				BackupChain::verify_artifact((string)$path, array('bytes' => $e['object_bytes'], 'sha256' => $e['object_sha256']));
			} catch (\Throwable $ex) {
				return array('ok' => false, 'error' => 'offloaded file ' . $name . ': ' . $ex->getMessage(), 'sampled' => $sampled);
			}
			try {
				$size = BackupObjects::decrypt_file((string)$path, $plain, $epochs['keys'][(string)$e['epoch']]);
				$hash = hash_file('sha256', $plain);
			} catch (\Throwable $ex) {
				@unlink($plain);
				return array('ok' => false, 'error' => 'offloaded file ' . $name . ' could not be decrypted with the key of '
					. $e['epoch'] . ': ' . $ex->getMessage(), 'sampled' => $sampled);
			}
			@unlink($plain);
			$sampled++;

			if ($row_of === null) { continue; }
			try {
				$row_of->execute(array($name));
				$row = $row_of->fetch(PDO::FETCH_ASSOC);
			} catch (\Throwable $ex) {
				$row_of = null;   // no blob table in this dump
				continue;
			}
			if (!$row) { continue; }   // a blob deleted between the index and the dump: nothing to compare to
			$want_hash = trim((string)($row['fbb_sha256'] ?? ''));
			if ($want_hash !== '') {
				if (!hash_equals(strtolower($want_hash), strtolower((string)$hash))) {
					return array('ok' => false, 'error' => 'offloaded file ' . $name . ' decrypts to bytes whose hash is not the '
						. 'one the rehearsed database records for it — backup storage holds a different file', 'sampled' => $sampled);
				}
			} elseif ((int)$row['fbb_size_bytes'] !== (int)$size) {
				return array('ok' => false, 'error' => 'offloaded file ' . $name . ' decrypts to ' . (int)$size
					. ' bytes where the rehearsed database records ' . (int)$row['fbb_size_bytes'], 'sampled' => $sampled);
			}
		}
		return array('ok' => true, 'error' => '', 'sampled' => $sampled);
	}

	private static function read_dump($path, $key_file) {
		$head = tempnam(sys_get_temp_dir(), 'jy_verify_head_');
		@chmod($head, 0600);
		$pipeline = '( set -o pipefail; '
			. 'openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 -in ' . escapeshellarg($path)
			. ' | gunzip -c'
			. ' | ' . self::ends_stage($head)
			. ' ) 3< ' . escapeshellarg($key_file);
		$run = self::run_command($pipeline, array());
		$sample = (string)@file_get_contents($head);
		@unlink($head);
		if ($run['rc'] !== 0) {
			return array('ok' => false, 'error' => 'could not be decrypted and decompressed to the end with its key ('
				. self::tail($run['output']) . ')');
		}
		$custom = (strpos($sample, 'PGDMP') === 0);
		if (!$custom && strpos($sample, 'PostgreSQL database dump') === false) {
			return array('ok' => false, 'error' => 'decrypts and decompresses, but does not look like a PostgreSQL dump');
		}
		if (!$custom && !self::dump_is_complete($sample)) {
			return array('ok' => false, 'error' => 'decrypts and decompresses, but stops before the line a PostgreSQL dump ends with, so rows or tables are missing');
		}
		if ($custom) {
			$pipeline = '( set -o pipefail; '
				. 'openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:3 -in ' . escapeshellarg($path)
				. ' | gunzip -c | pg_restore --list > /dev/null'
				. ' ) 3< ' . escapeshellarg($key_file);
			$run = self::run_command($pipeline, array());
			if ($run['rc'] !== 0) {
				return array('ok' => false, 'error' => 'is a custom-format dump pg_restore cannot list ('
					. self::tail($run['output']) . ')');
			}
		}
		return array('ok' => true, 'error' => '');
	}

	/**
	 * The last stage of a dump's pipe: its first and its last bytes into $file,
	 * and everything between them read. It reads to the end, because a stage
	 * that stopped after the first bytes would end the others with a broken pipe.
	 */
	private static function ends_stage($file) {
		return '{ head -c ' . (int)self::DUMP_HEAD_BYTES . '; rc=$?; tail -c ' . (int)self::DUMP_TAIL_BYTES . ' && exit $rc; } > '
			. escapeshellarg($file);
	}

	/**
	 * Whether a plain dump goes on to the line pg_dump writes when it is done. One
	 * that stopped part way can be compressed and sealed whole, and psql loads
	 * what there is of it without a complaint. A row cannot pass for the line:
	 * a line break inside a value is written as \n.
	 */
	private static function dump_is_complete($ends) {
		return preg_match('/^-- PostgreSQL database dump complete$/m', substr((string)$ends, -self::DUMP_TAIL_BYTES)) === 1;
	}

	// -------------------------------------------- inside a whole-site archive

	/** Openssl reading $path (or, with '', its input) with the key on descriptor $fd, as every backup here is encrypted. */
	private static function decrypt_stage($path, $key_file, $fd) {
		return 'openssl enc -aes-256-cbc -d -pbkdf2 -pass fd:' . (int)$fd
			. ($path === '' ? '' : ' -in ' . escapeshellarg($path))
			. ' ' . (int)$fd . '< ' . escapeshellarg($key_file);
	}

	/**
	 * Run a pipe and answer for every stage of it. $stages is command => what
	 * it does, in order. A pipe's own status is its last command's, and pipefail
	 * says that one failed but not which; this reads each one's.
	 *
	 * @return array ['error' => '' when every stage ended well, 'output' => string]
	 */
	private static function run_stages(array $stages, array $env = array()) {
		$run = self::run_command(implode(' | ', array_keys($stages))
			. '; s=("${PIPESTATUS[@]}"); echo "STAGES ${s[*]}"', $env);
		// The first such line is the one written here: what a stage printed on
		// the way out of the pipe carries no line of an archive's own making,
		// and what they said on stderr comes after it.
		$said = preg_match('/^STAGES ([0-9 ]+)$/m', $run['output'], $m) ? explode(' ', $m[1]) : array();
		if (count($said) !== count($stages)) {
			return array('error' => 'reading it was stopped before it ended', 'output' => $run['output']);
		}
		$failed = array();
		foreach (array_values($stages) as $i => $what) {
			if ($said[$i] !== '0') { $failed[] = $what . ' failed (exit ' . (int)$said[$i] . ')'; }
		}
		if (!$failed) {
			return array('error' => '', 'output' => $run['output']);
		}
		$why = self::said($run['output'], 6, '');
		return array('error' => implode(', ', $failed) . ($why === '' ? '' : ': ' . $why), 'output' => $run['output']);
	}

	/**
	 * Level 2 for a whole-site archive: list it to its end, hold it to the
	 * layout a restore reads, and read the dump inside it to that one's end.
	 *
	 * The layout is backup_project.sh's: one top folder with the site under
	 * project_files/ and one encrypted dump directly in it. The top folder's
	 * name comes from the listing, never from the archive's file name: a renamed
	 * archive is still that backup.
	 *
	 * Member names are the archive's own and may hold anything. tar writes them
	 * escaped, one to a line, so none can pass for two; the two that are used
	 * again are turned back to their exact bytes here.
	 *
	 * @return array ['ok', 'error', 'files' (entries under project_files/, directories excluded),
	 *               'root', 'dump' (the dump's name in it), 'unpacked' (bytes)]
	 */
	private static function read_site_archive($path, $key_file) {
		$awk = '{ i = index($0, "/"); top = i ? substr($0, 1, i - 1) : ($0 "") }'
			. ' NR == 1 { first = top }'
			. ' top != first { more = 1 }'
			. ' !i || /\/$/ { next }'
			. ' { rest = substr($0, i + 1) }'
			. ' index(rest, "project_files/") == 1 { files++; next }'
			. ' index(rest, "/") { next }'
			. ' rest == "NO_DATABASE.txt" { none = 1 }'
			. ' rest ~ /\.sql(\.gz(\.enc)?)?$/ { dumps++; dump = rest }'
			. ' END { print "FILES " files + 0; print "MORE " more + 0; print "NONE " none + 0;'
			. ' print "DUMPS " dumps + 0; print "TOP " first; print "DUMP " dump }';
		$run = self::run_stages(array(
			self::decrypt_stage($path, $key_file, 3) => 'decrypting it',
			'LC_ALL=C tar -tz --totals --quoting-style=escape' => 'listing it',
			'LC_ALL=C awk ' . escapeshellarg($awk) => 'counting what it holds',
		));
		if ($run['error'] !== '') {
			return array('ok' => false, 'error' => 'could not be decrypted and listed to its end with its key (' . $run['error'] . ')');
		}
		$found = array();
		foreach (array('FILES', 'MORE', 'NONE', 'DUMPS', 'TOP', 'DUMP') as $what) {
			$found[$what] = preg_match('/^' . $what . ' (.*)$/m', $run['output'], $m) ? $m[1] : '';
		}
		$root = stripcslashes($found['TOP']);
		$dump = stripcslashes($found['DUMP']);

		$error = '';
		if (in_array($root, array('', '.', '..'), true) || (int)$found['MORE'] > 0) {
			$error = 'is not laid out as a backup of a site: everything in one is under a single folder';
		} elseif ((int)$found['FILES'] === 0) {
			$error = 'holds no site files (nothing under project_files/)';
		} elseif ((int)$found['DUMPS'] === 0) {
			$error = 'holds no database dump, so it cannot bring the site back'
				. ((int)$found['NONE'] > 0 ? ' (its NO_DATABASE.txt says no database was found when it was made)' : '');
		} elseif ((int)$found['DUMPS'] > 1) {
			$error = 'holds ' . (int)$found['DUMPS'] . ' database dumps, and a backup of a site holds one';
		} elseif (substr($dump, -11) !== '.sql.gz.enc') {
			$error = 'holds a database dump that is not encrypted, and a backup\'s is';
		}
		if ($error !== '') {
			return array('ok' => false, 'error' => $error);
		}

		$read = self::read_inner_dump($path, $key_file, $root . '/' . $dump);
		if (!$read['ok']) {
			return $read;
		}
		return array('ok' => true, 'error' => '', 'files' => (int)$found['FILES'], 'root' => $root, 'dump' => $dump,
			'unpacked' => preg_match('/^Total bytes read: (\d+)/m', $run['output'], $m) ? (int)$m[1] : 0);
	}

	/**
	 * Read the dump inside a whole-site archive to its end, without putting it
	 * on disk: the archive is read again and only that member passed on.
	 *
	 * The key is opened twice, on two descriptors: two programs reading one
	 * share its position, and the second would get an empty key. The last stage
	 * reads to the end, because one that stopped after the dump's first bytes
	 * would end the others with a broken pipe.
	 *
	 * The member's name reaches tar in its environment, not in the command, so
	 * no shell ever reads it. -- keeps tar from taking it for an option, and
	 * --no-unquote from reading escapes in it; tar reads no pattern in one
	 * unless told to.
	 */
	private static function read_inner_dump($path, $key_file, $member) {
		$head = tempnam(sys_get_temp_dir(), 'jy_verify_head_');
		@chmod($head, 0600);
		$run = self::run_stages(array(
			self::decrypt_stage($path, $key_file, 3) => 'decrypting the archive',
			'LC_ALL=C tar -xzO --no-unquote -- "$JY_MEMBER"' => 'taking the dump out of it',
			self::decrypt_stage('', $key_file, 4) => 'decrypting the dump',
			'gunzip -c' => 'decompressing the dump',
			self::ends_stage($head) => 'reading the dump to its end',
		), array('JY_MEMBER' => (string)$member));
		$sample = (string)@file_get_contents($head);
		@unlink($head);
		if ($run['error'] !== '') {
			return array('ok' => false, 'error' => 'the database dump inside it could not be read to its end (' . $run['error'] . ')');
		}
		if (strpos($sample, 'PostgreSQL database dump') === false) {
			return array('ok' => false, 'error' => 'the database dump inside it decrypts and decompresses, but does not look like a PostgreSQL dump');
		}
		if (!self::dump_is_complete($sample)) {
			return array('ok' => false, 'error' => 'the database dump inside it stops before the line a PostgreSQL dump ends with, so rows or tables are missing');
		}
		return array('ok' => true, 'error' => '');
	}

	/**
	 * Unpack a whole-site archive into $work/scratch, count the site's files,
	 * move the dump out to $inner, and remove the rest: the load needs the room.
	 *
	 * @return array ['ok', 'error', 'files', 'bytes'], and 'output' (what tar said) where the unpacking failed
	 */
	private static function unpack_site_archive($work, $archive, $key_file, $root, $dump, $inner) {
		$scratch = $work . '/scratch';
		self::remove_tree($scratch);
		if (!@mkdir($scratch, 0700, true)) {
			return array('ok' => false, 'error' => 'could not make the scratch directory at ' . $scratch);
		}
		try {
			$run = self::run_stages(array(
				self::decrypt_stage($work . '/' . $archive, $key_file, 3) => 'decrypting it',
				'LC_ALL=C tar -xz --no-same-owner -C ' . escapeshellarg($scratch) => 'unpacking it',
			));
			if ($run['error'] !== '') {
				return array('ok' => false, 'error' => 'could not be unpacked into scratch (' . $run['error'] . ')', 'output' => $run['output']);
			}
			$tree = self::count_tree($scratch . '/' . $root . '/project_files');
			if ($tree['files'] === 0) {
				return array('ok' => false, 'error' => 'unpacked to no site files');
			}
			$from = $scratch . '/' . $root . '/' . $dump;
			if (is_link($from) || !is_file($from) || !@rename($from, $inner)) {
				return array('ok' => false, 'error' => 'unpacked, but its database dump did not come out as a file');
			}
			return array('ok' => true, 'error' => '') + $tree;
		} catch (\Throwable $e) {
			return array('ok' => false, 'error' => 'unpacked, but the files could not be counted: ' . $e->getMessage());
		} finally {
			self::remove_tree($scratch);
		}
	}

	/**
	 * Run one bash command with an environment of its own, output combined
	 * (stdout, then stderr). The environment is how a password reaches a
	 * child: it is not in argv, so it is not in `ps`.
	 *
	 * stderr goes to a file of its own rather than a second pipe. Two pipes
	 * read one after the other deadlock as soon as the child fills the one
	 * not being read: restore_database.sh writes every command tag to stderr,
	 * so a rehearsal with a chatty dump would hang against a full 64 KB pipe
	 * until the agent's timeout killed it — and a kill skips the shutdown
	 * handler that drops the throwaway database.
	 *
	 * Public so the test can prove that against a deliberately chatty child.
	 */
	public static function run_command($cmd, array $env) {
		$err_file = tempnam(sys_get_temp_dir(), 'jy_verify_err_');
		@chmod($err_file, 0600);
		$descriptors = array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', $err_file, 'w'));
		$full_env = array_merge(self::inherited_env(), $env);
		$proc = @proc_open('bash -c ' . escapeshellarg($cmd), $descriptors, $pipes, null, $full_env);
		if (!is_resource($proc)) {
			@unlink($err_file);
			return array('rc' => 127, 'output' => 'could not start bash');
		}
		$out = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		$rc = proc_close($proc);
		$err = (string)@file_get_contents($err_file);
		@unlink($err_file);
		return array('rc' => (int)$rc, 'output' => rtrim((string)$out . "\n" . $err));
	}

	/** The environment a child inherits: PATH and the locale, nothing secret. */
	private static function inherited_env() {
		$keep = array();
		foreach (array('PATH', 'LANG', 'LC_ALL', 'HOME', 'TMPDIR') as $k) {
			$v = getenv($k);
			if ($v !== false) { $keep[$k] = $v; }
		}
		if (!isset($keep['PATH'])) {
			$keep['PATH'] = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
		}
		return $keep;
	}

	private static function connect(array $db, $dbname) {
		$dsn = 'pgsql:host=' . (string)($db['host'] ?? 'localhost')
			. ' port=' . (int)($db['port'] ?? 5432)
			. ' dbname=' . $dbname;
		$pdo = new PDO($dsn, (string)($db['user'] ?? 'postgres'), (string)($db['password'] ?? ''));
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		return $pdo;
	}

	private static function quote_ident($name) {
		return '"' . str_replace('"', '""', (string)$name) . '"';
	}

	/** Table and row counts from the rehearsed database. */
	private static function count_database(array $db, $db_name) {
		$pdo = self::connect($db, $db_name);
		$tables = (int)$pdo->query(
			"SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public'")->fetchColumn();

		$names = array();
		$largest = $pdo->query(
			"SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace"
			. " WHERE n.nspname = 'public' AND c.relkind = 'r'"
			. " ORDER BY pg_total_relation_size(c.oid) DESC LIMIT " . (int)self::LARGEST_TABLES)
			->fetchAll(PDO::FETCH_COLUMN);
		$exists = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = ?");
		foreach (self::NAMED_TABLES as $t) {
			$exists->execute(array($t));
			if ($exists->fetchColumn()) { $names[] = $t; }
		}
		foreach ($largest as $t) {
			if (!in_array($t, $names, true)) { $names[] = $t; }
		}

		$rows = array();
		foreach ($names as $t) {
			$rows[$t] = (int)$pdo->query('SELECT count(*) FROM ' . self::quote_ident($t))->fetchColumn();
		}
		$pdo = null;
		return array('tables' => $tables, 'rows' => $rows);
	}

	/** Files and bytes under a directory. */
	private static function count_tree($dir) {
		$files = 0; $bytes = 0;
		if (!is_dir($dir)) {
			return array('files' => 0, 'bytes' => 0);
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::SELF_FIRST);
		foreach ($it as $entry) {
			if ($entry->isFile() && !$entry->isLink()) {
				$files++;
				$bytes += (int)$entry->getSize();
			}
		}
		return array('files' => $files, 'bytes' => $bytes);
	}

	/**
	 * Remove a directory and everything under it, whatever modes the replayed
	 * tree carried. Best effort, then `rm -rf` for anything left.
	 */
	public static function remove_tree($dir) {
		if ((string)$dir === '' || !is_dir($dir) || is_link($dir)) { return; }
		try {
			// Two passes. A replayed tree can carry directories without write
			// permission, and a file cannot be unlinked from one of those — so
			// every directory is made writable on the way down before anything
			// is removed on the way up.
			@chmod($dir, 0700);
			$down = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::SELF_FIRST);
			foreach ($down as $entry) {
				if ($entry->isDir() && !$entry->isLink()) { @chmod($entry->getPathname(), 0700); }
			}
			$up = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST);
			foreach ($up as $entry) {
				$p = $entry->getPathname();
				if ($entry->isDir() && !$entry->isLink()) { @rmdir($p); } else { @unlink($p); }
			}
		} catch (\Throwable $e) {
			// fall through to rm -rf
		}
		@rmdir($dir);
		if (is_dir($dir)) {
			@exec('rm -rf ' . escapeshellarg($dir) . ' 2>/dev/null');
		}
	}

	/**
	 * What a failed restore said, for a reason that leaves this server: its
	 * own marker lines, the tools' own complaints, and each database error
	 * reduced to its kind. A restore's output also holds the rows that would
	 * not load and the names of the files that would not unpack, and those
	 * stay here. $nothing is the answer when no line of it may leave.
	 */
	public static function said($output, $lines = 6, $nothing = 'the restore named no reason') {
		$kept = array();
		foreach (explode("\n", (string)$output) as $line) {
			$line = trim($line);
			if (preg_match('/^[A-Z][A-Z_]{3,}$/', $line)) {
				$kept[] = $line;
			} elseif (preg_match('/^(?:gzip|gunzip): stdin: [a-z -]+$/', $line) || preg_match('/^tar: [A-Za-z ]+$/', $line)
					|| preg_match('/^bad decrypt$/', $line)) {
				$kept[] = $line;
			} elseif (preg_match('/\bERROR:\s+([^:(]+)/', $line, $m)) {
				// "duplicate key value violates unique constraint "x"", and
				// not the value after a colon or the (column)=(value) after it.
				$kept[] = 'ERROR: ' . trim($m[1]);
			}
		}
		$kept = array_slice(array_values(array_unique($kept)), -$lines);
		return $kept ? implode(' | ', $kept) : $nothing;
	}

	private static function tail($output, $lines = 6) {
		$parts = array_slice(explode("\n", trim((string)$output)), -$lines);
		return trim(implode(' | ', array_map('trim', $parts)));
	}

}
