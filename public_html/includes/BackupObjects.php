<?php
/**
 * BackupObjects — the offloaded files a backup would otherwise not contain.
 *
 * Once a site's uploaded file is offloaded to the customer's file bucket its
 * bytes exist in exactly one place, and the tar the backup makes does not
 * carry it. This class puts every such file in backup storage once, while
 * it is still on the server's disk, encrypted and named by its immutable
 * stored name, and never moves it again:
 *
 *   {prefix}/{slug}/{profile}/objects/{epoch}/envelope.json   the epoch's sealed data key
 *   {prefix}/{slug}/{profile}/objects/{epoch}/envelope-{fpr}.json
 *                                         the same key re-sealed after a recovery-key
 *                                         rotation, named by the first 16 hex of the new
 *                                         recovery fingerprint; nothing is written twice
 *   {prefix}/{slug}/{profile}/objects/{epoch}/{name}.enc      one object per offloaded blob
 *
 * and every run writes an INDEX — every cloud blob, with whether it is stored —
 * as an artifact of the run (kind `objects`, gzipped JSON, unencrypted as the
 * manifest is), so restore point N restores the tar chain to N plus the objects
 * index N names, and retention keeps an object while any retained run names it.
 *
 * On the node, beside the profile's chain directories:
 *
 *   {profile output dir}/objects/epoch.json   the current epoch id and its envelope
 *   {profile output dir}/objects/held.json    what this profile's backup storage held as of its last run,
 *                                             and which destination that was
 *   {profile output dir}/objects/enabled      manager profile only — a manager run carrying
 *                                             the object store has been here
 *   {profile output dir}/objects/tmp/         one object's ciphertext during an upload
 *
 * Local bytes are released only once every enabled profile's backup storage holds the
 * object (BackupProfile::enabled()); may_release() is that rule, pure.
 *
 * Objects are encrypted here, in PHP, in the same stock format as archives
 * (`Salted__` + 8-byte salt, PBKDF2-SHA256 at openssl's default count,
 * AES-256-CBC, PKCS7), so `openssl enc -d -aes-256-cbc -pbkdf2` opens an object
 * with the epoch key exactly as it opens an archive with a chain key.
 *
 * What is stored is read from backup storage, never from a node-side record alone:
 * the site profile lists its `objects/` prefix; the manager profile is handed
 * the newest index in its backup storage by link. held.json is a cache of that picture
 * plus what the tick stored since, rewritten whole by every run, and losing it
 * costs at most one run's worth of re-stores. It is a picture of one
 * destination and says which: a profile whose destination changed does not
 * read the old one's picture as the new one's.
 *
 * A name outlives its bytes: a change of protection level rewrites a file, or
 * a message's raw copy, under the name it has, and the next offload brings the
 * new bytes. So what is held under a name counts only while it was taken since
 * the object came to be as it is (is_current(): the object's 'since', against
 * the entry's 'as_of'). An object that changed is stored again, under another
 * epoch, and its local bytes wait for that.
 *
 * Nothing here prints a key or a credential; the index and every result carry
 * names, sizes and hashes of ciphertext only.
 *
 * @version 1.10.0 - unopened_epochs(), held_under() and store_queue(): what is held under an epoch this machine's own key does not
 *                   open is stored again by a run (BackupRunner::begin_objects()), so a site whose key was replaced
 *                   comes to hold every offloaded file under the key it has; a copy made again that fails does not
 *                   fail the run; the copy on record is held where the listing shows it (parse_listing() 'at'),
 *                   whatever later copy of the name another epoch has; a name the index and held.json both
 *                   record is taken from the later of the two
 * @version 1.9.3 - what the file store answers is checked against what it holds before it is stored (B595)
 * @version 1.9.2 - a release holds each row and asks its record again before the local bytes go (B565); nothing is judged
 *                  by file times any more
 * @version 1.9.1 - local bytes written after the offload are never released (B550); one process at a time decides on an
 *                  epoch, and its name always sorts after the one before (B561)
 * @version 1.9.0 - an object whose bytes changed is stored again: a held copy older than the object is not it
 *                  (is_current()); index and held.json say as of when (B526)
 * @version 1.8.3 - prune_site() says what it could not delete, beside logging it
 * @version 1.8.2 - envelope_names_from_links(): the envelope names a manager run knows, from the links
 *                  its request carried, so its index names the re-sealed envelope on every run
 * @version 1.8.1 - an upload that failed says how many tries it took (S3Signer::failure_text)
 * @version 1.8.0 - the index names each epoch's envelope re-sealed to the run's recovery key ('envelopes',
 *                  envelope_relname_in()), so verify and restore read the copy today's keys open
 * @version 1.7.1 - the folder is BackupTarget::normalise_prefix(), the rule the engine writes by (WP4 review L12)
 * @version 1.7.0 - an object backup storage was proven not to hold is not held: the manager profile by the
 *                  locations its request carries from the management node's complete listing of the same space,
 *                  the site profile by its previous index against its own listing. The run stores it again
 *                  from the site's copy, never to the lost key: an epoch that lost an object is retired
 *                  (epoch_decision 'objects_missing'), so no backup set's recorded hash is ever contradicted
 * @version 1.6.0 - held.json names the destination it describes (BackupRunner::destination_of_plan()); a run
 *                  or the tick reads it only on that destination, and a file naming another or none is no
 *                  picture at all, so a profile that moved storage stores every object again where it now writes
 * @version 1.5.2 - cloud_objects() walks StorageProfileRegistry::present(): a plugin that was never installed
 *                  (no table) no longer fails the backup
 * @version 1.5.1 - written through the target's write credential (object lock, F8); a delete prune_site() could not
 *                  make (lock still holds it, or refused) is remembered per target in unpruned.json and offered
 *                  again, through the retained-index check, by every pass once its date has passed
 * @version 1.5.0 - a re-seal writes envelope-{fpr}.json beside the epoch's envelope.json instead of over it, so
 *                  no key in backup storage is written twice (specs/storage_targets.md WP5); location_of()
 *                  reads both names, and a listing records every envelope of an epoch
 * @version 1.4.0 - an object's row lock is its table's (CloudOffloadEngine::lockSpace()); an object is fetched from the file store its row records; a name may carry one namespace
 *                  segment (offloaded mail is 'mailbox/{id}.eml', which no stored file name can be), read
 *                  back from a listing as such; temporaries are named by a hash of the object's name
 *                  (specs/storage_targets.md WP6)
 * @version 1.3.0 - upload_envelope() is public: a run puts the kept epoch's envelope on a destination that
 *                  lacks it (a site that switched targets)
 * @version 1.2.2 - decrypt_file() says plainly that padding catches a wrong key only usually
 * @version 1.2.1 - fetch_from_store() reads the one file store; an object's visibility field only ever
 *                  reads private
 * @version 1.2 - retired-epochs.json: a run writes down the epochs it found sealed to a retired recovery
 *                key that the site key cannot open (reseal_epochs() 'unopenable'), and
 *                retired_summary() turns that plus held.json into "N objects (X GB) open only with a
 *                retired recovery key" for Recovery Readiness — a stored fact, no shelf read on a page
 * @version 1.1.2 - destination() is public: the site's Bring them back (BackupObjectRestoreLauncher) signs
 *                  links under the same credential, bucket and base key the store step writes to
 * @version 1.1.1 - prune_site() deletes nothing when a retained run's index cannot be read
 * @version 1.1 - the manager profile: envelopes_from_links() reads epoch envelopes a request linked
 *                for the re-seal on rotation; mark_enabled()/clear_enabled() keep the marker that
 *                says a manager run carrying the object store has been here
 * @version 1.0.1 - a run's held.json rewrite keeps the entries the tick added while the run was
 *                  going; the epoch is minted after a catch-up fetch succeeds, not before
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/BackupEnvelope.php'));
require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));
require_once(PathHelper::getIncludePath('includes/S3Signer.php'));

class BackupObjectsException extends Exception {}

class BackupObjects {

	/** Shelf prefix segment and node-side directory name. */
	const DIR = 'objects';
	const EPOCH_FILE = 'epoch.json';
	const HELD_FILE = 'held.json';
	const RETIRED_FILE = 'retired-epochs.json';
	const UNPRUNED_FILE = 'unpruned.json';
	const TMP_DIR = 'tmp';
	const ENVELOPE_NAME = 'envelope.json';
	/** A re-sealed envelope: envelope-{first 16 hex of the recovery fingerprint}.json. */
	const RESEALED_ENVELOPE_PATTERN = '/^envelope-[0-9a-f]{16}\.json\z/';
	const OBJECT_SUFFIX = '.enc';
	/** The one namespace segment an object name may carry, as in 'mailbox/12.eml'. */
	const NAMESPACE_PATTERN = '/^[a-z][a-z0-9_-]*$/';
	const EPOCH_PREFIX = 'epoch-';
	const INDEX_VERSION = 1;
	const HELD_VERSION = 2;

	/** Stock openssl `enc -salt -pbkdf2` format: header, salt length, iteration count. */
	const SALT_MAGIC = 'Salted__';
	const SALT_BYTES = 8;
	const PBKDF2_ITERATIONS = 10000;
	const CHUNK_BYTES = 1048576;

	/** A temporary older than this belongs to a run that is no longer running. */
	const TMP_MAX_AGE = 3600;

	/** The largest index a run will read back: ten thousand entries is ~150 kB gzipped. */
	const INDEX_MAX_BYTES = 33554432;

	/**
	 * Tests only. Keys:
	 *   site_plan   array   the plan the tick stores with, instead of BackupRunner::plan()
	 *   enumerator  callable(): array   the cloud objects, instead of the storage profiles
	 *   fetch       callable(url, sink): bool   fetches a link, instead of BackupFetch
	 *   catchup     CloudStorageDriver  the file-store driver, instead of the factory
	 */
	public static $test_hooks = array();

	// ------------------------------------------------------------ locations

	/** This profile's objects directory on the node, created on first use. */
	public static function dir(array $plan) {
		$dir = rtrim($plan['output_dir'], '/') . '/' . self::DIR;
		self::ensure_dir($dir);
		return $dir;
	}

	public static function tmp_dir(array $plan) {
		$dir = self::dir($plan) . '/' . self::TMP_DIR;
		self::ensure_dir($dir);
		return $dir;
	}

	/** held.json for a profile named by base directory, for the release rule across profiles. */
	public static function held_path_for($profile, $base_dir) {
		return BackupProfile::output_dir($profile, $base_dir) . '/' . self::DIR . '/' . self::HELD_FILE;
	}

	/**
	 * 2775, group www-data: the tick runs as the web user, a scheduled run as
	 * the web user, a shell run as the deploy account, and all three write here.
	 */
	private static function ensure_dir($dir) {
		if (is_dir($dir)) {
			return;
		}
		$old = umask(0002);
		@mkdir($dir, 02775, true);
		umask($old);
		if (!is_dir($dir)) {
			throw new BackupObjectsException('The objects directory ' . $dir . ' could not be created.');
		}
		@chmod($dir, 02775);
		if (function_exists('posix_getgrnam') && ($grp = @posix_getgrnam('www-data'))) {
			@chgrp($dir, $grp['gid']);
		}
	}

	/** Object name in backup storage, relative to the profile's base key. */
	public static function object_relname($epoch, $name) {
		return self::DIR . '/' . $epoch . '/' . $name . self::OBJECT_SUFFIX;
	}

	/** An epoch envelope's name in backup storage: envelope.json, or a re-sealed one by name. */
	public static function envelope_relname($epoch, $name = self::ENVELOPE_NAME) {
		return self::DIR . '/' . $epoch . '/' . $name;
	}

	/**
	 * Where a reader fetches an epoch's envelope for a given index: the one
	 * the run re-sealed to its recovery key when the index names one
	 * ('envelopes'), else the epoch's own envelope.json. A re-seal is written
	 * beside the original, never over it, so a reader that always took
	 * envelope.json would open only with the keys of the epoch's birth.
	 */
	public static function envelope_relname_in(array $index, $epoch) {
		$name = (string)($index['envelopes'][(string)$epoch] ?? '');
		return self::envelope_relname($epoch, ($name !== '' && self::is_envelope_name($name)) ? $name : self::ENVELOPE_NAME);
	}

	/**
	 * The envelope each epoch should be read from, for this run's index: an
	 * epoch re-sealed to the current recovery key (by this run, or one before
	 * it, as the listing shows) names that file. Epochs whose own
	 * envelope.json is already the current one are left out.
	 *
	 * @param array $resealed epoch ids this run re-sealed
	 * @param array $listed   epoch => file names its folder holds (the shelf's 'envelope_names')
	 */
	public static function current_envelope_names(array $plan, array $resealed, array $listed) {
		try {
			$current = self::resealed_envelope_name((string)($plan['recovery_fpr'] ?? ''));
		} catch (BackupObjectsException $e) {
			return array();
		}
		$out = array();
		foreach ($listed as $id => $names) {
			if (in_array($current, (array)$names, true)) { $out[(string)$id] = $current; }
		}
		foreach ($resealed as $id) { $out[(string)$id] = $current; }
		ksort($out);
		return $out;
	}

	/**
	 * The manager profile's listing: it never lists backup storage, so the
	 * envelope names it knows are the ones its request linked, one per epoch
	 * (the newest there, chosen by the management node). epoch => [file name],
	 * the shape current_envelope_names() reads. A link whose path does not end
	 * in an envelope name is left out.
	 */
	public static function envelope_names_from_links(array $links) {
		$out = array();
		foreach ($links as $id => $url) {
			$name = basename((string)parse_url((string)$url, PHP_URL_PATH));
			if (self::is_envelope_name($name)) { $out[(string)$id] = array($name); }
		}
		return $out;
	}

	/** The name an envelope re-sealed to this recovery fingerprint goes up under. */
	public static function resealed_envelope_name($fingerprint) {
		$hex = strtolower(substr(preg_replace('/[^0-9a-fA-F]/', '', (string)$fingerprint), 0, 16));
		if (strlen($hex) !== 16) {
			throw new BackupObjectsException('A re-sealed envelope is named by a recovery fingerprint, and none was given.');
		}
		return 'envelope-' . $hex . '.json';
	}

	/** Whether a file in an epoch's folder is one of its envelopes. */
	public static function is_envelope_name($file) {
		return (string)$file === self::ENVELOPE_NAME || preg_match(self::RESEALED_ENVELOPE_PATTERN, (string)$file) === 1;
	}

	// --------------------------------------------------------------- cipher

	/**
	 * Encrypt $src to $dst in the stock openssl format, streaming a megabyte at
	 * a time. Returns ['bytes', 'sha256'] of the ciphertext — what the index
	 * records and what a fetched object is checked against.
	 */
	public static function encrypt_file($src, $dst, $data_key) {
		$in = @fopen($src, 'rb');
		if (!$in) {
			throw new BackupObjectsException('Cannot read ' . basename($src) . ' to encrypt it.');
		}
		$old = umask(0077);
		$out = @fopen($dst, 'wb');
		umask($old);
		if (!$out) {
			fclose($in);
			throw new BackupObjectsException('Cannot write the encrypted object to ' . basename($dst) . '.');
		}
		$hash = hash_init('sha256');
		$bytes = 0;
		$emit = function ($chunk) use ($out, $hash, &$bytes) {
			if ($chunk === '') { return; }
			if (fwrite($out, $chunk) !== strlen($chunk)) {
				throw new BackupObjectsException('Short write while encrypting an object.');
			}
			hash_update($hash, $chunk);
			$bytes += strlen($chunk);
		};

		try {
			$salt = random_bytes(self::SALT_BYTES);
			list($key, $iv) = self::derive($data_key, $salt);
			$emit(self::SALT_MAGIC . $salt);

			// Every chunk but the last is a whole number of blocks, encrypted
			// without padding and chained by hand: the next chunk's IV is the
			// last block of this one. The final chunk carries the PKCS7 padding,
			// so the whole stream is exactly what one openssl_encrypt() of the
			// file would have produced — and what `openssl enc` produces.
			$pending = '';
			while (!feof($in)) {
				$read = fread($in, self::CHUNK_BYTES);
				if ($read === false) {
					throw new BackupObjectsException('Read failed while encrypting ' . basename($src) . '.');
				}
				$pending .= $read;
				$whole = strlen($pending) - (strlen($pending) % 16);
				if ($whole > 0 && !feof($in)) {
					$block = substr($pending, 0, $whole);
					$pending = (string)substr($pending, $whole);
					$ct = openssl_encrypt($block, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
					if ($ct === false) {
						throw new BackupObjectsException('Encryption failed.');
					}
					$iv = substr($ct, -16);
					$emit($ct);
				}
			}
			$ct = openssl_encrypt($pending, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
			if ($ct === false) {
				throw new BackupObjectsException('Encryption failed.');
			}
			$emit($ct);
		} catch (\Throwable $e) {
			fclose($in);
			fclose($out);
			@unlink($dst);
			throw $e;
		}
		fclose($in);
		if (!fclose($out)) {
			@unlink($dst);
			throw new BackupObjectsException('Could not finish writing the encrypted object.');
		}
		return array('bytes' => $bytes, 'sha256' => hash_final($hash));
	}

	/**
	 * Decrypt an object written by encrypt_file() or by `openssl enc -aes-256-cbc
	 * -salt -pbkdf2`. Returns the plaintext byte count. A wrong key or a
	 * damaged object USUALLY fails on the final block's padding and throws —
	 * but CBC carries no integrity check, so about one wrong key in 256 lands
	 * on valid padding and returns garbage. A caller must check the plaintext
	 * against what it expects (size, hash) before trusting it; the restore and
	 * the verifier both do.
	 */
	public static function decrypt_file($src, $dst, $data_key) {
		$in = @fopen($src, 'rb');
		if (!$in) {
			throw new BackupObjectsException('Cannot read ' . basename($src) . ' to decrypt it.');
		}
		$header = fread($in, strlen(self::SALT_MAGIC) + self::SALT_BYTES);
		if (!is_string($header) || strlen($header) !== 16 || substr($header, 0, 8) !== self::SALT_MAGIC) {
			fclose($in);
			throw new BackupObjectsException(basename($src) . ' is not an encrypted object (no Salted__ header).');
		}
		list($key, $iv) = self::derive($data_key, substr($header, 8));

		$old = umask(0077);
		$out = @fopen($dst, 'wb');
		umask($old);
		if (!$out) {
			fclose($in);
			throw new BackupObjectsException('Cannot write the decrypted object to ' . basename($dst) . '.');
		}
		$bytes = 0;
		try {
			// Hold the last block back until EOF: it is the only one whose
			// padding is removed.
			$pending = '';
			while (!feof($in)) {
				$read = fread($in, self::CHUNK_BYTES);
				if ($read === false) {
					throw new BackupObjectsException('Read failed while decrypting ' . basename($src) . '.');
				}
				$pending .= $read;
				if (feof($in)) { break; }
				$whole = strlen($pending) - (strlen($pending) % 16) - 16;
				if ($whole > 0) {
					$block = substr($pending, 0, $whole);
					$pending = (string)substr($pending, $whole);
					$pt = openssl_decrypt($block, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
					if ($pt === false) {
						throw new BackupObjectsException('Decryption failed.');
					}
					$iv = substr($block, -16);
					fwrite($out, $pt);
					$bytes += strlen($pt);
				}
			}
			if (strlen($pending) < 16 || strlen($pending) % 16 !== 0) {
				throw new BackupObjectsException(basename($src) . ' is truncated: its length is not a whole number of blocks.');
			}
			$pt = openssl_decrypt($pending, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
			if ($pt === false) {
				throw new BackupObjectsException('That key does not open ' . basename($src) . ', or the object is damaged.');
			}
			fwrite($out, $pt);
			$bytes += strlen($pt);
		} catch (\Throwable $e) {
			fclose($in);
			fclose($out);
			@unlink($dst);
			throw $e;
		}
		fclose($in);
		fclose($out);
		return $bytes;
	}

	/** Key and IV the way `openssl enc -pbkdf2` derives them: one PBKDF2 call, 48 bytes, split. */
	private static function derive($data_key, $salt) {
		$material = hash_pbkdf2('sha256', (string)$data_key, $salt, self::PBKDF2_ITERATIONS, 48, true);
		return array(substr($material, 0, 32), substr($material, 32, 16));
	}

	// ---------------------------------------------------------------- epoch

	/** Epoch id for an epoch starting at this UTC time. */
	public static function epoch_id($utc = null) {
		$utc = $utc ?: gmdate('Y-m-d H:i:s');
		return self::EPOCH_PREFIX . gmdate('Ymd_His', strtotime($utc . ' UTC'));
	}

	/**
	 * Why a new epoch starts, or '' to keep the current one. Pure: the stored
	 * epoch record, the current recovery fingerprint, and whether the site key
	 * opens the stored envelope are all passed in.
	 *
	 *   none                 no epoch yet
	 *   recovery_rotated     the epoch's envelope is sealed to a recovery key
	 *                        that is no longer this site's — the same test a
	 *                        chain applies (BackupChain::should_start_new)
	 *   envelope_unopenable  the site key cannot open it (lost or re-minted) —
	 *                        degrade to a new epoch, never fail every run; a
	 *                        run stores again what an epoch like that holds
	 *                        (unopened_epochs())
	 *   objects_missing      backup storage was proven not to hold an object
	 *                        stored under it, or the object has other bytes by
	 *                        now; what is stored again goes under a new epoch,
	 *                        since a fresh encryption written to the same key
	 *                        would not be the ciphertext the backup sets
	 *                        naming it recorded, and they would read as whole
	 *
	 * @param array $lost_epochs epoch ids an object stored under has to be stored again
	 */
	public static function epoch_decision(?array $stored, $current_fpr, $opens, array $lost_epochs = array()) {
		if (!$stored || empty($stored['id']) || empty($stored['envelope']['recipients'])) {
			return 'none';
		}
		if ($current_fpr !== null && $current_fpr !== '') {
			$epoch_fpr = '';
			foreach ($stored['envelope']['recipients'] as $r) {
				if (($r['kind'] ?? '') === 'recovery') {
					$epoch_fpr = (string)($r['fingerprint'] ?? '');
				}
			}
			if (!hash_equals((string)$current_fpr, $epoch_fpr)) {
				return 'recovery_rotated';
			}
		}
		if (!$opens) {
			return 'envelope_unopenable';
		}
		if (in_array((string)$stored['id'], array_map('strval', $lost_epochs), true)) {
			return 'objects_missing';
		}
		return '';
	}

	/** The node's record of the current epoch, or null. */
	public static function read_epoch(array $plan) {
		$path = self::dir($plan) . '/' . self::EPOCH_FILE;
		if (!is_file($path)) {
			return null;
		}
		$data = json_decode((string)@file_get_contents($path), true);
		return (is_array($data) && !empty($data['id']) && is_array($data['envelope'] ?? null)) ? $data : null;
	}

	/**
	 * The current epoch: its id and its data key, minting a new one when the
	 * rules say so. The envelope goes to backup storage BEFORE the node records the
	 * epoch, so an epoch the node names is always one backup storage can open.
	 *
	 * Returns ['id', 'data_key', 'envelope', 'reason'] — reason is '' when the
	 * epoch was kept.
	 *
	 * @param array $lost_epochs epoch ids an object stored under has to be stored again (held()'s 'lost_epochs')
	 */
	public static function epoch(array $plan, array $lost_epochs = array()) {
		// One at a time, reading what the one before decided: the offload tick and
		// a run can come to it together.
		return self::with_lock(self::dir($plan) . '/' . self::EPOCH_FILE, function () use ($plan, $lost_epochs) {
			return self::decide_epoch($plan, $lost_epochs);
		});
	}

	/** epoch(), for the one that holds the lock. */
	private static function decide_epoch(array $plan, array $lost_epochs): array {
		$stored = self::read_epoch($plan);
		$data_key = null;
		$opens = false;
		if ($stored) {
			try {
				$data_key = BackupEnvelope::open_as_site($stored['envelope']);
				$opens = true;
			} catch (\Throwable $e) {
				error_log('BackupObjects: the epoch envelope did not open with the site key (' . $e->getMessage() . '); starting a new epoch.');
			}
		}
		$reason = self::epoch_decision($stored, (string)($plan['recovery_fpr'] ?? ''), $opens, $lost_epochs);
		if ($reason === '') {
			return array('id' => $stored['id'], 'data_key' => $data_key, 'envelope' => $stored['envelope'], 'reason' => '');
		}
		if ($reason === 'recovery_rotated') {
			error_log('BackupObjects: the recovery key changed since epoch ' . $stored['id'] . ' started; starting a new epoch sealed to the current key.');
		}
		if ($reason === 'objects_missing') {
			error_log('BackupObjects: objects stored under epoch ' . $stored['id'] . ' are missing from backup storage or have changed since; storing them again under a new epoch.');
		}

		$id   = self::epoch_id();
		if ($stored && strcmp($id, (string)$stored['id']) <= 0
				&& preg_match('/(\d{4})(\d\d)(\d\d)_(\d\d)(\d\d)(\d\d)$/', (string)$stored['id'], $t)) {
			// Two epochs never share a name, and the later one sorts after: one
			// second on from the one before, when the clock is not past it.
			$id = self::epoch_id(gmdate('Y-m-d H:i:s', strtotime("$t[1]-$t[2]-$t[3] $t[4]:$t[5]:$t[6] UTC") + 1));
		}
		$mint = BackupEnvelope::mint($id, $plan['recipients']);
		self::upload_envelope($plan, $id, $mint['envelope']);
		self::write_epoch($plan, $id, $mint['envelope']);
		return array('id' => $id, 'data_key' => $mint['data_key'], 'envelope' => $mint['envelope'], 'reason' => $reason);
	}

	private static function write_epoch(array $plan, $id, array $envelope) {
		$path = self::dir($plan) . '/' . self::EPOCH_FILE;
		$json = json_encode(array('id' => $id, 'envelope' => $envelope), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
		$tmp = $path . '.' . getmypid() . '.tmp';
		if (@file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $path)) {
			@unlink($tmp);
			throw new BackupObjectsException('Could not record the epoch at ' . $path . '.');
		}
		@chmod($path, 0664);
	}

	/**
	 * Put an epoch envelope in backup storage: a new epoch, one re-sealed on
	 * rotation, or the current epoch's on a destination that lacks it (a site
	 * that switched targets keeps its epoch, and the new target needs the
	 * envelope that opens what is stored there).
	 */
	public static function upload_envelope(array $plan, $id, array $envelope, $name = self::ENVELOPE_NAME) {
		$tmp = self::tmp_dir($plan) . '/' . $id . '-' . $name . '.' . getmypid();
		if (@file_put_contents($tmp, BackupEnvelope::encode($envelope)) === false) {
			throw new BackupObjectsException('Could not write the epoch envelope for upload.');
		}
		try {
			self::put($plan, self::envelope_relname($id, $name), $tmp, 'application/json');
		} catch (S3ObjectExistsException $e) {
			// That envelope is in backup storage already, and is not written again.
		} finally {
			@unlink($tmp);
		}
	}

	/**
	 * After a recovery-key rotation: every epoch envelope in backup storage
	 * sealed to another recovery key, and openable with the site key, is
	 * re-sealed to the current recipients and uploaded beside it as
	 * envelope-{fpr}.json — the same data key, the current recipients. Nothing
	 * is re-encrypted and nothing is overwritten: the envelope it was re-sealed
	 * from stays, and still opens with the key it was sealed to.
	 * Epochs the site key cannot open are returned under 'unopenable' for
	 * Recovery Readiness to report; the run stores their objects again
	 * (unopened_epochs()).
	 *
	 * @param array $envelopes epoch id => decoded envelope, as read from backup storage
	 */
	public static function reseal_epochs(array $plan, array $envelopes) {
		$current = (string)($plan['recovery_fpr'] ?? '');
		$resealed = array();
		$unopenable = array();
		foreach ($envelopes as $id => $envelope) {
			$fpr = '';
			foreach (($envelope['recipients'] ?? array()) as $r) {
				if (($r['kind'] ?? '') === 'recovery') { $fpr = (string)($r['fingerprint'] ?? ''); }
			}
			if ($current === '' || hash_equals($current, $fpr)) {
				continue;
			}
			try {
				$data_key = BackupEnvelope::open_as_site($envelope);
			} catch (\Throwable $e) {
				$unopenable[] = (string)$id;
				continue;
			}
			try {
				$rebuilt = BackupEnvelope::build($data_key, (string)$id, $plan['recipients']);
				self::upload_envelope($plan, (string)$id, $rebuilt, self::resealed_envelope_name($current));
				$resealed[] = (string)$id;
				$stored = self::read_epoch($plan);
				if ($stored && $stored['id'] === (string)$id) {
					self::write_epoch($plan, (string)$id, $rebuilt);
				}
			} catch (\Throwable $e) {
				error_log('BackupObjects: could not re-seal epoch ' . $id . ': ' . $e->getMessage());
			}
		}
		return array('resealed' => $resealed, 'unopenable' => $unopenable);
	}

	/**
	 * The epochs, of these envelopes, that this machine's own key does not
	 * open (epoch id => decoded envelope, as envelopes_site() or
	 * envelopes_from_links() read them). A site's key is replaced when it is
	 * lost, and a site restored on another machine has another: what was
	 * stored under an epoch sealed to the key before opens only with a
	 * recovery key, so the site can neither check it nor bring it back by
	 * itself. A run stores those objects again under the epoch it has now
	 * (held_under()). An epoch whose envelope was not read is not judged.
	 */
	public static function unopened_epochs(array $envelopes): array {
		$out = array();
		foreach ($envelopes as $id => $envelope) {
			try {
				BackupEnvelope::open_as_site((array)$envelope);
			} catch (\Throwable $e) {
				$out[] = (string)$id;
			}
		}
		return $out;
	}

	/** The entries of a held set that sit under one of these epochs: name => entry. Pure. */
	public static function held_under(array $held, array $epochs): array {
		$set = array_fill_keys(array_map('strval', $epochs), true);
		$out = array();
		foreach ($held as $name => $entry) {
			if (isset($set[(string)($entry['epoch'] ?? '')])) { $out[$name] = $entry; }
		}
		return $out;
	}

	/**
	 * Fetch and decode one envelope of every epoch the site's backup storage
	 * lists: the one re-sealed to the current recovery key when there is one,
	 * else envelope.json.
	 */
	public static function envelopes_site(array $plan, array $shelf) {
		$out = array();
		list($creds, $bucket, $base) = self::destination($plan);
		$current = '';
		try {
			$current = self::resealed_envelope_name((string)($plan['recovery_fpr'] ?? ''));
		} catch (BackupObjectsException $e) {
			// No current fingerprint: read the epochs' own envelopes.
		}
		foreach (array_keys($shelf['envelopes'] ?? array()) as $id) {
			$names = (array)($shelf['envelope_names'][$id] ?? array());
			$name = ($current !== '' && in_array($current, $names, true)) ? $current : self::ENVELOPE_NAME;
			$tmp = self::tmp_dir($plan) . '/env-' . getmypid();
			try {
				$resp = S3Signer::get_to_file($creds, $bucket, '/' . ltrim($base . self::envelope_relname($id, $name), '/'), $tmp);
				if ((int)($resp['status'] ?? 0) === 200) {
					$out[$id] = BackupEnvelope::read_sidecar($tmp);
				}
			} catch (\Throwable $e) {
				error_log('BackupObjects: could not read the envelope of epoch ' . $id . ': ' . $e->getMessage());
			} finally {
				@unlink($tmp);
			}
		}
		return $out;
	}

	/** Fetch and decode epoch envelopes by link — the manager profile's way of reading them. */
	public static function envelopes_from_links(array $plan, array $links) {
		$out = array();
		foreach ($links as $id => $url) {
			$tmp = self::tmp_dir($plan) . '/env-' . getmypid();
			try {
				if (isset(self::$test_hooks['fetch'])) {
					$ok = (bool)call_user_func(self::$test_hooks['fetch'], $url, $tmp);
				} else {
					$got = BackupFetch::fetch($url, $tmp, 65536);
					$ok = !empty($got['ok']);
				}
				if ($ok) {
					$out[(string)$id] = BackupEnvelope::read_sidecar($tmp);
				} else {
					error_log('BackupObjects: the envelope link of epoch ' . $id . ' could not be fetched.');
				}
			} catch (\Throwable $e) {
				error_log('BackupObjects: could not read the envelope of epoch ' . $id . ': ' . $e->getMessage());
			} finally {
				@unlink($tmp);
			}
		}
		return $out;
	}

	/**
	 * The manager profile's enabled marker. Written by the first manager run
	 * whose request carried the object store; until it exists the manager
	 * profile does not hold bytes, so a node whose management node has not
	 * been upgraded behaves as it always did. Leaving the management node
	 * removes it.
	 */
	public static function mark_enabled(array $plan) {
		$path = self::dir($plan) . '/' . basename(BackupProfile::OBJECTS_ENABLED_MARKER);
		if (!is_file($path)) {
			@file_put_contents($path, gmdate('Y-m-d\TH:i:s\Z') . "\n");
			@chmod($path, 0664);
		}
	}

	public static function clear_enabled($base_dir) {
		$path = BackupProfile::output_dir(BackupProfile::MANAGER, $base_dir) . '/' . BackupProfile::OBJECTS_ENABLED_MARKER;
		if (is_file($path)) {
			@unlink($path);
		}
	}

	// ------------------------------------------------------ what is held

	/**
	 * Read the objects/ prefix of the site's backup storage into backup storage picture:
	 * ['objects' => name => ['epoch', 'object_bytes', 'last_modified'],
	 *  'envelopes' => epoch id => true]. One request per thousand objects.
	 */
	public static function listing_site(array $plan) {
		list($creds, $bucket, $base) = self::destination($plan);
		$prefix = $base . self::DIR . '/';
		return self::parse_listing(S3Signer::list($creds, $bucket, ltrim($prefix, '/')), ltrim($prefix, '/'));
	}

	/**
	 * Backup storage picture from a raw listing. Pure. Anything not
	 * objects/{epoch}/{name} is ignored, where a name is a stored file name
	 * (no slash) or one namespace segment and a file ('mailbox/12.eml').
	 * 'envelopes' marks each epoch that has one; 'envelope_names' lists them.
	 * 'objects' has one entry a name, its copy under the latest epoch; 'at'
	 * has every copy there is, 'epoch/name' => bytes, because a name can sit
	 * under more than one epoch (it changed, or was stored again).
	 */
	public static function parse_listing(array $objects, $prefix) {
		$out = array('objects' => array(), 'envelopes' => array(), 'envelope_names' => array(), 'at' => array());
		$prefix = ltrim((string)$prefix, '/');
		foreach ($objects as $obj) {
			$key = ltrim((string)($obj['key'] ?? ''), '/');
			if ($prefix !== '' && strpos($key, $prefix) !== 0) { continue; }
			$at = self::location_of(substr($key, strlen($prefix)));
			if ($at === null) { continue; }
			$epoch = $at['epoch'];
			if ($at['envelope']) {
				$out['envelopes'][$epoch] = true;
				$out['envelope_names'][$epoch][] = $at['file'];
				continue;
			}
			$name = $at['name'];
			$out['at'][$epoch . '/' . $name] = (int)($obj['size'] ?? 0);
			$out['objects'][$name] = array(
				'epoch'         => $epoch,
				'object_bytes'  => (int)($obj['size'] ?? 0),
				'last_modified' => (string)($obj['last_modified'] ?? ''),
			);
		}
		return $out;
	}

	/**
	 * What a key under objects/ is, from the part after 'objects/': one of an
	 * epoch's envelopes, ['epoch', 'envelope' => true, 'name' => '', 'file'], or an object,
	 * ['epoch', 'envelope' => false, 'name'] where the name is a stored file
	 * name or one namespace segment and a file ('mailbox/12.eml'). Null for
	 * anything else. The one reading of the layout every listing uses. Pure.
	 */
	public static function location_of($rel) {
		$parts = explode('/', ltrim((string)$rel, '/'));
		if (count($parts) === 3 && preg_match(self::NAMESPACE_PATTERN, $parts[1])) {
			$parts = array($parts[0], $parts[1] . '/' . $parts[2]);
		}
		if (count($parts) !== 2 || strpos($parts[0], self::EPOCH_PREFIX) !== 0 || $parts[1] === '' || substr($parts[1], -1) === '/') {
			return null;
		}
		list($epoch, $file) = $parts;
		if (self::is_envelope_name($file)) {
			return array('epoch' => $epoch, 'envelope' => true, 'name' => '', 'file' => $file);
		}
		if (substr($file, -strlen(self::OBJECT_SUFFIX)) !== self::OBJECT_SUFFIX || strlen($file) === strlen(self::OBJECT_SUFFIX)) {
			return null;
		}
		return array('epoch' => $epoch, 'envelope' => false, 'name' => substr($file, 0, -strlen(self::OBJECT_SUFFIX)));
	}

	/**
	 * Now, by the clock that times an offload (the database's), as a row holds
	 * it: what an object's 'since' is compared with.
	 */
	public static function as_of(): string {
		return (string)DbConnector::get_instance()->get_db_link()->query('SELECT clock_timestamp()::timestamp(6)')->fetchColumn();
	}

	/**
	 * Is what an entry holds still this object? An object whose bytes can change
	 * under its name says since when they may be what they are ('since': its last
	 * offload; '' for one that never changes), and an entry says as of when it
	 * was right. One with no such time (written before entries had one) is
	 * judged by the object's length, where its record has it: sealing and
	 * opening both change that. Pure.
	 */
	public static function is_current(array $entry, array $obj): bool {
		$as_of = (string)($entry['as_of'] ?? '');
		if ($as_of !== '') {
			return (string)($obj['since'] ?? '') <= $as_of;
		}
		$size = (int)($obj['size'] ?? 0);
		return $size <= 0 || (int)$entry['object_bytes'] === self::stored_bytes($size);
	}

	/** The size of the object encrypt_file() makes of this many bytes: header, salt, and 1 to 16 bytes of padding. */
	public static function stored_bytes(int $plain): int {
		return strlen(self::SALT_MAGIC) + self::SALT_BYTES + (intdiv($plain, 16) + 1) * 16;
	}

	/**
	 * The held set an index describes: every entry it marks stored, keyed by
	 * name, with epoch, bytes, hash, and as of when. Pure.
	 */
	public static function held_from_index(?array $index) {
		$out = array();
		foreach (($index['objects'] ?? array()) as $e) {
			if (empty($e['stored']) || empty($e['name'])) { continue; }
			$out[(string)$e['name']] = self::entry($e, (string)($e['as_of'] ?? $index['as_of'] ?? ''));
		}
		return $out;
	}

	/** A held entry from its record. 'as_of' is there only when the record has one. */
	private static function entry(array $e, string $as_of): array {
		return array(
			'epoch'         => (string)($e['epoch'] ?? ''),
			'object_bytes'  => (int)($e['object_bytes'] ?? 0),
			'object_sha256' => (string)($e['object_sha256'] ?? ''),
		) + ($as_of !== '' ? array('as_of' => $as_of) : array());
	}

	/**
	 * What backup storage holds, for this run: names with epoch, size and hash.
	 *
	 * Site profile: the listing is the authority on presence and size; hashes
	 * come from the newest index in backup storage (fetched by key) and from
	 * held.json (what the tick stored since); a name both record is taken from
	 * the one that is right as of later. The copy either records is held
	 * when the listing shows it where it is recorded, at its recorded size,
	 * whatever later copy of the name there is. An object the listing shows with
	 * no hash from either source is reported under 'unhashed' — the run
	 * re-stores it if it can, which costs one upload and is the price of a
	 * lost record, never the store.
	 *
	 * Manager profile: the newest manager index, by link, union held.json.
	 * No link means nothing is held.
	 *
	 * Either way, an object backup storage was proven not to hold is not held,
	 * so the run stores it again: the site profile proves it itself, an object
	 * its previous index names that its listing lacks; the manager profile is
	 * told, by the locations its request carries from the management node's
	 * complete listing of this same destination (missing_locations()). Those
	 * epochs come back as 'lost_epochs', for epoch().
	 *
	 * Nor is one that holds other bytes than the object has by now
	 * (is_current()), whichever profile: 'outdated', its epoch with the lost ones.
	 *
	 * @param string $previous_index_key full bucket key of the newest index this
	 *                                   profile committed, or '' when none is known
	 * @param array  $objects            the enumerated cloud objects
	 * @param string $as_of              when they were enumerated: what is held was right then
	 * @return array ['held' => name => entry, 'shelf' => listing picture|null,
	 *                'unhashed' => [names], 'index_read' => bool,
	 *                'file' => name => entry, held.json as it was read,
	 *                'lost' => [epoch/name], 'lost_epochs' => [epoch ids],
	 *                'lost_entries' => name => the held entry a proven-missing
	 *                location took out of 'held' (manager profile),
	 *                'outdated' => name => the held entry of an object that changed since]
	 */
	public static function held(array $plan, $previous_index_key = '', array $objects = array(), string $as_of = '') {
		$picture = self::held_there($plan, $previous_index_key) + array('outdated' => array());
		foreach ($objects as $obj) {
			$name = (string)$obj['name'];
			if (!isset($picture['held'][$name])) { continue; }
			if (!self::is_current($picture['held'][$name], $obj)) {
				$picture['outdated'][$name] = $picture['held'][$name];
				$picture['lost_epochs'][] = $picture['held'][$name]['epoch'];
				unset($picture['held'][$name]);
			} elseif ($as_of !== '') {
				$picture['held'][$name]['as_of'] = $as_of;
			}
		}
		$picture['lost_epochs'] = array_values(array_unique($picture['lost_epochs']));
		return $picture;
	}

	/** held() by name alone: what is there, whatever has become of the objects since. */
	private static function held_there(array $plan, $previous_index_key) {
		$held_file = self::read_held($plan) ?: array();
		$from_index = array();
		$index_read = false;
		$shelf = null;

		if (($plan['objects_source'] ?? 'listing') === 'index') {
			$url = (string)($plan['objects_index_url'] ?? '');
			if ($url !== '') {
				$index = self::fetch_index_url($plan, $url);
				if ($index !== null) {
					$from_index = self::held_from_index($index);
					$index_read = true;
				}
			}
			$held = $from_index + $held_file;
			$lost = array();
			$lost_entries = array();
			foreach (self::missing_locations($plan) as $loc) {
				list($epoch, $name) = explode('/', $loc, 2);
				if (isset($held[$name]) && $held[$name]['epoch'] === $epoch) {
					$lost_entries[$name] = $held[$name];
					unset($held[$name]);
				}
				$lost[] = $loc;
			}
			return array('held' => $held, 'shelf' => null, 'unhashed' => array(), 'index_read' => $index_read, 'file' => $held_file,
				'lost_entries' => $lost_entries) + self::lost_answer($lost);
		}

		$shelf = self::listing_site($plan);
		if ($previous_index_key !== '') {
			$index = self::fetch_index_key($plan, $previous_index_key);
			if ($index !== null) {
				$from_index = self::held_from_index($index);
				$index_read = true;
			}
		}
		$known = $held_file + $from_index;
		// Named by both: the later record. held.json is the later one when the
		// tick stored since the index, and the earlier one when a run was cut
		// off after its index was in backup storage and before it wrote the
		// file. Taken from the file then, the next run would store again over
		// the very copies that finished backup's index names.
		foreach ($from_index as $name => $entry) {
			if ((string)($entry['as_of'] ?? '') > (string)($known[$name]['as_of'] ?? '')) { $known[$name] = $entry; }
		}
		$held = array();
		$unhashed = array();
		// What the previous index recorded stored that the listing lacks: lost.
		// Lacks at the place recorded: a later copy of the name elsewhere
		// (it changed since, or another machine stored it) takes nothing away.
		$lost = array();
		foreach ($from_index as $name => $entry) {
			if (!isset($shelf['at'][$entry['epoch'] . '/' . $name])) {
				$lost[] = $entry['epoch'] . '/' . $name;
			}
		}
		foreach ($shelf['objects'] as $name => $seen) {
			$entry = $known[$name] ?? null;
			// The copy on record is the one held, wherever else the name sits:
			// it is there, at the size recorded. Judged by the latest epoch
			// alone, a copy another machine stored later under a key of its
			// own would hide this machine's good one, and each would store
			// the other's files again on every run.
			if ($entry && $entry['object_sha256'] !== ''
				&& ($shelf['at'][$entry['epoch'] . '/' . $name] ?? -1) === (int)$entry['object_bytes']) {
				$held[$name] = $entry;
				continue;
			}
			// Present, but its hash is unknown or its record disagrees with
			// what is there: hold it by what backup storage says, hashless, and let
			// the run replace it where it can.
			$held[$name] = array('epoch' => $seen['epoch'], 'object_bytes' => (int)$seen['object_bytes'], 'object_sha256' => '');
			$unhashed[] = $name;
		}
		return array('held' => $held, 'shelf' => $shelf, 'unhashed' => $unhashed, 'index_read' => $index_read, 'file' => $held_file,
			'lost_entries' => array()) + self::lost_answer($lost);
	}

	/** held()'s 'lost' and 'lost_epochs' from a list of epoch/name locations. Pure. */
	private static function lost_answer(array $lost) {
		$lost = array_values(array_unique($lost));
		sort($lost);
		$epochs = array();
		foreach ($lost as $loc) {
			$epochs[strstr($loc, '/', true)] = true;
		}
		return array('lost' => $lost, 'lost_epochs' => array_keys($epochs));
	}

	/**
	 * The locations (epoch/name) a manager request says backup storage was
	 * proven not to hold, as the plan carries them (missing_from_request()),
	 * when they were proven for the destination this run writes to; array()
	 * otherwise. A listing of another destination proves nothing here.
	 */
	public static function missing_locations(array $plan) {
		$m = $plan['objects_missing'] ?? null;
		if (!is_array($m) || ($m['destination'] ?? '') === '' || $m['destination'] !== self::held_destination($plan)) {
			return array();
		}
		return (array)($m['locations'] ?? array());
	}

	/** Most locations a request may name; a request naming more is not read at all. */
	const MISSING_MAX = 20000;

	/**
	 * A manager request's objects_missing — {space: id, locations: [epoch/name]},
	 * what the management node's complete listing of that space proved absent —
	 * as the plan carries it: ['destination' => 'space:{id}', 'locations' => [...]],
	 * or null when there is none or any part of it is not readable. Each
	 * location is one the layout allows (location_of()). Pure.
	 */
	public static function missing_from_request($raw) {
		if (!is_array($raw) || !is_array($raw['locations'] ?? null) || (int)($raw['space'] ?? 0) <= 0
			|| count($raw['locations']) > self::MISSING_MAX) {
			return null;
		}
		$out = array();
		foreach ($raw['locations'] as $loc) {
			if (!is_string($loc)) { return null; }
			$at = self::location_of($loc . self::OBJECT_SUFFIX);
			if ($at === null || $at['envelope'] || $at['epoch'] . '/' . $at['name'] !== $loc) { return null; }
			$out[$loc] = true;
		}
		return array('destination' => 'space:' . (int)$raw['space'], 'locations' => array_keys($out));
	}

	/**
	 * held.json, or null when the profile has none for the destination this
	 * plan writes to. A file that names another destination, or none (written
	 * before files named one), describes storage this run does not write to:
	 * trusting it would skip objects the new destination never received.
	 */
	public static function read_held(array $plan) {
		$record = self::read_held_record(self::dir($plan) . '/' . self::HELD_FILE);
		if ($record === null || $record['destination'] === null || $record['destination'] !== self::held_destination($plan)) {
			return null;
		}
		return $record['objects'];
	}

	/** The destination a plan's held.json describes, as the chain rule names it; '' when the plan has no target. */
	public static function held_destination(array $plan) {
		return (string)BackupRunner::destination_of_plan($plan);
	}

	/** A held.json's objects, whichever destination it describes, or null when there is none. */
	public static function read_held_file($path) {
		$record = self::read_held_record($path);
		return $record === null ? null : $record['objects'];
	}

	/**
	 * A held.json whole: ['destination' => string|null, 'objects' => name => entry],
	 * or null when there is none. destination is null for a file that names none.
	 */
	private static function read_held_record($path) {
		if (!is_file($path)) {
			return null;
		}
		$data = json_decode((string)@file_get_contents($path), true);
		if (!is_array($data) || !is_array($data['objects'] ?? null)) {
			return null;
		}
		$out = array();
		foreach ($data['objects'] as $name => $e) {
			$out[(string)$name] = self::entry($e, (string)($e['as_of'] ?? ''));
		}
		$destination = (isset($data['destination']) && is_string($data['destination'])) ? $data['destination'] : null;
		return array('destination' => $destination, 'objects' => $out);
	}

	/** The objects a held.json on disk holds for this destination, or array() when it describes another. */
	private static function held_on_disk($path, $destination) {
		$record = self::read_held_record($path);
		return ($record !== null && $record['destination'] === $destination) ? $record['objects'] : array();
	}

	/**
	 * Rewrite held.json — what a run does at its end — from what the run held
	 * and stored. The tick keeps storing while a run is going, and each of
	 * its stores adds an entry the run's picture of backup storage predates; those
	 * entries are kept. $seen_names is what the file named when the run read
	 * it: an entry the file has now that was not there then is the tick's,
	 * and goes in; anything the run's set lacks that WAS there then is
	 * dropped, which is what a rewrite is for. Entries of a file that describes
	 * another destination are nobody's here, and are dropped.
	 *
	 * $as_of is when the run enumerated the objects: an entry in the file from
	 * after it is the tick's, of an object that changed while the run was going,
	 * and stays, unless the run wrote that same place in backup storage.
	 */
	public static function write_held(array $plan, array $held, array $seen_names = array(), string $as_of = '') {
		$path = self::dir($plan) . '/' . self::HELD_FILE;
		$destination = self::held_destination($plan);
		$seen = array_fill_keys(array_map('strval', $seen_names), true);
		self::with_lock($path, function () use ($path, $held, $seen, $destination, $as_of) {
			foreach (self::held_on_disk($path, $destination) as $name => $entry) {
				$newer = isset($held[$name]) && $as_of !== '' && ($entry['as_of'] ?? '') > $as_of && $entry['epoch'] !== $held[$name]['epoch'];
				if ($newer || (!isset($held[$name]) && !isset($seen[$name]))) {
					$held[$name] = $entry;
				}
			}
			self::write_held_file($path, $held, $destination);
		});
	}

	/** Add one entry — what the tick does after a store, under the same lock the run writes under. */
	public static function held_add(array $plan, $name, array $entry) {
		$path = self::dir($plan) . '/' . self::HELD_FILE;
		$destination = self::held_destination($plan);
		self::with_lock($path, function () use ($path, $name, $entry, $destination) {
			$held = self::held_on_disk($path, $destination);
			$held[(string)$name] = self::entry(array('epoch' => $entry['epoch'], 'object_bytes' => $entry['bytes'],
				'object_sha256' => $entry['sha256']), (string)($entry['as_of'] ?? ''));
			self::write_held_file($path, $held, $destination);
		});
	}

	private static function write_held_file($path, array $held, $destination) {
		ksort($held);
		$json = json_encode(array('version' => self::HELD_VERSION, 'updated' => gmdate('Y-m-d\TH:i:s\Z'),
			'destination' => (string)$destination, 'objects' => $held), JSON_UNESCAPED_SLASHES);
		$tmp = $path . '.' . getmypid() . '.tmp';
		if (@file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $path)) {
			@unlink($tmp);
			throw new BackupObjectsException('Could not write ' . $path . '.');
		}
		@chmod($path, 0664);
	}

	private static function with_lock($path, callable $fn) {
		$lock = @fopen($path . '.lock', 'c');
		if ($lock) { @chmod($path . '.lock', 0664); flock($lock, LOCK_EX); }
		try {
			return $fn();
		} finally {
			if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
		}
	}

	// ------------------------------------------------------------- retired

	/**
	 * A run that examined the epoch envelopes writes down the ones it could not
	 * re-seal: sealed to a recovery key that is no longer this site's, and not
	 * openable with the site key either. Those objects open only with the
	 * retired key until a run has stored them again; Recovery Readiness says so from
	 * this file rather than by reading backup storage on a page load. An empty list
	 * is written too — the fact that every epoch opens is a fact.
	 */
	public static function write_retired_epochs(array $plan, array $unopenable) {
		$path = self::dir($plan) . '/' . self::RETIRED_FILE;
		$epochs = array_values(array_unique(array_map('strval', $unopenable)));
		sort($epochs);
		$json = json_encode(array('version' => 1, 'noted' => gmdate('Y-m-d\TH:i:s\Z'), 'epochs' => $epochs), JSON_UNESCAPED_SLASHES);
		$tmp = $path . '.' . getmypid() . '.tmp';
		if (@file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $path)) {
			@unlink($tmp);
			throw new BackupObjectsException('Could not write ' . $path . '.');
		}
		@chmod($path, 0664);
	}

	/** retired-epochs.json of a profile named by base directory. */
	public static function retired_path_for($profile, $base_dir) {
		return BackupProfile::output_dir($profile, $base_dir) . '/' . self::DIR . '/' . self::RETIRED_FILE;
	}

	/** The epoch ids a retired-epochs.json names, or array() when there is none. */
	public static function read_retired_file($path) {
		if (!is_file($path)) {
			return array();
		}
		$data = json_decode((string)@file_get_contents($path), true);
		return (is_array($data) && is_array($data['epochs'] ?? null)) ? array_map('strval', $data['epochs']) : array();
	}

	/**
	 * For Recovery Readiness: across these profiles, the epochs only a retired
	 * recovery key opens and what sits in them — objects and bytes, from each
	 * profile's held.json. Pure over two files per profile.
	 *
	 * @return array ['epochs' => [ids], 'count' => int, 'bytes' => int]
	 */
	public static function retired_summary(array $profiles, $base_dir) {
		$out = array('epochs' => array(), 'count' => 0, 'bytes' => 0);
		foreach ($profiles as $profile) {
			$retired = self::read_retired_file(self::retired_path_for($profile, $base_dir));
			if (!$retired) { continue; }
			$set = array_fill_keys($retired, true);
			foreach ($retired as $id) { $out['epochs'][$id] = true; }
			foreach ((array)self::read_held_file(self::held_path_for($profile, $base_dir)) as $e) {
				if (isset($set[(string)($e['epoch'] ?? '')])) {
					$out['count']++;
					$out['bytes'] += (int)($e['object_bytes'] ?? 0);
				}
			}
		}
		$out['epochs'] = array_keys($out['epochs']);
		sort($out['epochs']);
		return $out;
	}

	// ---------------------------------------------------------------- index

	/** Read an index off a signed link (manager profile). Null when it cannot be read. */
	private static function fetch_index_url(array $plan, $url) {
		$tmp = self::tmp_dir($plan) . '/index-' . getmypid() . '.json.gz';
		try {
			if (isset(self::$test_hooks['fetch'])) {
				$ok = (bool)call_user_func(self::$test_hooks['fetch'], $url, $tmp);
			} else {
				$got = BackupFetch::fetch($url, $tmp, self::INDEX_MAX_BYTES);
				$ok = !empty($got['ok']);
				if (!$ok) { error_log('BackupObjects: the objects index link could not be fetched: ' . ($got['error'] ?? '')); }
			}
			return $ok ? self::read_index_file($tmp) : null;
		} catch (\Throwable $e) {
			error_log('BackupObjects: the objects index could not be read: ' . $e->getMessage());
			return null;
		} finally {
			@unlink($tmp);
		}
	}

	/** Read an index off the site's backup storage by key. Null when it is not there. */
	public static function fetch_index_key(array $plan, $key) {
		list($creds, $bucket) = self::destination($plan);
		$tmp = self::tmp_dir($plan) . '/index-' . getmypid() . '.json.gz';
		try {
			$resp = S3Signer::get_to_file($creds, $bucket, '/' . ltrim($key, '/'), $tmp);
			if ((int)($resp['status'] ?? 0) !== 200) {
				return null;
			}
			return self::read_index_file($tmp);
		} catch (\Throwable $e) {
			error_log('BackupObjects: the previous objects index could not be read: ' . $e->getMessage());
			return null;
		} finally {
			@unlink($tmp);
		}
	}

	/** Decode a gzipped index file. Throws when it is not one. */
	public static function read_index_file($path) {
		$raw = @file_get_contents($path);
		if ($raw === false) {
			throw new BackupObjectsException('Could not read the objects index at ' . basename($path) . '.');
		}
		return self::decode_index($raw, basename($path));
	}

	/** Decode gzipped index bytes. Throws when they are not an index. */
	public static function decode_index($raw, $label = 'the objects index') {
		$json = @gzdecode((string)$raw);
		if ($json === false) {
			throw new BackupObjectsException($label . ' is not a gzipped objects index.');
		}
		$data = json_decode($json, true);
		if (!is_array($data) || (int)($data['version'] ?? 0) !== self::INDEX_VERSION || !is_array($data['objects'] ?? null)) {
			throw new BackupObjectsException($label . ' is not a readable objects index.');
		}
		return $data;
	}

	/**
	 * The index: every cloud blob, with whether it is stored. Pure.
	 *
	 * @param array $objects the enumerated cloud objects
	 * @param array $held    name => entry, what backup storage held before this run
	 * @param array $stored  name => entry, what this run stored
	 * @param array $envelopes epoch => envelope file to read it from (current_envelope_names())
	 * @param string $as_of   when the objects were enumerated; an entry of another time says its own, '' when unknown
	 */
	public static function build_index(array $plan, $run_label, array $objects, array $held, array $stored, array $envelopes = array(),
	                                   string $as_of = '') {
		$entries = array();
		$epochs = array();
		foreach ($objects as $obj) {
			$name = (string)$obj['name'];
			$e = $stored[$name] ?? $held[$name] ?? null;
			$entries[] = array(
				'name'          => $name,
				'epoch'         => $e ? (string)$e['epoch'] : '',
				'object_bytes'  => $e ? (int)$e['object_bytes'] : 0,
				'object_sha256' => $e ? (string)$e['object_sha256'] : '',
				'stored'        => (bool)$e,
			) + ($e && ($e['as_of'] ?? '') !== $as_of ? array('as_of' => (string)($e['as_of'] ?? '')) : array());
			if ($e && $e['epoch'] !== '') { $epochs[(string)$e['epoch']] = true; }
		}
		ksort($epochs);
		return array(
			'version' => self::INDEX_VERSION,
			'profile' => (string)$plan['profile'],
			'run'     => (string)$run_label,
			'created' => gmdate('Y-m-d\TH:i:s\Z'),
			'epochs'  => array_keys($epochs),
			'objects' => $entries,
		) + ($as_of !== '' ? array('as_of' => $as_of) : array())
			+ ($envelopes ? array('envelopes' => array_intersect_key($envelopes, $epochs)) : array());
	}

	/** Write an index as a gzipped artifact and describe it for the manifest. */
	public static function write_index(array $index, $path) {
		$json = json_encode($index, JSON_UNESCAPED_SLASHES);
		if ($json === false) {
			throw new BackupObjectsException('Could not encode the objects index.');
		}
		$gz = gzencode($json . "\n", 6);
		$tmp = $path . '.' . getmypid() . '.tmp';
		$old = umask(0077);
		$ok = @file_put_contents($tmp, $gz);
		umask($old);
		if ($ok === false || !@rename($tmp, $path)) {
			@unlink($tmp);
			throw new BackupObjectsException('Could not write the objects index to ' . $path . '.');
		}
		@chmod($path, 0600);
		return array(
			'name'   => basename($path),
			'path'   => $path,
			'bytes'  => (int)filesize($path),
			'sha256' => hash_file('sha256', $path),
			'kind'   => 'objects',
		);
	}

	/** Every stored entry of an index, keyed by name. Pure. */
	public static function index_entries(array $index) {
		return self::held_from_index($index);
	}

	// ------------------------------------------------------------ enumerate

	/**
	 * Every offloaded blob, from every storage profile that can describe its
	 * rows for backup. Each: id, name, original (the local path the original
	 * occupies or would), paths (every local path original and variants use),
	 * remote_key, content_type, visibility; since and size, for is_current().
	 */
	public static function cloud_objects() {
		if (isset(self::$test_hooks['enumerator'])) {
			return (array)call_user_func(self::$test_hooks['enumerator']);
		}
		$out = array();
		foreach (StorageProfileRegistry::present() as $profile) {
			if (!method_exists($profile, 'backupObjects')) { continue; }
			foreach ($profile->backupObjects() as $obj) {
				$out[] = $obj;
			}
		}
		return $out;
	}

	/**
	 * The archive's exclude list: every local path of every cloud blob,
	 * relative to the project directory, one per line. Pure. Paths outside the
	 * project directory cannot be in the archive and are left out.
	 */
	public static function exclude_lines(array $objects, $project_dir) {
		$root = rtrim((string)$project_dir, '/') . '/';
		$lines = array();
		foreach ($objects as $obj) {
			foreach (($obj['paths'] ?? array()) as $path) {
				$path = (string)$path;
				if (strpos($path, $root) !== 0) { continue; }
				$rel = substr($path, strlen($root));
				if ($rel !== '' && strpos($rel, "\n") === false) {
					$lines[$rel] = true;
				}
			}
		}
		return array_keys($lines);
	}

	/** Write the exclude file for the files engine; '' when there is nothing to exclude. */
	public static function write_exclude_file(array $plan, array $objects, $project_dir) {
		$lines = self::exclude_lines($objects, $project_dir);
		if (!$lines) {
			return '';
		}
		$path = self::dir($plan) . '/.exclude-' . getmypid();
		if (@file_put_contents($path, implode("\n", $lines) . "\n") === false) {
			throw new BackupObjectsException('Could not write the archive exclude list at ' . $path . '.');
		}
		@chmod($path, 0640);
		return $path;
	}

	// ---------------------------------------------------------------- store

	/**
	 * Put one object in backup storage: under the offload engine's per-row lock,
	 * encrypt the source with the epoch key to objects/tmp, upload it, unlink
	 * the ciphertext. Returns ['epoch', 'bytes', 'sha256'], or null when the
	 * row's lock is held by someone else (the tick is pushing it right now —
	 * the next run takes it).
	 *
	 * The lock is what keeps two encryptions of one file — salted differently
	 * — from both being uploaded, the later PUT winning in backup storage while the
	 * index recorded the earlier hash. Advisory locks are re-entrant within a
	 * session, so the tick, which already holds its row's lock, takes it again
	 * here without waiting.
	 */
	public static function store_object(array $plan, array $epoch, array $obj, $source) {
		$stored = null;
		CloudOffloadEngine::holdingFreeRow(self::table_of($obj), (int)$obj['id'], function () use (&$stored, $plan, $epoch, $obj, $source) {
			$stored = self::store_held_object($plan, $epoch, $obj, $source);
		});
		return $stored;
	}

	/** The table a cloud object's row is in. */
	private static function table_of(array $obj): string {
		return (string)($obj['table'] ?? 'fbb_file_blobs');
	}

	private static function store_held_object(array $plan, array $epoch, array $obj, $source): array {
		$tmp = self::tmp_dir($plan) . '/' . self::tmp_name((string)$obj['name']) . self::OBJECT_SUFFIX;
		try {
			$enc = self::encrypt_file($source, $tmp, $epoch['data_key']);
			try {
				self::put($plan, self::object_relname($epoch['id'], $obj['name']), $tmp);
			} catch (S3ObjectExistsException $e) {
				// Already in backup storage under this epoch — a run that failed
				// after storing it, or a held picture that lost it. Nothing there
				// is written twice; what is there is recorded as stored.
				if ((int)$e->bytes <= 0 || (int)$e->bytes === (int)$enc['bytes']) {
					return array('epoch' => $epoch['id'], 'bytes' => (int)$e->bytes, 'sha256' => (string)$e->sha256);
				}
				// Of another length: the object as it was before it changed.
				$epoch = self::epoch($plan, array($epoch['id']));
				$enc = self::encrypt_file($source, $tmp, $epoch['data_key']);
				self::put($plan, self::object_relname($epoch['id'], $obj['name']), $tmp);
			}
			return array('epoch' => $epoch['id'], 'bytes' => (int)$enc['bytes'], 'sha256' => $enc['sha256']);
		} finally {
			@unlink($tmp);
		}
	}

	/**
	 * What a store step takes, in order, each as [object, has local bytes]:
	 * every object not held, or held and named in $replace; local originals
	 * first, then the ones to fetch from the file store. Behind all of those,
	 * in the same two groups, come the ones named in $later (name =>
	 * anything): copies made again of what backup storage does hold, which
	 * take what the budget leaves. Reads only whether an original is on disk.
	 */
	public static function store_queue(array $objects, array $held, array $replace = array(), array $later = array()): array {
		$replace = array_fill_keys($replace, true);
		$groups = array(array(), array(), array(), array());
		foreach ($objects as $obj) {
			$name = (string)$obj['name'];
			if (isset($held[$name]) && !isset($replace[$name])) { continue; }
			$is_local = !empty($obj['original']) && is_file($obj['original']);
			$groups[(isset($later[$name]) ? 2 : 0) + ($is_local ? 0 : 1)][] = array($obj, $is_local);
		}
		return array_merge($groups[0], $groups[1], $groups[2], $groups[3]);
	}

	/**
	 * The run's store step: every cloud blob not held, one at a time, inside
	 * one budget of bytes and seconds, in store_queue()'s order: local
	 * originals first; then blobs with no local bytes, fetched one at a time
	 * from the file store (catch-up for files offloaded before the store
	 * existed); then, the same way, the copies made again of what backup
	 * storage does hold ($later). What the budget leaves is indexed
	 * `stored: false`, or under the copy from before, and taken next run.
	 *
	 * One object failing to store is logged and left for the next run. Every
	 * shelf write failing is not one bad object, it is a shelf that cannot be
	 * written, and the run fails so that it is seen — unless all that failed
	 * were copies made again ($later): backup storage holds those, and one
	 * that cannot be made again must not stop the backup of everything else,
	 * tonight and every night after. A catch-up fetch failing
	 * — the file store unreachable, or an object it no longer has — is a fact
	 * about the file store, counted and reported, never a reason to fail the
	 * backup of everything else.
	 *
	 * @param callable|null $epoch_fn returns the epoch on first need, so a run
	 *                                with nothing to store mints none
	 * @param array $later name => anything: objects not in $held that backup
	 *                     storage does hold a copy of, to be stored behind the rest
	 * @return array ['stored' => name => entry, 'attempted' => n, 'failed' => n,
	 *                'fetch_failed' => n, 'busy' => n, 'budget_hit' => bool,
	 *                'bytes' => n, 'catchup_left' => n]
	 */
	public static function store_missing(array $plan, callable $epoch_fn, array $objects, array $held,
	                                     $budget_bytes, $budget_seconds, array $replace = array(), array $later = array()) {
		$queue = self::store_queue($objects, $held, $replace, $later);

		$result = array('stored' => array(), 'attempted' => 0, 'failed' => 0, 'fetch_failed' => 0, 'busy' => 0,
			'budget_hit' => false, 'bytes' => 0, 'catchup_left' => 0);
		if (!$queue) {
			return $result;
		}
		// Failures to store what backup storage has no copy of at all.
		$failed_unheld = 0;
		$epoch = null;
		$started = time();

		foreach ($queue as $i => $item) {
			list($obj, $is_local) = $item;
			if ($result['bytes'] >= $budget_bytes || (time() - $started) >= $budget_seconds) {
				$result['budget_hit'] = true;
				$result['catchup_left'] += $is_local ? 0 : 1;
				continue;
			}
			$result['attempted']++;
			$plain_tmp = '';
			if (!$is_local) {
				$plain_tmp = self::tmp_dir($plan) . '/' . self::tmp_name((string)$obj['name']) . '.plain';
				try {
					self::fetch_from_store($obj, $plain_tmp);
				} catch (\Throwable $e) {
					@unlink($plain_tmp);
					$result['fetch_failed']++;
					$result['catchup_left']++;
					error_log('BackupObjects: could not fetch ' . $obj['name'] . ' from the file store to copy it to backup storage: ' . $e->getMessage());
					continue;
				}
			}
			// The epoch is minted only once there is a plaintext to encrypt:
			// a run whose every catch-up fetch fails leaves no envelope-only
			// epoch in backup storage. A failure here is backup storage refusing the
			// envelope, and it propagates: the run fails, as any shelf write
			// failing before the first object does.
			if ($epoch === null) {
				try {
					$epoch = $epoch_fn();
				} finally {
					if ($epoch === null && $plain_tmp !== '') { @unlink($plain_tmp); }
				}
			}
			try {
				$r = self::store_object($plan, $epoch, $obj, $is_local ? $obj['original'] : $plain_tmp);
				if ($r === null) {
					$result['busy']++;
					continue;
				}
				$result['stored'][(string)$obj['name']] = array(
					'epoch' => $r['epoch'], 'object_bytes' => $r['bytes'], 'object_sha256' => $r['sha256']);
				$result['bytes'] += (int)$r['bytes'];
			} catch (\Throwable $e) {
				$result['failed']++;
				if (!isset($later[(string)$obj['name']])) { $failed_unheld++; }
				$result['catchup_left'] += $is_local ? 0 : 1;
				error_log('BackupObjects: could not store ' . $obj['name'] . ': ' . $e->getMessage());
			} finally {
				if ($plain_tmp !== '') { @unlink($plain_tmp); }
			}
		}

		if (!$result['stored'] && $failed_unheld > 0) {
			throw new BackupObjectsException(
				'None of the ' . $result['failed'] . ' offloaded files this run tried to copy to backup storage '
				. 'could be stored. Backup storage cannot be written; see the error log for the provider\'s answer.');
		}
		return $result;
	}

	/**
	 * A temporary's file name for an object: flat and of fixed length, so a
	 * namespaced name needs no directory and a long one fits.
	 */
	private static function tmp_name($name) {
		return hash('sha256', (string)$name);
	}

	/**
	 * Bring one original down from the file store its row records, checked
	 * against what the store says it holds: once kept, the backup's copy is
	 * taken for current by its time and not looked at again.
	 */
	private static function fetch_from_store(array $obj, $sink) {
		if (isset(self::$test_hooks['catchup'])) {
			$driver = self::$test_hooks['catchup'];
		} else {
			$driver = CloudStorageDriverFactory::forTarget((int)($obj['target_id'] ?? 0));
		}
		if (!$driver) {
			throw new BackupObjectsException('no local copy, and no driver for the file store its record names');
		}
		CloudOffloadEngine::fetch($driver, (string)$obj['remote_key'], $sink);
		@chmod($sink, 0600);
	}

	// -------------------------------------------------------------- release

	/**
	 * May the local bytes of this object go? Only once every enabled profile's
	 * held set names it, as it is now (is_current()). A profile with no held set at all holds everything —
	 * a missing held.json means "no run has told us", not "nothing to wait
	 * for". With no profile enabled the answer is yes, as it always was. Pure.
	 *
	 * @param array $held_by_profile profile => (name => entry) | null when the profile has no held.json
	 */
	public static function may_release(array $held_by_profile, array $enabled, $name, array $obj = array()) {
		foreach ($enabled as $profile) {
			$set = $held_by_profile[$profile] ?? null;
			if (!is_array($set) || !isset($set[$name]) || !self::is_current($set[$name], $obj)) {
				return false;
			}
		}
		return true;
	}

	/** The held sets of the enabled profiles, read from disk, for may_release(). */
	public static function held_sets(array $enabled, $base_dir) {
		$out = array();
		foreach ($enabled as $profile) {
			$out[$profile] = self::read_held_file(self::held_path_for($profile, $base_dir));
		}
		return $out;
	}

	/**
	 * End of a run: release the local bytes of every cloud blob that every
	 * enabled profile now holds. Returns how many blobs were released.
	 *
	 * Each row is held and read again first: one that is being brought home or
	 * changed is left alone, and one that came home keeps its bytes, which are
	 * the only ones there are.
	 *
	 * @param array $objects cloud_objects()
	 */
	public static function release_waiting(array $objects, array $enabled, $base_dir) {
		if (!$objects) {
			return 0;
		}
		$sets = self::held_sets($enabled, $base_dir);
		$released = 0;
		foreach ($objects as $obj) {
			$present = false;
			foreach (($obj['paths'] ?? array()) as $p) {
				if (is_file($p)) { $present = true; break; }
			}
			if (!$present) {
				continue;
			}
			CloudOffloadEngine::holdingFreeRow(self::table_of($obj), (int)$obj['id'], function () use ($obj, $sets, $enabled, &$released) {
				$obj = self::as_it_is($obj);
				if ($obj === null || !self::may_release($sets, $enabled, (string)$obj['name'], $obj) || !self::store_has_this($obj)) {
					return;
				}
				foreach ($obj['paths'] as $p) {
					if (is_file($p)) { @unlink($p); }
				}
				$released++;
			});
		}
		return $released;
	}

	/**
	 * Does the file store hold an object as long as the local copy that is about
	 * to go? Asked of one whose bytes can change under its name only: a mail
	 * lowered by an earlier release has the opened copy here, and the store the
	 * sealed one that nobody can open any more.
	 */
	private static function store_has_this(array $obj): bool {
		if ((string)($obj['since'] ?? '') === '' || !is_file((string)$obj['original'])) {
			return true;
		}
		try {
			$driver = self::$test_hooks['catchup'] ?? CloudStorageDriverFactory::forTarget((int)$obj['target_id']);
			$head = $driver ? $driver->head((string)$obj['remote_key']) : null;
		} catch (\Throwable $e) {
			return false;
		}
		return $head !== null && (int)$head['size'] === filesize((string)$obj['original']);
	}

	/** A cloud object as its row describes it at this moment, or null when it is not in the file store any more. */
	private static function as_it_is(array $obj): ?array {
		if (isset(self::$test_hooks['enumerator'])) {
			foreach (self::cloud_objects() as $now) {
				if ($now['name'] === $obj['name']) { return $now; }
			}
			return null;
		}
		foreach (StorageProfileRegistry::present() as $profile) {
			if ($profile->table() === self::table_of($obj) && method_exists($profile, 'backupObject')) {
				return $profile->backupObject((int)$obj['id']);
			}
		}
		return null;
	}

	/**
	 * The offload tick, after the flip to `cloud`: store to the site's backup storage when
	 * the site profile is enabled, then say whether the engine may unlink the
	 * local bytes. Never throws — a failed store leaves the row `cloud` with
	 * its bytes, and the next site run's listing shows the object missing and
	 * stores it. Nothing is retried here.
	 *
	 * An object that was offloaded before, and came home, may be held already.
	 * If its bytes never change it is left at that; else these are taken to be
	 * others, and are stored beside the ones held, under another epoch.
	 */
	public static function after_offload(StorageProfile $profile, $id) {
		$enabled = BackupProfile::enabled();
		if (!$enabled) {
			return true;
		}
		if (!method_exists($profile, 'backupObject')) {
			// A consumer that cannot describe its rows for backup is not backed
			// up by the object store; its bytes go as they always did.
			return true;
		}
		$obj = $profile->backupObject((int)$id);
		if ($obj === null) {
			return true;
		}
		$name = (string)$obj['name'];
		$sets = array();
		if (in_array(BackupProfile::SITE, $enabled, true)) {
			try {
				$plan = self::$test_hooks['site_plan'] ?? BackupRunner::plan(array('profile' => BackupProfile::SITE));
				$entry = self::read_held($plan)[$name] ?? null;
				if ($entry === null || (string)($obj['since'] ?? '') !== '') {
					$as_of = self::as_of();
					$r = self::store_object($plan, self::epoch($plan, $entry ? array($entry['epoch']) : array()), $obj, $obj['original']);
					if ($r !== null) {
						self::held_add($plan, $name, $r + array('as_of' => $as_of));
					}
				}
			} catch (\Throwable $e) {
				error_log('BackupObjects: the offload tick could not copy ' . $name . ' to backup storage ('
					. $e->getMessage() . '); keeping its local bytes until a run stores it.');
			}
		}
		try {
			$base = isset(self::$test_hooks['site_plan']) ? self::$test_hooks['site_plan']['base_dir'] : BackupRunner::output_dir();
			$sets = self::held_sets($enabled, $base);
		} catch (\Throwable $e) {
			return false;
		}
		return self::may_release($sets, $enabled, $name, $obj);
	}

	// ------------------------------------------------------------ retention

	/**
	 * The objects an index names, keyed by shelf location (epoch/name) — the
	 * unit retention deletes. An object re-stored under a later epoch is a
	 * different location from its earlier copy, so the earlier copy is
	 * retired when nothing retained names it there. Pure.
	 */
	public static function index_locations(array $index) {
		$out = array();
		foreach (self::held_from_index($index) as $name => $e) {
			if ($e['epoch'] === '') { continue; }
			$out[$e['epoch'] . '/' . $name] = $e + array('name' => $name);
		}
		return $out;
	}

	/**
	 * Site shelf: delete every object the pruned runs' indexes name that no
	 * retained index names, and the envelopes of any epoch left with nothing
	 * else. A retained index that cannot be read ends the pass with nothing
	 * deleted.
	 *
	 * What could not be deleted — object lock still holds it (F8), or the
	 * provider refused — is remembered for this target (unpruned.json) and
	 * offered again by every later pass once its date has passed, through the
	 * same retained-index check, so an object a later run named again is kept
	 * and nothing is forgotten in the bucket.
	 *
	 * @param array $candidates epoch/name => entry (name, epoch, object_bytes, object_sha256), from the pruned indexes
	 * @param array $retained_keys bucket keys of the retained runs' indexes, newest first
	 * @param array|null $refused gains the reason for each thing that could not be deleted, object lock aside
	 * @return int objects deleted
	 */
	public static function prune_site(array $plan, array $candidates, array $retained_keys, $now = null, ?array &$refused = null) {
		$now = ($now === null) ? time() : (int)$now;
		$record = self::read_unpruned($plan);
		$tid = self::unpruned_target($plan);
		$mine = $record[$tid] ?? array('objects' => array(), 'epochs' => array());
		foreach ($mine['objects'] as $loc => $e) {
			if ((int)($e['until'] ?? 0) <= $now && !isset($candidates[$loc])) {
				$candidates[$loc] = $e;
			}
		}
		$due_epochs = array();
		foreach ($mine['epochs'] as $epoch => $until) {
			if ((int)$until <= $now) { $due_epochs[(string)$epoch] = true; }
		}
		if (!$candidates && !$due_epochs) {
			return 0;
		}
		// The newest index of each retained chain first; only a candidate absent
		// from all of those costs a read of an older index.
		foreach ($retained_keys as $key) {
			if (!$candidates) { break; }
			$index = self::fetch_index_key($plan, $key);
			if ($index === null) {
				// A retained run's index that cannot be read may be the only
				// one naming what remains: nothing goes this pass.
				error_log('BackupObjects: the objects index ' . $key . ' could not be read; no offloaded file is pruned this run.');
				$refused[] = 'the offloaded-files index ' . $key . ' could not be read';
				// The pruned runs that named these are gone from the records:
				// they are remembered, and the next pass offers them again.
				foreach ($candidates as $loc => $e) {
					$mine['objects'][$loc] = array('name' => (string)($e['name'] ?? substr($loc, strpos($loc, '/') + 1)),
						'epoch' => (string)$e['epoch'], 'until' => (int)min((int)($e['until'] ?? $now), $now));
				}
				$record[$tid] = $mine;
				self::write_unpruned($plan, $record);
				return 0;
			}
			foreach (array_keys(self::index_locations($index)) as $loc) {
				unset($candidates[$loc]);
				unset($mine['objects'][$loc]);   // named again: kept, no longer owed a delete
			}
		}
		list($creds, $bucket, $base) = self::destination($plan);
		$deleted = 0;
		$epochs = $due_epochs;
		foreach ($candidates as $loc => $e) {
			$name = (string)($e['name'] ?? substr($loc, strpos($loc, '/') + 1));
			$key = $base . self::object_relname((string)$e['epoch'], $name);
			$until = $now;
			try {
				$resp = S3Signer::delete($creds, $bucket, '/' . ltrim($key, '/'));
				$status = (int)($resp['status'] ?? 0);
				if ($status === S3Signer::LOCKED) {
					$until = (int)$resp['locked_until'];
					throw new BackupObjectsException('object lock holds it until ' . gmdate('Y-m-d H:i', $until) . ' UTC');
				}
				if (($status < 200 || $status >= 300) && $status !== 404) {
					throw new BackupObjectsException('HTTP ' . $status);
				}
				$deleted++;
				unset($mine['objects'][$loc]);
				$epochs[(string)$e['epoch']] = true;
			} catch (\Throwable $ex) {
				$mine['objects'][$loc] = array('name' => $name, 'epoch' => (string)$e['epoch'], 'until' => $until);
				error_log('BackupObjects: could not delete object ' . $name . ' yet (' . $ex->getMessage() . '); a later pass tries again.');
				if ($until <= $now) { $refused[] = 'could not delete ' . $key . ': ' . $ex->getMessage(); }
			}
		}
		foreach (array_keys($epochs) as $epoch) {
			unset($mine['epochs'][$epoch]);
			try {
				$left = S3Signer::list($creds, $bucket, ltrim($base . self::DIR . '/' . $epoch . '/', '/'));
				$envelopes = array();
				$only_envelope = true;
				foreach ($left as $o) {
					if (!self::is_envelope_name(basename((string)$o['key']))) { $only_envelope = false; break; }
					$envelopes[] = (string)$o['key'];
				}
				if ($only_envelope) {
					foreach ($envelopes as $key) {
						$resp = S3Signer::delete($creds, $bucket, '/' . ltrim($key, '/'));
						$status = (int)($resp['status'] ?? 0);
						if (($status < 200 || $status >= 300) && $status !== 404) {
							// A re-sealed envelope is written later than the runs:
							// its lock can outlast theirs. The epoch is tidied again.
							$mine['epochs'][$epoch] = max((int)($mine['epochs'][$epoch] ?? 0),
								$status === S3Signer::LOCKED ? (int)$resp['locked_until'] : $now);
							if ($status !== S3Signer::LOCKED) { $refused[] = 'could not delete ' . $key . ': HTTP ' . $status; }
						}
					}
				}
			} catch (\Throwable $ex) {
				$mine['epochs'][$epoch] = $now;
				error_log('BackupObjects: could not tidy epoch ' . $epoch . ': ' . $ex->getMessage());
				$refused[] = 'could not tidy ' . $epoch . ': ' . $ex->getMessage();
			}
		}
		if ($mine['objects'] || $mine['epochs']) {
			$record[$tid] = $mine;
		} else {
			unset($record[$tid]);
		}
		self::write_unpruned($plan, $record);
		return $deleted;
	}

	/** Target ids with deletes still owed (unpruned.json), for the retention pass to offer again. */
	public static function unpruned_targets(array $plan): array {
		return array_map('intval', array_keys(self::read_unpruned($plan)));
	}

	/** The key a plan's target is remembered under in unpruned.json: its id, or 0 for storage handed with the run. */
	private static function unpruned_target(array $plan): string {
		$t = $plan['target'] ?? null;
		return (string)(($t instanceof BackupTarget) ? (int)$t->key : 0);
	}

	/** target id => ['objects' => loc => [name, epoch, until], 'epochs' => epoch => until]. */
	private static function read_unpruned(array $plan): array {
		$raw = @file_get_contents(self::dir($plan) . '/' . self::UNPRUNED_FILE);
		$data = is_string($raw) ? json_decode($raw, true) : null;
		$out = array();
		foreach ((is_array($data) ? (array)($data['targets'] ?? array()) : array()) as $tid => $t) {
			$out[(string)$tid] = array('objects' => (array)($t['objects'] ?? array()), 'epochs' => (array)($t['epochs'] ?? array()));
		}
		return $out;
	}

	private static function write_unpruned(array $plan, array $record) {
		$path = self::dir($plan) . '/' . self::UNPRUNED_FILE;
		if (!$record) {
			@unlink($path);
			return;
		}
		$tmp = $path . '.' . getmypid() . '.tmp';
		if (@file_put_contents($tmp, json_encode(array('version' => 1, 'targets' => $record), JSON_UNESCAPED_SLASHES) . "\n") === false
				|| !@rename($tmp, $path)) {
			@unlink($tmp);
			error_log('BackupObjects: could not write ' . $path . '; deletes owed this pass are not remembered.');
		}
	}

	// ---------------------------------------------------------------- sweep

	/** Remove temporaries a budget or an interrupt left behind. */
	public static function sweep_tmp(array $plan) {
		$dir = rtrim($plan['output_dir'], '/') . '/' . self::DIR . '/' . self::TMP_DIR;
		if (!is_dir($dir)) {
			return 0;
		}
		$swept = 0;
		$cutoff = time() - self::TMP_MAX_AGE;
		foreach (glob($dir . '/*') ?: array() as $p) {
			if (is_file($p) && filemtime($p) < $cutoff && @unlink($p)) { $swept++; }
		}
		foreach (glob(rtrim($plan['output_dir'], '/') . '/' . self::DIR . '/.exclude-*') ?: array() as $p) {
			if (is_file($p) && filemtime($p) < $cutoff && @unlink($p)) { $swept++; }
		}
		return $swept;
	}

	// -------------------------------------------------------------- helpers

	/** The run's bucket, credentials and base key — the runner's own resolution. */
	/**
	 * Where this profile's objects live: the target's credentials, its bucket,
	 * and the base key `{prefix}/{slug}/{profile}/` every relative name hangs
	 * off. Public so the site's own Bring them back signs links to exactly
	 * where the store step put things.
	 *
	 * @return array [credentials, bucket, base key]
	 * @throws BackupObjectsException
	 */
	public static function destination(array $plan) {
		$target = $plan['target'];
		// What is written here is locked when the target says so (F8).
		$creds  = ($target instanceof BackupTarget) ? $target->write_credentials() : $target->get_credentials();
		if (empty($creds)) {
			throw new BackupObjectsException('The backup target has no stored credentials.');
		}
		$bucket = trim((string)$target->get('bkt_bucket'));
		if ($bucket === '') {
			throw new BackupObjectsException('The backup target has no bucket configured.');
		}
		$prefix = BackupTarget::normalise_prefix((string)$target->get('bkt_path_prefix'));
		$base = $prefix . '/' . $plan['slug'] . '/' . BackupProfile::path_segment($plan['profile']) . '/';
		return array($creds, $bucket, $base);
	}

	/** Upload one file to a relative name under the profile's base key, or throw with the provider's answer. */
	private static function put(array $plan, $relname, $local, $content_type = 'application/octet-stream') {
		list($creds, $bucket, $base) = self::destination($plan);
		$resp = S3Signer::put_file($creds, $bucket, '/' . ltrim($base . $relname, '/'), $local, $content_type);
		$status = (int)($resp['status'] ?? 0);
		if ($status < 200 || $status >= 300) {
			$msg = S3Signer::failure_text($resp);
			throw new BackupObjectsException('Upload of ' . basename($relname) . ' failed: ' . $msg);
		}
	}
}
