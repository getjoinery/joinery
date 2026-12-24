<?php
/**
 * BackupStaging — bringing one of this machine's own backups back from backup storage.
 *
 * Two scripts need the same thing and must not be allowed to drift: Prepare
 * (utils/stage_chain.php) stages a chain so a restore can be approved against
 * it, and Verify (utils/verify_backup.php) stages a chain or a standalone
 * backup so it can be opened and read without touching the site. Everything
 * that decides whether a byte is allowed onto this machine lives here, once,
 * so a verify can never fetch something a Prepare would refuse:
 *
 *   - the request shape (a chain id that is safe as a directory name, https
 *     links only, bare artifact names only, no key and no credential);
 *   - the manifest first, ledger-checked, and its chain id matched;
 *   - the artifact list taken from BackupChain::restore_plan, never from the
 *     caller;
 *   - every artifact fetched through BackupFetch, which checks it against the
 *     node-side upload ledger before and after the transfer;
 *   - the chain data key recovered from this machine's own site key and written
 *     restricted before content.
 *
 * A standalone backup is one archive that needs no other, named by its file
 * name. It has no manifest: its files are the archive, the key file beside it
 * and its offloaded-files index when it has one, all three named from the
 * archive's name, and its upload ledger entries carry no chain folder. A
 * script gets that form only by asking for it (parse_request's $standalone,
 * and functions of its own), so a chain's code never meets a request with no
 * chain in it.
 *
 * Every function here is pure over an explicit working directory; nothing
 * chooses where to work, and nothing prints. A failure is a
 * BackupStagingException whose code is the exit status the calling script
 * should use — 2 for a malformed request, 1 for a transfer, envelope or
 * integrity failure — and whose message is exactly what the script used to say.
 *
 * @version 1.12 - a standalone backup, by its archive's name: parse_request()'s third argument, open_standalone_key()
 *                 and fetch_standalone(); a chain is staged as before
 * @version 1.11 - an exception for want of disk carries the two numbers (BackupStagingException::$short)
 * @version 1.10 - write_chain_key() checks a tagged chain's tamper tags before it writes the key
 * @version 1.9 - prepare_workspace() names the owner of a workspace this run cannot write
 * @version 1.8 - recovery_box() carries the recipient's alg, so its opener knows the seal version
 * @version 1.7 - fetch_manifest() records the artifacts a matched manifest names that the ledger lacks, so a chain
 *                the site's previous server handed over stages here (B20); stage_key() stages a chain this
 *                machine's key does not open for its recovery key, which the restore's approval opens
 * @version 1.6 - fetch_object() places a namespaced object (offloaded mail) one folder down, as backup storage does
 * @version 1.5 - wanted() lists a plan's artifacts in restore order from BackupChain::plan_artifacts, so a
 *                version-2 chain's code, data and database kinds are staged as a version-1 chain's files are
 * @version 1.4 - an artifact the manifest needs with no link fails as `gone` (the links are a listing of
 *                backup storage), the outcome a link that answers 404 has
 * @version 1.3 - fetch_envelopes(), fetch_object() and fetch_index() stand alone, so the object
 *                restore (utils/restore_objects.php) brings objects back one at a time through the
 *                same checks a verify's sample passes; fetch_objects() composes them
 * @version 1.2 - offloaded files come back the same way (specs/implemented/backup_offloaded_files.md § Verification):
 *                link_map() is the shape of a map of epoch envelope links or object links, and
 *                fetch_objects() stages the envelopes a run's index names and a sample of its
 *                objects, each object checked against the index's size and hash — the index, not
 *                the ledger, is the record objects are checked against
 * @version 1.1 - wanted() lists the run's objects index with its dump and metadata, so a staged
 *                chain carries the record of which offloaded files were live at that run
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
require_once(PathHelper::getIncludePath('includes/BackupEnvelope.php'));
require_once(PathHelper::getIncludePath('includes/BackupFetch.php'));
require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));

class BackupStagingException extends Exception {

	/** Exit status for a request that could not be understood. */
	const MALFORMED = 2;

	/** Exit status for a transfer, envelope or integrity failure. */
	const FAILED = 1;

	/** @var array|null needs_bytes and free_bytes when the disk was too small; null for any other failure. */
	public $short;

	public function __construct($message, $code = self::FAILED, ?array $short = null) {
		parent::__construct($message, (int)$code);
		$this->short = $short;
	}
}

class BackupStaging {

	/** Name of the recovered chain data key inside a working directory. */
	const KEY_NAME = 'chain.key';

	/** The pattern BackupChain mints; it becomes a directory name. */
	const CHAIN_ID_PATTERN = '/^chain-[0-9_]+$/';

	/** Bounds on a run number a caller may name. */
	const MAX_SEQ = 100000;

	/**
	 * The one shape a link may be keyed by: a bare name that is safe as a file
	 * name and can never be a path. The agent's backupFileName pattern, byte
	 * for byte.
	 */
	const LINK_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]*$/';

	/** An epoch id (BackupObjects::epoch_id), the only key an envelope link may carry. */
	const EPOCH_ID_PATTERN = '/^epoch-[0-9]{8}_[0-9]{6}$/';

	/** The most object links one request may carry: a page (§ Restore), and far above a verify's sample. */
	const MAX_OBJECT_LINKS = 150;

	/** The largest epoch envelope a fetch will accept; a real one is under 2 KB. */
	const ENVELOPE_MAX_BYTES = 65536;

	/** Subdirectory of a working directory that staged offloaded files land in, epoch by epoch. */
	const OBJECTS_DIR = 'objects';

	/**
	 * Tests only: fn(string $url, string $sink, int $max_bytes): array{ok,error}
	 * in place of BackupFetch::fetch, which refuses anything but https.
	 */
	public static $fetch_for_tests = null;

	// -------------------------------------------------------------- request

	/**
	 * Understand a staging request.
	 *
	 * $config is the decoded JSON a script read from stdin. The keys every
	 * request must carry are chain_id, profile, manifest_url and artifact_urls;
	 * seq is optional; $extra names further optional keys a particular script
	 * accepts (verify adds 'level'). Anything else is refused, because the one
	 * map a caller is allowed to send is the one place it could smuggle a path,
	 * a key or a credential.
	 *
	 * $standalone says this caller can also stage a standalone backup. Such a
	 * request carries filename (the archive's bare name) in place of chain_id,
	 * and neither manifest_url nor seq; a request that carries both names, or
	 * neither, is refused. A caller that does not say so refuses filename like
	 * any other key it does not know.
	 *
	 * @return array ['chain_id','profile','manifest_url','artifact_urls','seq', ...extras], or for a
	 *               standalone backup ['filename','profile','artifact_urls', ...extras]
	 * @throws BackupStagingException code MALFORMED
	 */
	public static function parse_request($config, array $extra = array(), $standalone = false) {
		if (!is_array($config)) {
			throw new BackupStagingException('this run needs its configuration as JSON on stdin', BackupStagingException::MALFORMED);
		}

		$required = array('chain_id', 'profile', 'manifest_url', 'artifact_urls');
		$accepted = array_merge($required, array('seq'), $standalone ? array('filename') : array(), $extra);
		$unknown = array_diff(array_keys($config), $accepted);
		if ($unknown) {
			sort($unknown);
			throw new BackupStagingException(
				'configuration carries unrecognised key(s): ' . implode(', ', $unknown), BackupStagingException::MALFORMED);
		}

		$filename = $standalone ? self::requested_archive($config) : '';
		$chain_id = trim((string)($config['chain_id'] ?? ''));
		// It becomes a DIRECTORY NAME, so no separator and no dot is what keeps
		// the workspace inside the backup base.
		if ($filename === '' && !preg_match(self::CHAIN_ID_PATTERN, $chain_id)) {
			throw new BackupStagingException('that is not a chain id', BackupStagingException::MALFORMED);
		}
		if ($filename === '' && !BackupFetch::is_signed_url((string)($config['manifest_url'] ?? ''))) {
			throw new BackupStagingException("'manifest_url' must be an https URL", BackupStagingException::MALFORMED);
		}
		if (!is_array($config['artifact_urls'] ?? null) || !$config['artifact_urls']) {
			throw new BackupStagingException(
				"'artifact_urls' must be a map of artifact name to signed URL", BackupStagingException::MALFORMED);
		}

		try {
			$profile = BackupProfile::normalize((string)($config['profile'] ?? ''));
		} catch (BackupProfileException $e) {
			throw new BackupStagingException($e->getMessage(), BackupStagingException::MALFORMED);
		}

		$seq = (isset($config['seq']) && $config['seq'] !== '' && $config['seq'] !== null)
			? (int)$config['seq'] : null;
		if ($seq !== null && ($seq < 0 || $seq > self::MAX_SEQ)) {
			throw new BackupStagingException(
				'a chain run number must be between 0 and ' . self::MAX_SEQ, BackupStagingException::MALFORMED);
		}

		// Bare names only. A key with a separator in it would be the caller
		// naming a path again, through the one map it is allowed to send.
		$artifact_urls = array();
		foreach ($config['artifact_urls'] as $name => $url) {
			$name = (string)$name;
			if ($name !== basename($name) || $name === '' || $name === '.' || $name === '..') {
				throw new BackupStagingException(
					'an artifact link is keyed by a path rather than a name', BackupStagingException::MALFORMED);
			}
			if (!BackupFetch::is_signed_url((string)$url)) {
				throw new BackupStagingException(
					'the link for ' . $name . ' is not an https URL', BackupStagingException::MALFORMED);
			}
			$artifact_urls[$name] = (string)$url;
		}

		$out = ($filename !== '') ? array(
			'filename'      => $filename,
			'profile'       => $profile,
			'artifact_urls' => $artifact_urls,
		) : array(
			'chain_id'      => $chain_id,
			'profile'       => $profile,
			'manifest_url'  => trim((string)$config['manifest_url']),
			'artifact_urls' => $artifact_urls,
			'seq'           => $seq,
		);
		foreach ($extra as $key) {
			if (array_key_exists($key, $config)) {
				$out[$key] = $config[$key];
			}
		}
		return $out;
	}

	/**
	 * The archive a request names, or '' for a request that names a chain.
	 * Which one it is goes by the key that is there, never by an empty value:
	 * an empty filename is a bad archive name, not a chain.
	 *
	 * @throws BackupStagingException code MALFORMED
	 */
	private static function requested_archive(array $config) {
		$archive = array_key_exists('filename', $config);
		$chain   = array_key_exists('chain_id', $config);
		if ($archive && $chain) {
			throw new BackupStagingException('the request names both a chain (chain_id) and an archive (filename); '
				. 'it is about one backup', BackupStagingException::MALFORMED);
		}
		if (!$archive && !$chain) {
			throw new BackupStagingException('the request names no backup: it needs chain_id for a chain, '
				. 'or filename for a standalone backup', BackupStagingException::MALFORMED);
		}
		if (!$archive) {
			return '';
		}
		// The name lands as a file in the working directory, so it is held to
		// the shape a link may be keyed by; and only an encrypted archive has
		// the key file a verify opens it with.
		$name = $config['filename'];
		if (!is_string($name) || strlen($name) > 255 || !preg_match(self::LINK_NAME_PATTERN, $name)
				|| !BackupNaming::is_encrypted($name)) {
			throw new BackupStagingException("'filename' must be the name of an encrypted backup archive "
				. '(it ends in .tar.gz.enc or .sql.gz.enc, and is not a path)', BackupStagingException::MALFORMED);
		}
		foreach (array('manifest_url', 'seq') as $key) {
			if (array_key_exists($key, $config)) {
				throw new BackupStagingException("'" . $key . "' belongs to a chain, and this request names the archive "
					. $name, BackupStagingException::MALFORMED);
			}
		}
		return $name;
	}

	/**
	 * A map of links keyed by name, as a request carries one: every key must
	 * match $key_pattern (a bare name, or an epoch id), every value must be an
	 * https URL, and there may be at most $max of them. Absent or null is an
	 * empty map. Anything else is a malformed request.
	 *
	 * @throws BackupStagingException code MALFORMED
	 */
	public static function link_map($value, $what, $key_pattern = self::LINK_NAME_PATTERN, $max = self::MAX_OBJECT_LINKS) {
		if ($value === null) {
			return array();
		}
		if (!is_array($value)) {
			throw new BackupStagingException("'" . $what . "' must be a map of name to signed URL", BackupStagingException::MALFORMED);
		}
		if (count($value) > (int)$max) {
			throw new BackupStagingException("'" . $what . "' carries " . count($value) . ' links; at most ' . (int)$max
				. ' may travel in one request', BackupStagingException::MALFORMED);
		}
		$out = array();
		foreach ($value as $name => $url) {
			$name = (string)$name;
			if ($name === '' || strlen($name) > 255 || !preg_match($key_pattern, $name)) {
				throw new BackupStagingException("a link in '" . $what . "' is keyed by something that is not a name",
					BackupStagingException::MALFORMED);
			}
			if (!BackupFetch::is_signed_url((string)$url)) {
				throw new BackupStagingException('the link for ' . $name . ' is not an https URL', BackupStagingException::MALFORMED);
			}
			$out[$name] = (string)$url;
		}
		return $out;
	}

	// ------------------------------------------------------------ workspace

	/**
	 * Make the working directory, private. Idempotent: a resumed staging
	 * reuses what it has.
	 *
	 * @throws BackupStagingException
	 */
	public static function prepare_workspace($work) {
		if (!is_dir($work) && !@mkdir($work, 0700, true)) {
			// Exit 2, as stage_chain.php has always answered this: the request
			// named a workspace this machine cannot provide.
			throw new BackupStagingException(
				'could not make the restore workspace at ' . $work, BackupStagingException::MALFORMED);
		}
		if (!is_writable($work)) {
			$owner = function_exists('posix_getpwuid') ? (posix_getpwuid((int)@fileowner($work))['name'] ?? '?') : '?';
			throw new BackupStagingException(
				'the restore workspace at ' . $work . ' is owned by ' . $owner
				. ' and this run cannot write it; the host converger hands the backups folder to the web user',
				BackupStagingException::MALFORMED);
		}
		@chmod($work, 0700);
		return $work;
	}

	// ------------------------------------------------------------- manifest

	/**
	 * Fetch the chain manifest into $work and read it.
	 *
	 * First, because it names every artifact with the size and hash each must
	 * match, and carries the sealed data keys. A directory full of
	 * files-0003.tar.gz.enc without it is not a backup.
	 *
	 * Ledger-checked like everything else, and this one carries the most weight:
	 * the manifest's own hashes are only as trustworthy as the manifest, so a
	 * manifest served by a management node that had been compromised could
	 * bless whatever artifacts it liked. The ledger entry was written by this
	 * machine at upload time, which the management node has never been able to
	 * reach.
	 *
	 * @return array the decoded manifest, whose chain_id matches $chain_id
	 * @throws BackupStagingException
	 */
	public static function fetch_manifest($profile, $work, $chain_id, $manifest_url) {
		$got = BackupFetch::fetch_artifact(
			$profile, $work, $chain_id . '/' . BackupChain::MANIFEST_NAME, BackupChain::MANIFEST_NAME, $manifest_url);
		if (!$got['ok']) {
			throw new BackupStagingException('could not bring back the chain manifest: ' . $got['error'],
				BackupStagingException::FAILED, $got['short'] ?? null);
		}
		$manifest = self::read_manifest($work, $chain_id);
		// The manifest's bytes matched the ledger, so the artifacts it names
		// are the ones it fixes: a chain the site's previous server handed over
		// is recorded by its manifest alone (BackupLedger header).
		if (BackupLedger::record_manifest_artifacts($profile, $chain_id, $manifest) === false) {
			throw new BackupStagingException('could not record ' . $chain_id . '\'s artifacts in this machine\'s upload '
				. 'ledger (' . BackupLedger::dir() . '), so they cannot be checked as they arrive');
		}
		return $manifest;
	}

	/**
	 * Read the manifest already in $work and check it is the chain asked for.
	 *
	 * @throws BackupStagingException
	 */
	public static function read_manifest($work, $chain_id) {
		try {
			$manifest = BackupChain::read(rtrim($work, '/') . '/' . BackupChain::MANIFEST_NAME);
		} catch (Exception $e) {
			throw new BackupStagingException($e->getMessage());
		}
		if ((string)($manifest['chain_id'] ?? '') !== (string)$chain_id) {
			throw new BackupStagingException('the manifest at ' . $work . ' is for chain '
				. (string)($manifest['chain_id'] ?? '(unnamed)') . ', not ' . $chain_id);
		}
		return $manifest;
	}

	/**
	 * The restore plan for a run, or the refusal BackupChain gives.
	 *
	 * @throws BackupStagingException
	 */
	public static function plan(array $manifest, $seq = null) {
		try {
			return BackupChain::restore_plan($manifest, $seq);
		} catch (Exception $e) {
			throw new BackupStagingException($e->getMessage());
		}
	}

	/**
	 * The artifact names a restore of this plan needs, in the order they are
	 * applied (BackupChain::plan_artifacts): each tree kind from its full up to
	 * the chosen run, the database, then that run's metadata and objects index.
	 * From the plan, so the caller has no say in it.
	 */
	public static function wanted(array $plan) {
		$wanted = array();
		foreach (BackupChain::plan_artifacts($plan) as $item) {
			if (!empty($item['entry']['name'])) {
				$wanted[] = (string)$item['entry']['name'];
			}
		}
		return $wanted;
	}

	// ------------------------------------------------------------------ key

	/**
	 * Recover the chain data key from this machine's own site key and write it
	 * beside the artifacts.
	 *
	 * Every chain seals to the node as well as to the management node's recovery
	 * key precisely so that a node can open its own backups without anybody's
	 * private key travelling. A chain that does not open here belongs to a
	 * different machine, and that is a refusal, not a prompt for a better key.
	 *
	 * Written the way BackupRunner writes a run key: restricted before content,
	 * so there is no window in which a usable decryption key is readable by
	 * anything else on the machine.
	 *
	 * A chain whose key says it carries tamper tags has every run's tag checked
	 * first (BackupChain::verify_tags), and no key is written for one that
	 * fails.
	 *
	 * @return string path of the key file
	 * @throws BackupStagingException
	 */
	public static function write_chain_key(array $manifest, $work) {
		$key_path = rtrim($work, '/') . '/' . self::KEY_NAME;
		try {
			if (empty($manifest['envelope']) || !is_array($manifest['envelope'])) {
				throw new BackupEnvelopeException('This chain manifest carries no envelope, so there is no data key to recover.');
			}
			$data_key = BackupEnvelope::open_as_site($manifest['envelope']);
		} catch (Exception $e) {
			throw new BackupStagingException(
				'the chain envelope did not open with this machine\'s own backup key — '
				. 'this chain was taken by a different machine. ' . $e->getMessage() . "\n"
				. 'Restore it from a shell with the recovery key: backup_envelope.php open '
				. '--sidecar manifest.json --private <recovery key> (a chain from before tamper tags also needs '
				. '--manifest-sha256 <the hash recorded beside the run>)');
		}

		// A chain whose key says it carries tamper tags is checked against
		// them before the key is written, so a manifest that was altered stops
		// here: before an archive is downloaded, and with no key on disk.
		try {
			BackupChain::verify_tags($manifest, $data_key);
		} catch (BackupTagException $e) {
			sodium_memzero($data_key);
			throw new BackupStagingException('the chain manifest does not pass its tamper tags. ' . $e->getMessage());
		}

		$wrote = self::write_key($key_path, $data_key);
		sodium_memzero($data_key);
		if (!$wrote) {
			throw new BackupStagingException('could not write the recovered chain key');
		}
		return $key_path;
	}

	/** A recovered key to a file nothing else on this machine can read, restricted before content. */
	private static function write_key($key_path, $data_key): bool {
		$old_umask = umask(0077);
		$wrote = @file_put_contents($key_path, $data_key);
		umask($old_umask);
		if ($wrote === false) {
			return false;
		}
		@chmod($key_path, 0600);
		return true;
	}

	/** stage_key(): the chain key was recovered from this machine's own key. */
	const KEY_SITE = 'site';

	/** stage_key(): the chain opens only with the recovery key, which the restore's approval asks for. */
	const KEY_RECOVERY = 'recovery';

	/**
	 * Stage the chain's key for a restore: recovered from this machine's own
	 * key (write_chain_key), or, for a chain this machine did not make, left
	 * for the recovery key.
	 *
	 * A chain the site's previous server made is sealed to that server's own
	 * key, which never left it, and to the site's recovery key. No key is
	 * written for one: the restore's approval asks for the recovery key anyway,
	 * and the same step opens the chain's key in the browser (the agent's
	 * restore_chain). Any key file already in the workspace is removed, so
	 * the key a restore uses is always one of those two. A chain sealed to
	 * no recovery key is refused, as before.
	 *
	 * @return string KEY_SITE or KEY_RECOVERY
	 * @throws BackupStagingException
	 */
	public static function stage_key(array $manifest, $work) {
		try {
			self::write_chain_key($manifest, $work);
			return self::KEY_SITE;
		} catch (BackupStagingException $e) {
			if (self::recovery_box($manifest) === null) {
				throw $e;
			}
			@unlink(rtrim($work, '/') . '/' . self::KEY_NAME);
			return self::KEY_RECOVERY;
		}
	}

	/**
	 * The chain key's box sealed to the recovery key, as the manifest's
	 * envelope carries it: ['sealed' => base64, 'fingerprint' => hex,
	 * 'alg' => 'xwing' for a v2 box or '' for a v1 sealed box], or null.
	 */
	public static function recovery_box(array $manifest) {
		foreach ((array)($manifest['envelope']['recipients'] ?? array()) as $r) {
			if (is_array($r) && ($r['kind'] ?? '') === 'recovery' && !empty($r['sealed'])
				&& preg_match('/^[0-9a-f]{64}$/', (string)($r['fingerprint'] ?? ''))) {
				return array('sealed' => (string)$r['sealed'], 'fingerprint' => (string)$r['fingerprint'],
					'alg' => (string)($r['alg'] ?? ''));
			}
		}
		return null;
	}

	// ------------------------------------------------------------ artifacts

	/**
	 * Fetch every wanted artifact into $work, ledger-checked.
	 *
	 * An artifact already present and already matching the ledger is kept
	 * (a resumed staging should not re-pull gigabytes it has); one present but
	 * not matching is replaced. $progress, when given, is called with
	 * ('already staged'|'fetching', $name) before each artifact is handled.
	 *
	 * @return array ['fetched' => int, 'bytes' => int]
	 * @throws BackupStagingException
	 */
	public static function fetch_artifacts($profile, $work, $chain_id, array $wanted, array $artifact_urls,
	                                       $seq = null, ?callable $progress = null) {
		return self::fetch_set($profile, $work, (string)$chain_id . '/', $wanted, $artifact_urls,
			'this chain\'s manifest says run ' . (int)$seq . ' needs it', $progress);
	}

	/**
	 * One set of files into $work, each checked against the upload ledger under
	 * $ledger_prefix and its name. $needed_by ends the sentence for a file with
	 * no link: what says it is needed.
	 */
	private static function fetch_set($profile, $work, $ledger_prefix, array $wanted, array $artifact_urls,
	                                  $needed_by, ?callable $progress) {
		$work = rtrim($work, '/');
		$fetched = 0;
		$bytes   = 0;
		foreach ($wanted as $name) {
			if (!isset($artifact_urls[$name])) {
				// The links are signed from a listing of backup storage (the
				// management node's builder and the site's own launcher both), so
				// a name that is needed with no link is a name backup storage did
				// not hold when the request was signed — the same outcome as a
				// link that answers 404.
				throw new BackupStagingException('gone: ' . $name . ' is no longer in backup storage (no download link '
					. 'was signed for it), and ' . $needed_by);
			}
			$local = $work . '/' . $name;
			if (is_file($local)) {
				$check = BackupLedger::verify($profile, $ledger_prefix . $name, $local);
				if ($check['ok']) {
					if ($progress) { $progress('already staged', $name); }
					$fetched++;
					$bytes += (int)@filesize($local);
					continue;
				}
				@unlink($local);
			}

			if ($progress) { $progress('fetching', $name); }
			$got = BackupFetch::fetch_artifact($profile, $work, $ledger_prefix . $name, $name, $artifact_urls[$name]);
			if (!$got['ok']) {
				$short = $got['short'] ?? null;
				if ($short !== null) {
					// The files already here are removed with the workspace, so both
					// numbers are said as they were before the set was fetched.
					$short['needs_bytes'] += $bytes;
					$short['free_bytes']  += $bytes;
				}
				throw new BackupStagingException($got['error'], BackupStagingException::FAILED, $short);
			}
			$fetched++;
			$bytes += (int)$got['bytes'];
		}
		return array('fetched' => $fetched, 'bytes' => $bytes);
	}

	// --------------------------------------------------- a standalone backup

	/**
	 * Files of one standalone backup into $work, ledger-checked like a chain's.
	 *
	 * The ledger files a standalone backup's uploads under their bare names. A
	 * chain's files never come this way: they are in the ledger under the
	 * chain's folder, so a bare name cannot stand for one.
	 *
	 * @param string $archive the archive's name
	 * @param array  $wanted  which of its files, by name (the caller derives them from $archive)
	 * @return array ['fetched' => int, 'bytes' => int]
	 * @throws BackupStagingException
	 */
	public static function fetch_standalone($profile, $work, $archive, array $wanted, array $artifact_urls, ?callable $progress = null) {
		return self::fetch_set($profile, $work, '', $wanted, $artifact_urls, 'the backup ' . $archive . ' needs it', $progress);
	}

	/**
	 * A standalone backup's key file into $work, and the data key it holds,
	 * recovered with this machine's own site key and written beside it.
	 *
	 * First and on its own: it is one small file, and a backup whose key does
	 * not open here is not worth its archive's download.
	 *
	 * @return array ['envelope' => array, 'key_file' => string]
	 * @throws BackupStagingException
	 */
	public static function open_standalone_key($profile, $work, $archive, array $artifact_urls, ?callable $progress = null) {
		$name = BackupEnvelope::sidecar_name($archive);
		self::fetch_standalone($profile, $work, $archive, array($name), $artifact_urls, $progress);
		try {
			$envelope = BackupEnvelope::read_sidecar(rtrim($work, '/') . '/' . $name);
			$data_key = BackupEnvelope::open_as_site($envelope);
		} catch (Exception $e) {
			throw new BackupStagingException('the key file of ' . $archive . ' did not open with this machine\'s own backup key: '
				. $e->getMessage());
		}
		$key_path = rtrim($work, '/') . '/' . self::KEY_NAME;
		$wrote = self::write_key($key_path, $data_key);
		sodium_memzero($data_key);
		if (!$wrote) {
			throw new BackupStagingException('could not write the recovered key of ' . $archive);
		}
		return array('envelope' => $envelope, 'key_file' => $key_path);
	}

	// -------------------------------------------------------------- objects

	/**
	 * Bring back what a verify of a run's offloaded files needs: the epoch
	 * envelope of every epoch the index's stored entries name, and the sample
	 * of objects the request linked. Under $work/objects/{epoch}/, backup storage's
	 * own layout, so a restore that reads a tree finds the same shape.
	 *
	 * Objects are not ledgered — the index is, as an artifact of the run — so
	 * each object is checked against the index: fetched under the recorded
	 * size as a ceiling, then its size and hash against the entry, before it
	 * counts as staged. An envelope is small and content-checked by the
	 * verifier (it must open); here it is capped and landed 0600.
	 *
	 * Every sampled name must be one the index marks stored, and every epoch
	 * named must have a link: a name the index lacks, or an epoch with no
	 * link, is a request that does not match the run it names.
	 *
	 * @param array $index         the decoded objects index of the run
	 * @param array $envelope_urls epoch id => signed URL (link_map'd)
	 * @param array $object_urls   name => signed URL (link_map'd), the sample
	 * @param callable|null $progress fn('fetching', $name) before each transfer
	 * @return array ['envelopes' => epoch => path, 'objects' => name => path, 'bytes' => int]
	 * @throws BackupStagingException
	 */
	public static function fetch_objects($work, array $index, array $envelope_urls, array $object_urls, ?callable $progress = null) {
		$entries = BackupObjects::index_entries($index);
		foreach (array_keys($object_urls) as $name) {
			if (!isset($entries[(string)$name])) {
				throw new BackupStagingException('the request links the offloaded file ' . $name
					. ', which this run\'s index does not mark stored', BackupStagingException::MALFORMED);
			}
		}

		$out = self::fetch_envelopes($work, $index, $envelope_urls, $progress);
		$out['objects'] = array();
		foreach ($object_urls as $name => $url) {
			$got = self::fetch_object($work, (string)$name, $entries[(string)$name], $url, $progress);
			$out['objects'][(string)$name] = $got['path'];
			$out['bytes'] += (int)$got['bytes'];
		}
		return $out;
	}

	/**
	 * The epoch envelope of every epoch the index's stored entries name, under
	 * $work/objects/{epoch}/envelope.json. An epoch with no link is a request
	 * that does not match the run it names, and fails by name.
	 *
	 * @return array ['envelopes' => epoch => path, 'bytes' => int]
	 * @throws BackupStagingException
	 */
	public static function fetch_envelopes($work, array $index, array $envelope_urls, ?callable $progress = null) {
		$work = rtrim($work, '/');
		$epochs = array();
		foreach (BackupObjects::index_entries($index) as $e) { $epochs[(string)$e['epoch']] = true; }
		ksort($epochs);

		$out = array('envelopes' => array(), 'bytes' => 0);
		foreach (array_keys($epochs) as $epoch) {
			if (!isset($envelope_urls[$epoch])) {
				throw new BackupStagingException('no download link was supplied for the envelope of ' . $epoch
					. ', which this run\'s offloaded files are sealed under');
			}
			$dir = $work . '/' . self::OBJECTS_DIR . '/' . $epoch;
			self::prepare_workspace($dir);
			$relname = BackupObjects::envelope_relname($epoch);
			if ($progress) { $progress('fetching', $relname); }
			$path = $dir . '/' . BackupObjects::ENVELOPE_NAME;
			$got = self::fetch_link($envelope_urls[$epoch], $path, self::ENVELOPE_MAX_BYTES);
			if (!$got['ok']) {
				throw new BackupStagingException('could not bring back the envelope of ' . $epoch . ': ' . $got['error']);
			}
			$out['envelopes'][$epoch] = $path;
			$out['bytes'] += (int)@filesize($path);
		}
		return $out;
	}

	/**
	 * One object, by link, under $work/objects/{epoch}/{name}.enc: fetched
	 * under its recorded size as a ceiling, then checked against the index
	 * entry's size and hash before it counts as staged. A restore brings
	 * objects back one at a time through this, so at most one object's
	 * ciphertext is ever on disk for it.
	 *
	 * @param string $name  the object's name in the index
	 * @param array  $entry its stored entry (epoch, object_bytes, object_sha256; BackupObjects::index_entries)
	 * @return array ['path' => string, 'bytes' => int]
	 * @throws BackupStagingException
	 */
	public static function fetch_object($work, $name, array $entry, $url, ?callable $progress = null) {
		$work  = rtrim($work, '/');
		$name  = (string)$name;
		$epoch = (string)$entry['epoch'];
		$dir = $work . '/' . self::OBJECTS_DIR . '/' . $epoch;
		self::prepare_workspace($dir);
		$relname = BackupObjects::object_relname($epoch, $name);
		if ($progress) { $progress('fetching', $relname); }
		$path = $dir . '/' . $name . BackupObjects::OBJECT_SUFFIX;
		if (dirname($path) !== $dir) {
			// A namespaced name ('mailbox/12.eml') sits one folder down, as in backup storage.
			self::prepare_workspace(dirname($path));
		}
		$got = self::fetch_link($url, $path, BackupFetch::size_ceiling((int)$entry['object_bytes']));
		if (!$got['ok']) {
			throw new BackupStagingException('could not bring back the offloaded file ' . $name . ': ' . $got['error']);
		}
		try {
			BackupChain::verify_artifact($path, array('bytes' => (int)$entry['object_bytes'], 'sha256' => (string)$entry['object_sha256']));
		} catch (Exception $ex) {
			@unlink($path);
			throw new BackupStagingException('offloaded file ' . $name . ': ' . str_replace('the manifest', 'its index', $ex->getMessage()));
		}
		return array('path' => $path, 'bytes' => (int)@filesize($path));
	}

	/**
	 * A run's objects index by link, ledger-checked like every artifact: the
	 * index is what a fetched object is verified against, so it is trusted
	 * only when this machine recorded uploading it.
	 *
	 * @return array the decoded index
	 * @throws BackupStagingException
	 */
	public static function fetch_index($profile, $work, $chain_id, $seq, $index_url) {
		$name = BackupChain::artifact_name('objects', (int)$seq);
		$got = BackupFetch::fetch_artifact($profile, $work, $chain_id . '/' . $name, $name, $index_url);
		if (!$got['ok']) {
			throw new BackupStagingException('could not bring back the offloaded-files index of run ' . (int)$seq . ': ' . $got['error'],
				BackupStagingException::FAILED, $got['short'] ?? null);
		}
		try {
			return BackupObjects::read_index_file($got['path']);
		} catch (BackupObjectsException $e) {
			throw new BackupStagingException($e->getMessage());
		}
	}

	/** One fetch, through BackupFetch or the test hook. */
	private static function fetch_link($url, $sink, $max_bytes) {
		if (self::$fetch_for_tests !== null) {
			return call_user_func(self::$fetch_for_tests, (string)$url, (string)$sink, (int)$max_bytes);
		}
		return BackupFetch::fetch((string)$url, (string)$sink, (int)$max_bytes);
	}
}
