<?php
/**
 * BackupObjectRestore — bringing offloaded files home from backup storage.
 *
 * A backup's archives carry no offloaded file: every blob whose bytes live in
 * the file bucket is in backup storage once, encrypted under an epoch key, and a
 * run's index names each with its encrypted size and hash
 * (BackupObjects). After the archives and the database are back, this puts the
 * files back where the site expects them — but only the ones the file bucket
 * cannot serve (`missing`, the default), or every one of them (`all`, a site
 * leaving its bucket).
 *
 * The bytes come from one of two sources and are treated the same way: a tree
 * an operator downloaded with the site's own credential
 * (restore_chain.sh --objects DIR, the objects/{epoch}/ layout backup storage uses), or a
 * page of presigned links a management node signed (utils/restore_objects.php
 * as the restore_objects primitive). Either way an object is checked against
 * the index before it is decrypted, decrypted to the placement the storage
 * profile computes, checked against the blob's own row (size, and hash where
 * the row records one), and only then is the row set to local. Variants are
 * left to on-demand resize().
 *
 * What this never does: overwrite a file already at the placement, delete
 * anything in any bucket, or touch a row whose bytes it did not just place. A
 * file already on disk is adopted — the row is set to local — only when it
 * matches its record. That is what makes the restore repeatable: a run that
 * stops half way is finished by running it again.
 *
 * A file that cannot be brought home does not stop the rest: it is counted,
 * the first few are named with their reasons, and the run ends as failed. A
 * run gives up only when GIVE_UP_AFTER files in a row fail, which says the
 * cause is not the files. A file whose epoch has no key fails like any other,
 * and such files are taken last, so they never keep one that can be opened
 * from being tried. Which names failed, and which epochs had no key, is
 * remembered beside the backups, so the next survey names the files not yet
 * tried first and those of a keyless epoch last.
 *
 * The survey is the read-only half: which names would be brought home, from
 * which epochs. A dry run prints it; a management node's first job asks the
 * node for it and signs a page of links per answer, driving the loop from its
 * side (specs/implemented/backup_offloaded_files.md § Restore). The survey's list is
 * capped so it always fits the agent's output; a truncated one says so and
 * the plane surveys again once the pages are done.
 *
 * Nothing here prints a key or a credential. Every function is pure over what
 * it is handed; the two test hooks stand in for the file bucket and the
 * placement so a suite can run against scratch.
 *
 * @version 1.5 - survey() takes which epochs a key was just had for, so files that can be opened are named before all
 *                that cannot, on the first survey too and across every page signed from it
 * @version 1.4 - a file with no key counts towards giving up, and is tried after every file that has one: a run of such
 *               files ends the loop at its first page, not after every page has failed whole
 * @version 1.3 - one bad file, or one epoch with no key, no longer ends the run: failures are counted and named, and the
 *               next survey starts with the files not yet tried
 * @version 1.2 - a file placed with nothing to compare but its size is counted (size_only): its row keeps no hash
 *               and its index entry none; bring() reports it, restore() counts it, the contract and describe() say it
 * @version 1.1.1 - row_for() walks StorageProfileRegistry::present(): a never-installed plugin's profile has no table
 * @version 1.1.0 - a stored object is restored by the row its profile names for it (backupRow()), so offloaded
 *                  mail comes home as offloaded files do; whether the store still serves it is asked of the
 *                  store the row records (specs/storage_targets.md WP6)
 * @version 1.0.2 - one file store: placement() and served() resolve it with no visibility
 * @version 1.0.1 - a survey's list is capped by bytes as well as by count (a name can be 255 bytes,
 *                  and the agent drops the middle of output past 64 KiB); in missing mode a row the
 *                  file bucket serves is left alone even when a copy is on disk
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
require_once(PathHelper::getIncludePath('includes/BackupStaging.php'));
require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
require_once(PathHelper::getIncludePath('includes/BackupEnvelope.php'));
require_once(PathHelper::getIncludePath('includes/BackupFetch.php'));

class BackupObjectRestoreException extends Exception {

	/** Exit status for a request that could not be understood. */
	const MALFORMED = 2;

	/** Exit status for a transfer, key, integrity or placement failure. */
	const FAILED = 1;

	public function __construct($message, $code = self::FAILED) {
		parent::__construct($message, (int)$code);
	}
}

class BackupObjectRestore {

	/** Bring home only what the file bucket cannot serve. */
	const MODE_MISSING = 'missing';

	/** Bring every offloaded file home. */
	const MODE_ALL = 'all';

	const RESULT_OK   = 'ok';
	const RESULT_FAIL = 'fail';

	/**
	 * The most names one survey reports, and the most bytes the list may
	 * run to. The agent keeps 64 KiB of a script's output and drops the
	 * middle of anything longer, so the list must fit whole by construction:
	 * a name can be 255 bytes, and a thousand of those would not. A survey
	 * with more to say sets `more`, and is asked again once the pages it
	 * named are done.
	 */
	const SURVEY_MAX_NAMES = 1000;
	const SURVEY_MAX_BYTES = 32768;

	/** The most objects one page brings home (BackupStaging::MAX_OBJECT_LINKS). */
	const PAGE_MAX = BackupStaging::MAX_OBJECT_LINKS;

	/** The most epochs one request carries the envelope links of. */
	const MAX_EPOCHS = 64;

	/** How many of the files that did not come home a result names. */
	const FAILED_NAMED = 5;

	/**
	 * This many files failing one after the other ends the run: storage that
	 * does not answer, a disk that is full or a key that cannot be had fails
	 * every file the same way, each after its own wait or on its own page.
	 */
	const GIVE_UP_AFTER = 20;

	/** Beside the backups: name => when it last failed to come home, and epoch => when it last had no key. */
	const FAILED_FILE = '.jy_restore_failed.json';

	/** How long to wait on a row the offload tick is holding, per object. */
	const ROW_LOCK_TRIES = 5;

	/**
	 * Test seams. 'store' => fn(): ?CloudStorageDriver, the file bucket a
	 * row is served from; 'placement' => fn(array $row): string,
	 * where its object belongs on disk; 'failed_file' => string, in place of
	 * FAILED_FILE. Production leaves all unset.
	 */
	public static $test_hooks = array();

	// -------------------------------------------------------------- request

	public static function is_mode($mode) {
		return in_array((string)$mode, array(self::MODE_MISSING, self::MODE_ALL), true);
	}

	/**
	 * The request a management node sends (the restore_objects primitive):
	 * the run by chain and number, the index by link, the mode, and — on a
	 * page job — the objects to bring home, with the envelopes of the epochs
	 * they are sealed under. No key and no credential; anything unrecognised
	 * is refused.
	 *
	 * @return array ['chain_id','profile','seq','mode','index_url','epoch_envelope_urls','object_urls']
	 * @throws BackupObjectRestoreException code MALFORMED
	 */
	public static function parse_link_request($config) {
		if (!is_array($config)) {
			throw new BackupObjectRestoreException('this run needs its configuration as JSON on stdin', BackupObjectRestoreException::MALFORMED);
		}
		$accepted = array('chain_id', 'profile', 'seq', 'mode', 'index_url', 'epoch_envelope_urls', 'object_urls');
		$unknown = array_diff(array_keys($config), $accepted);
		if ($unknown) {
			sort($unknown);
			throw new BackupObjectRestoreException('configuration carries unrecognised key(s): ' . implode(', ', $unknown),
				BackupObjectRestoreException::MALFORMED);
		}
		$chain_id = trim((string)($config['chain_id'] ?? ''));
		if (!preg_match(BackupStaging::CHAIN_ID_PATTERN, $chain_id)) {
			throw new BackupObjectRestoreException('that is not a chain id', BackupObjectRestoreException::MALFORMED);
		}
		try {
			$profile = BackupProfile::normalize((string)($config['profile'] ?? ''));
		} catch (BackupProfileException $e) {
			throw new BackupObjectRestoreException($e->getMessage(), BackupObjectRestoreException::MALFORMED);
		}
		if (!isset($config['seq']) || !is_numeric($config['seq']) || (int)$config['seq'] < 0 || (int)$config['seq'] > BackupStaging::MAX_SEQ) {
			throw new BackupObjectRestoreException("'seq' must name the run, 0 to " . BackupStaging::MAX_SEQ, BackupObjectRestoreException::MALFORMED);
		}
		$mode = (string)($config['mode'] ?? self::MODE_MISSING);
		if (!self::is_mode($mode)) {
			throw new BackupObjectRestoreException("'mode' must be missing or all", BackupObjectRestoreException::MALFORMED);
		}
		if (!BackupFetch::is_signed_url((string)($config['index_url'] ?? ''))) {
			throw new BackupObjectRestoreException("'index_url' must be an https URL", BackupObjectRestoreException::MALFORMED);
		}
		try {
			$envelopes = BackupStaging::link_map($config['epoch_envelope_urls'] ?? null, 'epoch_envelope_urls',
				BackupStaging::EPOCH_ID_PATTERN, self::MAX_EPOCHS);
			$objects   = BackupStaging::link_map($config['object_urls'] ?? null, 'object_urls');
		} catch (BackupStagingException $e) {
			throw new BackupObjectRestoreException($e->getMessage(), $e->getCode());
		}
		return array(
			'chain_id'            => $chain_id,
			'profile'             => $profile,
			'seq'                 => (int)$config['seq'],
			'mode'                => $mode,
			'index_url'           => trim((string)$config['index_url']),
			'epoch_envelope_urls' => $envelopes,
			'object_urls'         => $objects,
		);
	}

	/**
	 * The request the shell path makes (restore_chain.sh --objects, or an
	 * operator by hand): an index file, a directory in the layout backup storage uses,
	 * objects/{epoch}/ layout, the mode, and — where the site key does not
	 * open an epoch — a key file per epoch, recovered with backup_envelope.php.
	 *
	 * @return array ['index','objects_dir','mode','dry_run','epoch_keys' => epoch => path]
	 * @throws BackupObjectRestoreException code MALFORMED
	 */
	public static function parse_tree_request($config) {
		if (!is_array($config)) {
			throw new BackupObjectRestoreException('this run needs its configuration as JSON on stdin or as arguments', BackupObjectRestoreException::MALFORMED);
		}
		$accepted = array('index', 'objects_dir', 'mode', 'dry_run', 'epoch_keys');
		$unknown = array_diff(array_keys($config), $accepted);
		if ($unknown) {
			sort($unknown);
			throw new BackupObjectRestoreException('configuration carries unrecognised key(s): ' . implode(', ', $unknown),
				BackupObjectRestoreException::MALFORMED);
		}
		$index = (string)($config['index'] ?? '');
		if ($index === '' || !is_file($index) || !is_readable($index)) {
			throw new BackupObjectRestoreException("'index' must name a readable offloaded-files index (objects-NNNN.json.gz)",
				BackupObjectRestoreException::MALFORMED);
		}
		$dir = rtrim((string)($config['objects_dir'] ?? ''), '/');
		$dry = !empty($config['dry_run']);
		if (!$dry && ($dir === '' || !is_dir($dir))) {
			throw new BackupObjectRestoreException("'objects_dir' must be a directory holding objects/{epoch}/ tree backup storage uses",
				BackupObjectRestoreException::MALFORMED);
		}
		$mode = (string)($config['mode'] ?? self::MODE_MISSING);
		if (!self::is_mode($mode)) {
			throw new BackupObjectRestoreException("'mode' must be missing or all", BackupObjectRestoreException::MALFORMED);
		}
		$keys = array();
		if (isset($config['epoch_keys']) && $config['epoch_keys'] !== null) {
			if (!is_array($config['epoch_keys'])) {
				throw new BackupObjectRestoreException("'epoch_keys' must map an epoch id to a key file", BackupObjectRestoreException::MALFORMED);
			}
			foreach ($config['epoch_keys'] as $epoch => $path) {
				if (!preg_match(BackupStaging::EPOCH_ID_PATTERN, (string)$epoch)) {
					throw new BackupObjectRestoreException("'epoch_keys' names something that is not an epoch id", BackupObjectRestoreException::MALFORMED);
				}
				if (!is_string($path) || $path === '' || !is_file($path) || !is_readable($path)) {
					throw new BackupObjectRestoreException('the key file for ' . $epoch . ' is not readable', BackupObjectRestoreException::MALFORMED);
				}
				$keys[(string)$epoch] = $path;
			}
		}
		return array('index' => $index, 'objects_dir' => $dir, 'mode' => $mode, 'dry_run' => $dry, 'epoch_keys' => $keys);
	}

	// ----------------------------------------------------------------- keys

	/**
	 * The data key of every epoch the index's stored entries name: from a key
	 * file where one was given for the epoch, otherwise by opening the epoch's
	 * envelope with this machine's own site key. Any epoch that yields no key
	 * is a refusal by name — a restore that could open half its files would
	 * leave a person guessing which half.
	 *
	 * @param callable $envelope_path fn(string $epoch): string — where the epoch's envelope.json is
	 * @param array    $key_files     epoch => path of a recovered key
	 * @return array epoch => data key
	 * @throws BackupObjectRestoreException
	 */
	public static function epoch_keys(array $index, callable $envelope_path, array $key_files = array()) {
		$epochs = array();
		foreach (BackupObjects::index_entries($index) as $e) {
			$epochs[(string)$e['epoch']] = ($epochs[(string)$e['epoch']] ?? 0) + 1;
		}
		ksort($epochs);
		$keys = array();
		foreach ($epochs as $epoch => $n) {
			if (isset($key_files[$epoch])) {
				$key = trim((string)@file_get_contents($key_files[$epoch]));
				if ($key === '') {
					throw new BackupObjectRestoreException('the key file for ' . $epoch . ' is empty');
				}
				$keys[$epoch] = $key;
				continue;
			}
			$keys[$epoch] = self::open_envelope($epoch, (string)$envelope_path($epoch), $n);
		}
		return $keys;
	}

	/**
	 * epoch_keys(), an epoch at a time: one that yields no key costs its own
	 * files only. It is left out of the answer and its reason goes in $no_key,
	 * which restore() gives for each of its files.
	 *
	 * @param callable $envelope_path fn(string $epoch, array $index): string, $index being the epoch's own
	 *                 entries; it may fetch the envelope, and throw when it cannot
	 * @param array    $no_key        epoch => why there is no key for it
	 * @return array epoch => data key
	 */
	public static function keys_by_epoch(array $index, callable $envelope_path, array $key_files, array &$no_key) {
		$of = array();
		foreach (BackupObjects::index_entries($index) as $name => $e) { $of[(string)$e['epoch']][] = (string)$name; }
		ksort($of);
		$keys = array();
		foreach ($of as $epoch => $names) {
			$own = self::subset($index, $names);
			try {
				$keys += self::epoch_keys($own, function ($epoch) use ($envelope_path, $own) {
					return (string)$envelope_path($epoch, $own);
				}, $key_files);
			} catch (BackupObjectRestoreException | BackupStagingException $e) {
				$no_key[(string)$epoch] = $e->getMessage();
			}
		}
		return $keys;
	}

	/**
	 * One epoch's data key from its envelope, with this machine's own site
	 * key. The envelope must be the epoch's own (its artifact field says which
	 * epoch it was minted for) and must open here; otherwise the refusal names
	 * the epoch and how many files it holds.
	 *
	 * @throws BackupObjectRestoreException
	 */
	public static function open_envelope($epoch, $path, $holds_n = 0) {
		$holds = $holds_n > 0 ? ' for the ' . $holds_n . ' offloaded file' . ($holds_n === 1 ? '' : 's') . ' it holds' : '';
		if ($path === '' || !is_file($path)) {
			throw new BackupObjectRestoreException('gone: the envelope of ' . $epoch . ' is not there, so no key can be recovered' . $holds
				. ' (recover one with backup_envelope.php open and pass it as --epoch-key ' . $epoch . '=FILE)');
		}
		try {
			$envelope = BackupEnvelope::read_sidecar($path);
		} catch (\Throwable $ex) {
			throw new BackupObjectRestoreException('the envelope of ' . $epoch . ' is not readable: ' . $ex->getMessage());
		}
		$sealed_for = (string)($envelope['artifact'] ?? '');
		if ($sealed_for !== '' && $sealed_for !== (string)$epoch) {
			throw new BackupObjectRestoreException('the envelope at ' . $epoch . ' was minted for ' . $sealed_for
				. ' — it is not that epoch\'s, so its files cannot be opened');
		}
		try {
			return BackupEnvelope::open_as_site($envelope);
		} catch (\Throwable $ex) {
			throw new BackupObjectRestoreException('the envelope of ' . $epoch . ' does not open with this machine\'s own backup key'
				. $holds . ': ' . $ex->getMessage() . ' (recover the key with backup_envelope.php open --private <recovery key>'
				. ' and pass it as --epoch-key ' . $epoch . '=FILE)');
		}
	}

	// ------------------------------------------------------------ decisions

	/**
	 * The row an index entry names, from whichever storage profile owns the
	 * name (StorageProfile::backupRow()), with the profile beside it; null when
	 * the restored database has none. A row: id, label, driver, placement,
	 * size, sha256 (0 / '' when the record keeps none), target_id, remote_key.
	 */
	public static function row_for($name) {
		foreach (StorageProfileRegistry::present() as $profile) {
			if (!method_exists($profile, 'backupRow')) { continue; }
			$row = $profile->backupRow((string)$name);
			if ($row !== null) {
				return $row + array('profile' => $profile);
			}
		}
		return null;
	}

	/** Where a row's object belongs on disk: its profile's placement, or the test seam. */
	public static function placement(array $row) {
		if (isset(self::$test_hooks['placement'])) {
			return (string)call_user_func(self::$test_hooks['placement'], $row);
		}
		return (string)$row['placement'];
	}

	/** Can the file store the row records serve its object, at its recorded size? */
	public static function served(array $row) {
		$driver = isset(self::$test_hooks['store'])
			? call_user_func(self::$test_hooks['store'])
			: CloudStorageDriverFactory::forTarget((int)$row['target_id']);
		if (!$driver || (string)$row['remote_key'] === '') {
			return false;
		}
		$head = $driver->head((string)$row['remote_key']);
		if ($head === null) {
			return false;
		}
		$size = (int)$row['size'];
		return $size <= 0 || (int)($head['size'] ?? -1) === $size;
	}

	/**
	 * What to do about one stored entry. 'want' — bring it home; 'kept' — its
	 * file is already on disk, adopt it; 'served' — the file bucket has it
	 * (missing mode only); 'local' — the row is not offloaded; 'no_row' — the
	 * restored database has no row for it, so there is nothing to attach the
	 * bytes to.
	 *
	 * In missing mode a row the file bucket serves is left as it is, whatever
	 * is on disk: a local copy beside a served cloud row is the waiting state
	 * the offload tick already handles, and flipping it local would have the
	 * tick upload the file again.
	 */
	public static function decide($mode, ?array $row) {
		if ($row === null) {
			return 'no_row';
		}
		if ((string)$row['driver'] !== 'cloud') {
			return 'local';
		}
		if ($mode === self::MODE_MISSING && self::served($row)) {
			return 'served';
		}
		if (is_file(self::placement($row))) {
			return 'kept';
		}
		return 'want';
	}

	/** Where the names that did not come home are kept between runs. */
	private static function failed_path(): string {
		return (string)(self::$test_hooks['failed_file'] ?? rtrim(BackupRunner::output_dir(), '/') . '/' . self::FAILED_FILE);
	}

	/** The names whose last try failed, and the epochs that had no key: name or epoch => when, as a unix time. */
	public static function failed_before(): array {
		$path = self::failed_path();
		$read = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
		return is_array($read) ? array_map('intval', $read) : array();
	}

	/**
	 * Remember which names and epochs failed, and forget the ones settled. It
	 * only orders the next survey, so a record that cannot be written costs
	 * nothing else.
	 */
	private static function remember(array $failed, array $settled): void {
		$was = self::failed_before();
		$now = array_diff_key($was, array_flip($settled));
		foreach ($failed as $name) { $now[$name] = time(); }
		if ($now === $was) {
			return;
		}
		$path = self::failed_path();
		$part = $path . '.' . getmypid();
		if (@file_put_contents($part, json_encode($now, JSON_FORCE_OBJECT)) === false || !@rename($part, $path)) {
			@unlink($part);
			error_log('BackupObjectRestore: could not record which offloaded files did not come home, in ' . $path);
		}
	}

	/**
	 * The read-only half: which names would be brought home, and from which
	 * epochs. The files not yet tried come first, then those whose last try
	 * failed, the longest ago first; the files of an epoch with no key come
	 * after all of these, in the same order among themselves. $opens says which
	 * epochs those are not: it is keyed by the epochs whose key was just had.
	 * Null when nobody looked: then an epoch that had no key the last time is
	 * one. The list is capped at $max names and $max_bytes (the names and
	 * the commas between them, as the contract prints it); `more` says it
	 * was. The counts are of everything, capped or not.
	 *
	 * @return array ['want' => [names], 'more' => bool, 'wanted' => int, 'indexed' => int,
	 *                'epochs' => epoch => n wanted, 'not_stored' => int, 'served' => int,
	 *                'local' => int, 'no_row' => int]
	 */
	public static function survey(array $index, $mode, $max = self::SURVEY_MAX_NAMES, $max_bytes = self::SURVEY_MAX_BYTES,
	                              ?array $opens = null) {
		$out = array('want' => array(), 'more' => false, 'wanted' => 0, 'indexed' => 0, 'epochs' => array(),
			'not_stored' => 0, 'served' => 0, 'local' => 0, 'no_row' => 0);
		$bytes = 0;
		$add = function ($name) use (&$out, &$bytes, $max, $max_bytes) {
			$grown = $bytes + strlen($name) + ($out['want'] ? 1 : 0);
			if (count($out['want']) < (int)$max && $grown <= (int)$max_bytes) {
				$out['want'][] = $name;
				$bytes = $grown;
			} else {
				$out['more'] = true;
			}
		};
		$before = self::failed_before();
		$again = array(); $keyless = array(); $keyless_again = array();
		foreach (($index['objects'] ?? array()) as $e) {
			$name = (string)($e['name'] ?? '');
			if ($name === '') { continue; }
			if (empty($e['stored'])) { $out['not_stored']++; continue; }
			$out['indexed']++;
			$decision = self::decide($mode, self::row_for($name));
			if ($decision === 'want' || $decision === 'kept') {
				$out['wanted']++;
				$epoch = (string)($e['epoch'] ?? '');
				$out['epochs'][$epoch] = ($out['epochs'][$epoch] ?? 0) + 1;
				if ($opens === null ? isset($before[$epoch]) : !isset($opens[$epoch])) {
					if (isset($before[$name])) { $keyless_again[$name] = $before[$name]; } else { $keyless[] = $name; }
				} elseif (isset($before[$name])) {
					$again[$name] = $before[$name];
				} else {
					$add($name);
				}
				continue;
			}
			$out[$decision]++;
		}
		asort($again);
		asort($keyless_again);
		foreach (array_merge(array_keys($again), $keyless, array_keys($keyless_again)) as $name) { $add((string)$name); }
		ksort($out['epochs']);
		return $out;
	}

	/**
	 * The survey a management node asks for by link. With the epochs' envelope
	 * links it carries, each key is tried first, so the files that cannot be
	 * opened are named last: a page of nothing but those ends the restore, and
	 * no file that can be opened may be waiting behind it. A request with no
	 * envelope links goes by what earlier runs found.
	 *
	 * @param callable $envelope_path as keys_by_epoch() takes it
	 */
	public static function survey_by_links(array $index, array $request, callable $envelope_path): array {
		$no_key = array();
		$opens = $request['epoch_envelope_urls'] ? self::keys_by_epoch($index, $envelope_path, array(), $no_key) : null;
		return self::survey($index, $request['mode'], self::SURVEY_MAX_NAMES, self::SURVEY_MAX_BYTES, $opens);
	}

	/** The index narrowed to some of its names — what a page needs keys and envelopes for. Pure. */
	public static function subset(array $index, array $names) {
		$want = array_flip(array_map('strval', $names));
		$out = $index;
		$out['objects'] = array();
		foreach (($index['objects'] ?? array()) as $e) {
			if (isset($want[(string)($e['name'] ?? '')])) { $out['objects'][] = $e; }
		}
		return $out;
	}

	/** Names whose epoch has a key, then the rest, each in the order given. $entries is BackupObjects::index_entries(). Pure. */
	public static function with_a_key_first(array $entries, array $names, array $keys): array {
		$with = array(); $without = array();
		foreach ($names as $name) {
			if (isset($keys[(string)($entries[(string)$name]['epoch'] ?? '')])) { $with[] = (string)$name; } else { $without[] = (string)$name; }
		}
		return array_merge($with, $without);
	}

	// ---------------------------------------------------------- bring home

	/**
	 * Bring the named objects home. $source($name, $entry) hands back
	 * ['path' => ciphertext, 'temporary' => bool]; a temporary ciphertext is
	 * removed once the object is placed or refused, so a page holds at most
	 * one object's ciphertext and one plaintext at any point.
	 *
	 * Every name must be one the index marks stored (a page from a management
	 * node that names anything else does not match the run). A name whose
	 * decision is not 'want' is skipped, not fetched — a page composed from
	 * an earlier survey may find the file bucket has recovered since.
	 *
	 * A file that cannot be brought home is counted and the next one is tried;
	 * the caller ends its run as failed (outcome()). After GIVE_UP_AFTER in a
	 * row the rest are left, counted under 'untried'. The files whose epoch has
	 * a key go first, so the ones without never use up that count for them.
	 *
	 * @param array    $keys     epoch => data key (epoch_keys(), keys_by_epoch())
	 * @param callable $progress fn(string $what, string $name, string $detail)
	 * @param array    $no_key   epoch => why it has no key (keys_by_epoch())
	 * 'size_only' counts the files placed with nothing to compare but their
	 * size: the row keeps no hash and the index entry has none. Such a file is
	 * placed like any other, and the count says how many were not proven
	 * unaltered.
	 *
	 * @return array ['restored' => n, 'bytes' => n, 'kept' => n, 'skipped' => n, 'size_only' => n, 'failed' => n,
	 *                'untried' => n, 'failures' => the first FAILED_NAMED as ['name', 'reason']]
	 * @throws BackupObjectRestoreException for a name the index does not mark stored
	 */
	public static function restore(array $index, array $names, $mode, array $keys, callable $source, ?callable $progress = null,
	                               array $no_key = array()) {
		$entries = BackupObjects::index_entries($index);
		foreach ($names as $name) {
			if (!isset($entries[(string)$name])) {
				throw new BackupObjectRestoreException('the request names the offloaded file ' . $name
					. ', which this run\'s index does not mark stored', BackupObjectRestoreException::MALFORMED);
			}
		}
		$out = array('restored' => 0, 'bytes' => 0, 'kept' => 0, 'skipped' => 0, 'size_only' => 0, 'failed' => 0, 'untried' => 0,
			'failures' => array());
		$failed = array(); $settled = array();
		$in_a_row = 0;
		try {
			foreach (self::with_a_key_first($entries, $names, $keys) as $i => $name) {
				$entry = $entries[$name];
				$row   = self::row_for($name);
				$epoch = (string)$entry['epoch'];
				$tried = false;   // a file already here that is refused says nothing about the next one
				try {
					$decision = self::decide($mode, $row);
					if ($decision === 'kept') {
						self::adopt($name, $row);
						$out['kept']++;
						$settled[] = $name;
						if ($progress) { $progress('kept', $name, 'already on disk; its record is set to local'); }
						continue;
					}
					if ($decision !== 'want') {
						$out['skipped']++;
						$settled[] = $name;
						if ($progress) { $progress('skipped', $name, self::decision_words($decision)); }
						continue;
					}
					$tried = true;
					if (!isset($keys[$epoch])) {
						$failed[] = $epoch;
						throw new BackupObjectRestoreException($no_key[$epoch]
							?? 'no key for ' . $epoch . ', which ' . $name . ' is sealed under');
					}
					$got = $source($name, $entry);
					$size_only = false;
					try {
						$bytes = self::bring($name, $entry, (string)$got['path'], $keys[$epoch], $row, $size_only);
					} finally {
						if (!empty($got['temporary'])) { @unlink((string)$got['path']); }
					}
				} catch (BackupObjectRestoreException $e) {
					$out['failed']++;
					$failed[] = $name;
					if (count($out['failures']) < self::FAILED_NAMED) {
						$out['failures'][] = array('name' => $name, 'reason' => $e->getMessage());
					}
					if ($progress) { $progress('failed', $name, $e->getMessage()); }
					if ($tried && ++$in_a_row >= self::GIVE_UP_AFTER) {
						$out['untried'] = count($names) - $i - 1;
						if ($out['untried'] > 0) { break; }
					}
					continue;
				}
				$in_a_row = 0;
				$settled[] = $name;
				$out['restored']++;
				$out['bytes'] += (int)$bytes;
				if ($size_only) { $out['size_only']++; }
				if ($progress) { $progress('restored', $name, BackupFetch::human($bytes) . ($size_only ? ', checked by size only' : '')); }
			}
		} finally {
			self::remember(array_unique($failed), array_merge($settled, array_map('strval', array_keys($keys))));
		}
		return $out;
	}

	/**
	 * How a run that placed files ends, from restore()'s counts: ok, or fail
	 * with a reason that says how many did not come home and names the first
	 * few.
	 *
	 * @return array ['result' => …] and, for a failure, 'reason'
	 */
	public static function outcome(array $counts): array {
		$failed  = (int)($counts['failed'] ?? 0);
		$untried = (int)($counts['untried'] ?? 0);
		if ($failed === 0 && $untried === 0) {
			return array('result' => self::RESULT_OK);
		}
		$by_reason = array();
		foreach (array_slice((array)($counts['failures'] ?? array()), 0, self::FAILED_NAMED) as $f) {
			$by_reason[mb_substr((string)$f['reason'], 0, 400)][] = (string)$f['name'];
		}
		$said = array(); $named = 0;
		foreach ($by_reason as $reason => $names) {
			$said[] = (count($names) === 1 && strpos((string)$reason, $names[0]) !== false ? '' : implode(', ', $names) . ': ') . $reason;
			$named += count($names);
		}
		if ($failed > $named) { $said[] = 'and ' . number_format($failed - $named) . ' more'; }
		$reason = number_format($failed) . ' offloaded file' . ($failed === 1 ? '' : 's') . ' did not come home: ' . implode('; ', $said);
		if ($untried > 0) {
			$reason .= '. ' . self::GIVE_UP_AFTER . ' failed one after the other, so ' . number_format($untried)
				. ' more ' . ($untried === 1 ? 'was' : 'were') . ' not tried; the next run starts with ' . ($untried === 1 ? 'it' : 'those');
		}
		return array('result' => self::RESULT_FAIL, 'reason' => $reason);
	}

	/** Why a name was skipped, in words. */
	public static function decision_words($decision) {
		switch ((string)$decision) {
			case 'served': return 'the file store still serves it';
			case 'local':  return 'its record says the file is local';
			case 'no_row': return 'the restored database has no record of it';
			default:       return (string)$decision;
		}
	}

	/**
	 * One object: checked against the index, decrypted beside its placement,
	 * checked against its own row, moved into place, and only then is the row
	 * set to local. Nothing is overwritten: a file already at the placement
	 * is a refusal by name (decide() adopts one that matches instead).
	 *
	 * $size_only comes back true when nothing but the file's size could be
	 * compared: its index entry carries no hash of the stored object, and its
	 * row keeps none of the file.
	 *
	 * @return int plaintext bytes placed
	 * @throws BackupObjectRestoreException
	 */
	public static function bring($name, array $entry, $ciphertext, $data_key, array $row, &$size_only = null) {
		$index_hashed = ((string)($entry['object_sha256'] ?? '') !== '');
		try {
			BackupChain::verify_artifact($ciphertext, array('bytes' => (int)$entry['object_bytes'], 'sha256' => (string)$entry['object_sha256']));
		} catch (Exception $ex) {
			throw new BackupObjectRestoreException('offloaded file ' . $name . ': ' . str_replace('the manifest', 'its index', $ex->getMessage()));
		}
		$dest = self::placement($row);
		if (file_exists($dest)) {
			throw new BackupObjectRestoreException('offloaded file ' . $name . ': a file is already at ' . $dest . '; nothing is overwritten');
		}
		$parent = dirname($dest);
		if (!is_dir($parent) && !@mkdir($parent, 0777, true)) {
			throw new BackupObjectRestoreException('offloaded file ' . $name . ': could not make ' . $parent);
		}
		$part = $parent . '/.restore-' . getmypid() . '-' . basename($dest) . '.part';
		try {
			$bytes = BackupObjects::decrypt_file($ciphertext, $part, $data_key);
		} catch (BackupObjectsException $ex) {
			@unlink($part);
			throw new BackupObjectRestoreException('offloaded file ' . $name . ': ' . $ex->getMessage());
		}
		try {
			$row_hashed = self::check_against_row($name, $part, $row);
		} catch (BackupObjectRestoreException $ex) {
			@unlink($part);
			throw $ex;
		}
		$size_only = !$index_hashed && !$row_hashed;
		if (!@rename($part, $dest)) {
			@unlink($part);
			throw new BackupObjectRestoreException('offloaded file ' . $name . ': could not put it in place at ' . $dest);
		}
		@chmod($dest, 0666);
		self::set_local($row);
		return (int)$bytes;
	}

	/**
	 * A file already at the placement becomes the row's local copy when it
	 * matches the row; one that does not is left alone and refused by name.
	 */
	public static function adopt($name, array $row) {
		self::check_against_row($name, self::placement($row), $row, true);
		self::set_local($row);
	}

	/**
	 * The plaintext against the row's own record: size and hash where the
	 * record keeps them. $is_placed words the refusal for a file found on disk
	 * rather than one just decrypted. Returns whether the record kept a hash
	 * to compare.
	 */
	private static function check_against_row($name, $path, array $row, $is_placed = false) {
		$size = (int)@filesize($path);
		$want = (int)$row['size'];
		if ($want > 0 && $size !== $want) {
			throw new BackupObjectRestoreException('offloaded file ' . $name . ($is_placed ? ': the file already at ' . $path . ' is ' : ' decrypts to ')
				. $size . ' bytes where its record says ' . $want . ($is_placed ? '; nothing is overwritten' : ''));
		}
		$sha = (string)$row['sha256'];
		if ($sha !== '' && !hash_equals($sha, (string)hash_file('sha256', $path))) {
			throw new BackupObjectRestoreException('offloaded file ' . $name . ($is_placed ? ': the file already at ' . $path . ' is not this file'
				: ' decrypts to bytes whose hash is not the one its record holds') . ($is_placed ? '; nothing is overwritten' : ' — backup storage holds a different file'));
		}
		return $sha !== '';
	}

	/**
	 * The row to local, under the offload engine's per-row lock so the tick
	 * and this never write one row at once. Only a row still marked cloud is
	 * changed; the failure counters, the store and the key are cleared with
	 * it, as the drain does.
	 */
	private static function set_local(array $row) {
		$db = DbConnector::get_instance()->get_db_link();
		$id = (int)$row['id'];
		$profile = $row['profile'];
		$got = false;
		for ($i = 0; $i < self::ROW_LOCK_TRIES; $i++) {
			$q = $db->prepare('SELECT pg_try_advisory_lock(:k1, :k2) AS got');
			$q->execute(array(':k1' => CloudOffloadEngine::lockSpace($profile->table()), ':k2' => $id));
			$lock = $q->fetch(PDO::FETCH_ASSOC);
			$q->closeCursor();
			if (!empty($lock['got'])) { $got = true; break; }
			sleep(1);
		}
		if (!$got) {
			throw new BackupObjectRestoreException('offloaded file ' . $row['label']
				. ' is being handled by the offload tick; run this again in a moment');
		}
		try {
			$u = $db->prepare("UPDATE {$profile->table()} SET {$profile->driverColumn()} = 'local',"
				. " {$profile->targetColumn()} = NULL, {$profile->remoteKeyColumn()} = NULL,"
				. " {$profile->failedCountColumn()} = 0, {$profile->lastAttemptColumn()} = now()"
				. " WHERE {$profile->pkeyColumn()} = ? AND {$profile->driverColumn()} = 'cloud'");
			$u->execute(array($id));
			$u->closeCursor();
		} finally {
			$un = $db->prepare('SELECT pg_advisory_unlock(:k1, :k2)');
			$un->execute(array(':k1' => CloudOffloadEngine::lockSpace($profile->table()), ':k2' => $id));
			$un->closeCursor();
		}
	}

	// -------------------------------------------------------------- sources

	/** A source over a downloaded tree in the objects/{epoch}/ layout backup storage uses. Nothing is temporary. */
	public static function tree_source($dir) {
		$dir = rtrim((string)$dir, '/');
		return function ($name, array $entry) use ($dir) {
			$path = $dir . '/' . $entry['epoch'] . '/' . $name . BackupObjects::OBJECT_SUFFIX;
			if (!is_file($path)) {
				throw new BackupObjectRestoreException('gone: offloaded file ' . $name . ' is not in the downloaded tree at '
					. BackupObjects::object_relname($entry['epoch'], $name));
			}
			return array('path' => $path, 'temporary' => false);
		};
	}

	/**
	 * A source over a page of links, one object at a time through
	 * BackupStaging. Every fetch is temporary, and each is preceded by a room
	 * check: the ciphertext and its plaintext both land on this disk.
	 */
	public static function link_source($work, array $object_urls, ?callable $progress = null) {
		return function ($name, array $entry) use ($work, $object_urls, $progress) {
			if (!isset($object_urls[$name])) {
				throw new BackupObjectRestoreException('no download link was supplied for the offloaded file ' . $name);
			}
			$needed = 2 * (int)$entry['object_bytes'] + BackupFetch::MIN_HEADROOM_BYTES;
			$free = @disk_free_space($work);
			if ($free !== false && $free < $needed) {
				throw new BackupObjectRestoreException('not enough disk: offloaded file ' . $name . ' needs about '
					. BackupFetch::human($needed) . ' free in ' . $work . ', and there is ' . BackupFetch::human((int)$free));
			}
			try {
				$got = BackupStaging::fetch_object($work, $name, $entry, $object_urls[$name], $progress);
			} catch (BackupStagingException $e) {
				throw new BackupObjectRestoreException($e->getMessage(), $e->getCode());
			}
			return array('path' => $got['path'], 'temporary' => true);
		};
	}

	// ------------------------------------------------------------- contract

	/**
	 * The result lines a script prints and a management node reads back.
	 * A survey carries WANTED, WANT (the capped list) and EPOCHS; a page
	 * carries RESTORED, BYTES and KEPT, and FAILED and UNTRIED when some did
	 * not come home; both carry the counts of what was
	 * skipped and what was never in backup storage.
	 */
	public static function format_contract(array $r) {
		$lines = array();
		$lines[] = 'RESTORE_OBJECTS_RESULT=' . ($r['result'] ?? self::RESULT_FAIL);
		$lines[] = 'RESTORE_OBJECTS_MODE=' . (string)($r['mode'] ?? self::MODE_MISSING);
		$lines[] = 'RESTORE_OBJECTS_RUN=' . (string)($r['run'] ?? '');
		$lines[] = 'RESTORE_OBJECTS_INDEXED=' . (int)($r['indexed'] ?? 0);
		$lines[] = 'RESTORE_OBJECTS_NOT_ON_SHELF=' . (int)($r['not_stored'] ?? 0);
		if (isset($r['wanted'])) {
			$lines[] = 'RESTORE_OBJECTS_WANTED=' . (int)$r['wanted'];
			$epochs = array();
			foreach ((array)($r['epochs'] ?? array()) as $epoch => $n) { $epochs[] = $epoch . ':' . (int)$n; }
			$lines[] = 'RESTORE_OBJECTS_EPOCHS=' . implode(',', $epochs);
			$lines[] = 'RESTORE_OBJECTS_WANT=' . implode(',', (array)($r['want'] ?? array()));
			if (!empty($r['more'])) { $lines[] = 'RESTORE_OBJECTS_MORE=1'; }
		}
		if (isset($r['restored'])) {
			$lines[] = 'RESTORE_OBJECTS_RESTORED=' . (int)$r['restored'];
			$lines[] = 'RESTORE_OBJECTS_BYTES=' . (int)($r['bytes'] ?? 0);
			$lines[] = 'RESTORE_OBJECTS_KEPT=' . (int)($r['kept'] ?? 0);
			$lines[] = 'RESTORE_OBJECTS_SIZE_ONLY=' . (int)($r['size_only'] ?? 0);
			if (!empty($r['failed']))  { $lines[] = 'RESTORE_OBJECTS_FAILED=' . (int)$r['failed']; }
			if (!empty($r['untried'])) { $lines[] = 'RESTORE_OBJECTS_UNTRIED=' . (int)$r['untried']; }
		}
		$lines[] = 'RESTORE_OBJECTS_SKIPPED=' . (int)($r['skipped'] ?? (($r['served'] ?? 0) + ($r['local'] ?? 0) + ($r['no_row'] ?? 0)));
		$lines[] = 'RESTORE_OBJECTS_DURATION=' . (int)($r['duration'] ?? 0);
		if (($r['result'] ?? '') !== self::RESULT_OK) {
			$lines[] = 'RESTORE_OBJECTS_REASON=' . str_replace(array("\r", "\n"), ' ', (string)($r['reason'] ?? ''));
		}
		return implode("\n", $lines) . "\n";
	}

	/**
	 * The contract read back. 'result' is fail when the text carries no
	 * RESTORE_OBJECTS_RESULT line; 'want' is a list; 'epochs' a map.
	 */
	public static function parse_contract($text) {
		$out = array();
		if (!preg_match_all('/^RESTORE_OBJECTS_([A-Z_]+)=(.*)$/m', (string)$text, $all, PREG_SET_ORDER)) {
			return array('result' => self::RESULT_FAIL, 'reason' => 'the node reported no result');
		}
		foreach ($all as $m) {
			$key = strtolower($m[1]);
			$val = trim($m[2]);
			switch ($key) {
				case 'indexed': case 'not_on_shelf': case 'wanted': case 'restored': case 'bytes':
				case 'kept': case 'skipped': case 'duration': case 'more': case 'size_only':
				case 'failed': case 'untried':
					$out[$key === 'not_on_shelf' ? 'not_stored' : $key] = (int)$val;
					break;
				case 'want':
					$names = array();
					foreach (array_filter(explode(',', $val)) as $name) {
						if (preg_match(BackupStaging::LINK_NAME_PATTERN, $name) && strlen($name) <= 255) { $names[] = $name; }
					}
					$out['want'] = $names;
					break;
				case 'epochs':
					$epochs = array();
					foreach (array_filter(explode(',', $val)) as $pair) {
						$bits = explode(':', $pair, 2);
						if (count($bits) === 2 && preg_match(BackupStaging::EPOCH_ID_PATTERN, $bits[0])) { $epochs[$bits[0]] = (int)$bits[1]; }
					}
					$out['epochs'] = $epochs;
					break;
				default:
					$out[$key] = $val;
			}
		}
		if (!in_array($out['result'] ?? '', array(self::RESULT_OK, self::RESULT_FAIL), true)) {
			$out['result'] = self::RESULT_FAIL;
			if (empty($out['reason'])) { $out['reason'] = 'the node reported no result'; }
		}
		$out['more'] = !empty($out['more']);
		return $out;
	}

	/**
	 * The result in plain words. A survey: "1,204 offloaded files to bring
	 * home (8,811 need nothing: served by the file store, or already here)".
	 * A page: "Brought 36 offloaded files home (412 MB) (2 already on disk)",
	 * with how many of them were checked by size only when any were. One that
	 * left some behind says what came home and then why the rest did not.
	 */
	public static function describe(array $r) {
		if (($r['result'] ?? '') !== self::RESULT_OK && !empty($r['failed'])) {
			return self::describe(array('result' => self::RESULT_OK) + $r) . '. ' . (string)($r['reason'] ?? '');
		}
		if (($r['result'] ?? '') !== self::RESULT_OK) {
			return 'Could not bring the offloaded files home: ' . (string)($r['reason'] ?? 'no reason given');
		}
		$n = function ($v) { return number_format((int)$v); };
		$files = function ($v) use ($n) { return $n($v) . ' offloaded file' . ((int)$v === 1 ? '' : 's'); };
		$notes = array();
		if (!empty($r['not_stored'])) { $notes[] = $files($r['not_stored']) . ' never reached backup storage'; }
		if (isset($r['restored'])) {
			$text = 'Brought ' . $files($r['restored']) . ' home (' . BackupFetch::human((int)($r['bytes'] ?? 0)) . ')';
			if (!empty($r['kept'])) { $notes[] = $n($r['kept']) . ' already on disk'; }
			if (!empty($r['skipped'])) { $notes[] = $n($r['skipped']) . ' skipped'; }
			if (!empty($r['size_only'])) { $notes[] = $n($r['size_only']) . ' checked by size only: no hash was recorded for them'; }
		} else {
			$text = $files($r['wanted'] ?? 0) . ' to bring home';
			$settled = isset($r['skipped']) ? (int)$r['skipped'] : ((int)($r['served'] ?? 0) + (int)($r['local'] ?? 0) + (int)($r['no_row'] ?? 0));
			if ($settled > 0) { $notes[] = $n($settled) . ' need nothing: served by the file store, or already here'; }
			if (!empty($r['more'])) { $notes[] = 'the first ' . $n(count($r['want'] ?? array())) . ' named'; }
		}
		return $text . ($notes ? ' (' . implode('; ', $notes) . ')' : '');
	}
}
