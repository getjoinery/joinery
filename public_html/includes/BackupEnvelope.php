<?php
/**
 * BackupEnvelope — per-backup data keys, sealed to the people who may open them.
 *
 * Every backup run mints its own random data key and encrypts the archive with
 * it. The data key is then sealed (SealedBox's v2 seal: X-Wing, then
 * AES-256-GCM) to two recipients and travels alongside the archive, never in a
 * database:
 *
 *   recovery - the operator's recovery public key (BackupRecoveryKey). The
 *              private half lives in a password manager and opens every backup
 *              from every site given the same public key. Always present; a run
 *              refuses rather than produce an archive only the site can open.
 *   site     - a key the site itself holds (config/backup_site_key), so it
 *              can open its own backups without the operator: pre-restore
 *              rollback snapshots, install-from-backup, routine restores. This
 *              key is disposable — if it is lost, recovery still opens
 *              everything and the next run mints a new one.
 *
 * Nothing on a node is precious as a result. Losing a node, or its whole disk,
 * loses no ability to read any backup it ever made.
 *
 * The sealed keys ride in a JSON sidecar next to a standalone archive
 * ({archive}.keys.json), and inside the chain manifest for incremental chains.
 * Both use the recipient structure built here.
 *
 * Each recipient is marked `"alg": "xwing"`: an X-Wing seal to the
 * recipient's 1216-byte key. open() derives the public key from the 32-byte
 * seed it is handed and opens the recipient whose recorded fingerprint
 * matches. A recipient with no `alg` is passed over.
 *
 * A data key beginning `tagged.` (mint_tagged()) says the backup it encrypts
 * carries a tamper tag: HMAC-SHA256, under a key derived from the data key,
 * over a statement of what the backup holds. A chain keeps one on every run of
 * its manifest (BackupChain); a standalone archive keeps one in its sidecar,
 * over the archive's name, size and hash. A reader holding a tagged key
 * restores nothing whose tag is missing or wrong; any other key reads a backup
 * that carries none. maintenance_scripts/sysadmin_tools/backup_envelope.php
 * holds the same rules for a machine with no site.
 *
 * @version 1.5 - tamper tags: mint_tagged(), key_text(), key_requires_tags(), mac_key(), tag(),
 *                statement_field(), archive_statement(), with_archive_tag(), verify_archive_tag()
 * @version 1.4 - X-Wing only: X25519 recipients, 64-byte keypairs and the retired site keys are gone;
 *                open_as_site() opens with the current site key
 * @version 1.3 - open_as_site() also tries the retired site keys the converger moved aside, so an
 *                epoch sealed before the key was replaced still opens here and can be re-sealed
 * @version 1.2 - envelope version 2 (X-Wing recipients, `alg`); 32-byte v1 recipients refused
 *                at build; the site key is a 32-byte seed (site_secret()); open() reads both
 *                versions by fingerprint
 * @version 1.1 - no recipient set can be built from a supplied key. Every run on this machine,
 *                whoever triggered it, seals to the recovery key this machine holds and has proven
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));

class BackupEnvelopeException extends Exception {}

/** A backup whose key says a tamper tag is owed, and whose tag is missing or wrong. */
class BackupTagException extends Exception {}

class BackupEnvelope {

	/** Sidecar/manifest envelope schema version written. */
	const VERSION = 2;

	/** Every version decode() reads. A version-1 envelope (no X-Wing recipient) decodes, and opens with nothing. */
	const READABLE_VERSIONS = [1, 2];

	/** A version-2 recipient's algorithm. */
	const ALG_XWING = 'xwing';

	/** Cipher the archive itself is encrypted with (what the engine scripts run). */
	const CIPHER = 'aes-256-cbc-pbkdf2';

	/** Site key filename, under the site's config/ directory: base64 of a 32-byte X-Wing seed. */
	const SITE_KEY_FILE = 'backup_site_key';

	/** Suffix appended to an archive name to get its sidecar name. */
	const SIDECAR_SUFFIX = '.keys.json';

	/** What a data key begins with when the backup it encrypts carries tamper tags. */
	const TAGGED_PREFIX = 'tagged.';

	/** The message the tag key is derived over. */
	const MAC_CONTEXT = 'joinery-backup-mac:v1';

	/** First line of a standalone archive's statement. */
	const ARCHIVE_STATEMENT = 'joinery-backup-archive:v1';

	// ---------------------------------------------------------------- minting

	/**
	 * Mint a data key for one backup run and seal it to every recipient.
	 *
	 * Returns ['data_key' => <passphrase string>, 'envelope' => <array>]. The
	 * caller hands data_key to the engine (via a 0600 file, never argv) and
	 * writes the envelope beside the finished archive.
	 *
	 * The data key is base64 text rather than raw bytes because openssl consumes
	 * it as a PBKDF2 passphrase on a pipe; 32 random bytes of entropy either way.
	 */
	public static function mint($artifact_name, ?array $recipients = null) {
		$data_key = base64_encode(random_bytes(32));
		return [
			'data_key' => $data_key,
			'envelope' => self::build($data_key, $artifact_name, $recipients ?? self::recipients()),
		];
	}

	/**
	 * mint(), for a backup that carries tamper tags: the key is `tagged.` and
	 * then the usual base64. It is still one line of text, which is all openssl
	 * asks of a passphrase, and the prefix is part of what decrypts the archive.
	 */
	public static function mint_tagged($artifact_name, ?array $recipients = null) {
		$data_key = self::TAGGED_PREFIX . base64_encode(random_bytes(32));
		return [
			'data_key' => $data_key,
			'envelope' => self::build($data_key, $artifact_name, $recipients ?? self::recipients()),
		];
	}

	// ------------------------------------------------------------ tamper tags

	/**
	 * The data key as openssl reads it from a key file: the bytes before the
	 * first newline, nothing else trimmed. The tag key and the `tagged.` test
	 * both start from exactly this, so a key file and the key in hand agree.
	 */
	public static function key_text($data_key) {
		$data_key = (string)$data_key;
		$nl = strpos($data_key, "\n");
		return ($nl === false) ? $data_key : substr($data_key, 0, $nl);
	}

	/** Whether a backup encrypted with this key owes a tamper tag. */
	public static function key_requires_tags($data_key) {
		return strncmp(self::key_text($data_key), self::TAGGED_PREFIX, strlen(self::TAGGED_PREFIX)) === 0;
	}

	/** The 32 raw bytes tags are computed under. */
	public static function mac_key($data_key) {
		return hash_hmac('sha256', self::MAC_CONTEXT, self::key_text($data_key), true);
	}

	/** The tag of one statement: lowercase hex. */
	public static function tag($data_key, $statement) {
		return hash_hmac('sha256', (string)$statement, self::mac_key($data_key));
	}

	/**
	 * One field of a statement, refused when it could not be read back as
	 * written: 'word' is non-empty with no whitespace, 'bytes' a whole number
	 * above zero, 'sha256' 64 lowercase hex characters, 'int' an integer of
	 * zero or more and nothing that merely casts to one.
	 */
	public static function statement_field($what, $value, $type = 'word') {
		if ($type === 'int') {
			if (!is_int($value) || $value < 0) {
				throw new BackupTagException('This backup records no usable ' . $what . ', so no tag can vouch for it.');
			}
			return (string)$value;
		}
		$value = is_int($value) ? (string)$value : (is_string($value) ? $value : '');
		$ok = ($type === 'bytes') ? (preg_match('/^[1-9][0-9]*\z/', $value) === 1)
			: (($type === 'sha256') ? (preg_match('/^[0-9a-f]{64}\z/', $value) === 1)
			: (preg_match('/^[^\s]+\z/', $value) === 1));
		if (!$ok) {
			throw new BackupTagException('This backup records no usable ' . $what . ', so no tag can vouch for it.');
		}
		return $value;
	}

	/**
	 * What a standalone archive's tag is computed over: its name, size and
	 * hash, and those of the offloaded-files index written beside it when the
	 * run wrote one. $archive and $index are ['name', 'bytes', 'sha256'].
	 */
	public static function archive_statement(array $archive, ?array $index = null) {
		$out = self::ARCHIVE_STATEMENT . "\n"
			. 'name ' . self::statement_field('archive name', $archive['name'] ?? '') . "\n"
			. 'bytes ' . self::statement_field('archive size', $archive['bytes'] ?? '', 'bytes') . "\n"
			. 'sha256 ' . self::statement_field('archive hash', $archive['sha256'] ?? '', 'sha256') . "\n";
		if ($index !== null) {
			$out .= 'index ' . self::statement_field('index name', $index['name'] ?? '')
				. ' ' . self::statement_field('index size', $index['bytes'] ?? '', 'bytes')
				. ' ' . self::statement_field('index hash', $index['sha256'] ?? '', 'sha256') . "\n";
		}
		return $out;
	}

	/**
	 * A standalone archive's envelope with its record of the archive (and of
	 * the index beside it) and the tag over both. A key that owes no tag
	 * returns the envelope as it came.
	 */
	public static function with_archive_tag(array $envelope, $data_key, array $archive, ?array $index = null) {
		if (!self::key_requires_tags($data_key)) {
			return $envelope;
		}
		$record = function (array $a) {
			return ['name' => (string)$a['name'], 'bytes' => (int)$a['bytes'], 'sha256' => (string)$a['sha256']];
		};
		$envelope['archive'] = $record($archive);
		unset($envelope['index']);
		if ($index !== null) {
			$envelope['index'] = $record($index);
		}
		$envelope['tag'] = self::tag($data_key, self::archive_statement($envelope['archive'], $envelope['index'] ?? null));
		return $envelope;
	}

	/**
	 * Check a standalone archive against its envelope's tag, before a byte of
	 * it is decrypted. False when the key owes no tag (a backup that carries
	 * none); true when the tag is right and the file at $path is the archive
	 * it names. $index_path, when given, must be the index the tag names.
	 *
	 * @throws BackupTagException
	 */
	public static function verify_archive_tag(array $envelope, $data_key, $path, $index_path = null) {
		if (!self::key_requires_tags($data_key)) {
			return false;
		}
		$archive = $envelope['archive'] ?? null;
		$tag = $envelope['tag'] ?? null;
		if (!is_array($archive) || !is_string($tag) || $tag === '') {
			throw new BackupTagException('This backup\'s key says it carries a tamper tag, and its envelope has none. '
				. 'The envelope was altered; nothing is restored from it.');
		}
		$index = $envelope['index'] ?? null;
		if ($index !== null && !is_array($index)) {
			throw new BackupTagException('This backup\'s envelope does not read as the one its run wrote; nothing is restored from it.');
		}
		if (!hash_equals(self::tag($data_key, self::archive_statement($archive, $index)), $tag)) {
			throw new BackupTagException('This backup\'s tamper tag does not match its envelope. '
				. 'The envelope was altered; nothing is restored from it.');
		}
		self::verify_tagged_file($path, $archive, 'archive');
		if ($index_path !== null && $index_path !== '') {
			if ($index === null) {
				throw new BackupTagException(basename((string)$index_path) . ' is not an offloaded-files index this backup wrote; '
					. 'nothing is restored from it.');
			}
			self::verify_tagged_file($index_path, $index, 'offloaded-files index');
		}
		return true;
	}

	/**
	 * A file against the size and hash a verified tag names. Its name on this
	 * disk is not compared: a renamed archive is still that archive.
	 */
	private static function verify_tagged_file($path, array $record, $what) {
		if (!is_string($path) || $path === '' || !is_file($path)) {
			throw new BackupTagException('The ' . $what . ' ' . (string)$record['name'] . ' is not here to check against its tamper tag.');
		}
		clearstatcache(true, $path);
		if ((int)filesize($path) !== (int)$record['bytes']
				|| !hash_equals((string)$record['sha256'], (string)hash_file('sha256', $path))) {
			throw new BackupTagException(basename($path) . ' is not the ' . $what . ' its tamper tag names. '
				. 'It was changed or replaced; nothing is restored from it.');
		}
	}

	/**
	 * Accept a recovery public key as raw bytes or base64 and return raw bytes.
	 *
	 * Validated rather than trusted: sealing to a malformed key fails loudly
	 * here, whereas sealing to a well-formed key nobody holds the private half
	 * of appears to succeed and produces archives that can never be opened.
	 */
	public static function normalize_public_key($pub) {
		$raw = (string)$pub;
		if (strlen($raw) !== XWing::PUBLIC_KEY_BYTES) {
			$decoded = base64_decode(trim($raw), true);
			if ($decoded === false || strlen($decoded) !== XWing::PUBLIC_KEY_BYTES) {
				throw new BackupEnvelopeException(
					'The supplied recovery public key is not a valid public key '
					. '(expected ' . XWing::PUBLIC_KEY_BYTES . ' raw bytes, or that base64-encoded).');
			}
			$raw = $decoded;
		}
		return $raw;
	}

	/**
	 * Build the envelope structure for an already-chosen data key. Split out so
	 * chain manifests (which carry one envelope for a whole chain) and rotation
	 * (which re-seals an existing data key to a new recipient set) share it.
	 */
	public static function build($data_key, $artifact_name, array $recipients) {
		if (!is_string($data_key) || $data_key === '') {
			throw new BackupEnvelopeException('Cannot build a backup envelope around an empty data key.');
		}
		if (!$recipients) {
			throw new BackupEnvelopeException('A backup envelope needs at least the recovery recipient.');
		}

		$sealed = [];
		foreach ($recipients as $r) {
			try {
				$box = SealedBox::sealV2($data_key, (string)$r['pub']);
			} catch (RuntimeException $e) {
				throw new BackupEnvelopeException('Could not seal to the ' . $r['kind'] . ' key: ' . $e->getMessage());
			}
			$sealed[] = [
				'kind'        => $r['kind'],
				'alg'         => self::ALG_XWING,
				'fingerprint' => BackupRecoveryKey::fingerprint($r['pub']),
				'sealed'      => base64_encode($box),
			];
		}

		return [
			'version'    => self::VERSION,
			'artifact'   => (string)$artifact_name,
			'cipher'     => self::CIPHER,
			'created'    => gmdate('Y-m-d\TH:i:s\Z'),
			'recipients' => $sealed,
		];
	}

	/**
	 * The recipients every backup made by this site seals to.
	 *
	 * Recovery comes first and is mandatory: public_key() throws when recovery
	 * is unconfigured or unproven, which is what makes an encrypted backup
	 * refuse to run rather than produce an unopenable archive.
	 */
	public static function recipients(): array {
		$out = [['kind' => 'recovery', 'pub' => BackupRecoveryKey::public_key()]];
		$out[] = ['kind' => 'site', 'pub' => self::site_public_key()];
		return $out;
	}

	// ------------------------------------------------------------- site key

	/** Absolute path of this site's disposable backup key. */
	public static function site_key_path() {
		return PathHelper::getSiteRoot() . '/config/' . self::SITE_KEY_FILE;
	}

	/**
	 * This site's secret: a 32-byte X-Wing seed, minting one on first use.
	 *
	 * Minting is no-clobber: two runs racing to create the key must not end with
	 * one of them holding a key the file no longer names, because backups it
	 * sealed would then only open with the recovery key. The loser re-reads the
	 * winner's file.
	 */
	public static function site_secret() {
		$path = self::site_key_path();

		$existing = self::read_site_secret($path);
		if ($existing !== null) {
			return $existing;
		}

		$seed = random_bytes(XWing::SEED_BYTES);
		$tmp = $path . '.' . getmypid() . '.tmp';
		if (@file_put_contents($tmp, base64_encode($seed)) === false) {
			// config/ belongs to the tree owner, so the web user cannot create
			// a file there (specs/implemented/read_only_tree.md). The host converger mints
			// this key at its root moments and normally gets there first; this
			// is the loud fallback for a site whose converger has not run.
			throw new BackupEnvelopeException(
				'The site backup key is not present and could not be created at ' . $path . '. '
				. 'The host converger mints it as root on its next run; backups cannot be sealed until it has.');
		}
		// 0640, not 0600: whichever account mints the key first, the other
		// accounts that run backups here still have to read it. The web user
		// takes the scheduled run and the deploy account runs one from a shell,
		// and both are in the file's group. fix_permissions.sh pins the same mode.
		@chmod($tmp, 0640);

		// link() fails when the destination exists, which is the atomic
		// "only if absent" primitive rename() does not give us.
		if (@link($tmp, $path)) {
			@unlink($tmp);
			return $seed;
		}
		@unlink($tmp);

		$won = self::read_site_secret($path);
		if ($won === null) {
			throw new BackupEnvelopeException('Could not create the site backup key at ' . $path . '.');
		}
		return $won;
	}

	/** Raw public key of the site's seed (1216 bytes). */
	public static function site_public_key() {
		return (new XWing())->publicKey(self::site_secret());
	}

	private static function read_site_secret($path) {
		if (!is_file($path)) {
			return null;
		}
		// A key that exists but cannot be read is NOT a missing key. Confusing
		// the two would send the caller down the minting path, and minting over
		// a live key orphans the site recipient on every backup sealed to the
		// old one. Backups run as more than one account — the web user for
		// scheduled runs, the deploy user over SSH — so this is a real state,
		// not a theoretical one.
		$raw = @file_get_contents($path);
		if ($raw === false) {
			throw new BackupEnvelopeException(
				'The site backup key at ' . $path . ' exists but is not readable by '
				. (function_exists('posix_getpwuid') && function_exists('posix_geteuid')
					? (posix_getpwuid(posix_geteuid())['name'] ?? 'this user')
					: 'this user')
				. '. Run fix_permissions.sh, or pass the recovery key instead.');
		}
		if (trim($raw) === '') {
			return null;
		}
		$seed = base64_decode(trim($raw), true);
		if ($seed === false || strlen($seed) !== XWing::SEED_BYTES) {
			throw new BackupEnvelopeException(
				'The site backup key at ' . $path . ' is not a valid key. Move it aside to have a new one '
				. 'minted; backups already made stay openable with the recovery key.');
		}
		return $seed;
	}

	// ---------------------------------------------------------------- opening

	/**
	 * Recover the data key from an envelope using a secret key.
	 *
	 * Accepts a 32-byte X-Wing seed, raw or base64, so the same call serves
	 * the site key file and a recovery private key pasted from a password
	 * manager. The public key is derived from it and the recipient whose
	 * recorded fingerprint matches is opened.
	 */
	public static function open(array $envelope, $secret) {
		$recipients = $envelope['recipients'] ?? null;
		if (!is_array($recipients) || !$recipients) {
			throw new BackupEnvelopeException('This backup envelope lists no recipients.');
		}

		// A pasted public key and a secret need opposite fixes. The
		// envelope carries the fingerprint of every recipient's PUBLIC key, so
		// say plainly when that is what was pasted, instead of reporting the
		// wrong key, which is the last thing anyone needs mid-disaster.
		$raw = self::raw_key_bytes($secret);
		if ($raw !== null && strlen($raw) === XWing::PUBLIC_KEY_BYTES) {
			$fpr = hash('sha256', $raw);
			foreach ($recipients as $r) {
				if (hash_equals((string)($r['fingerprint'] ?? ''), $fpr)) {
					throw new BackupEnvelopeException(
						'That is the PUBLIC half of the ' . (string)($r['kind'] ?? 'recovery') . ' key — it seals '
						. 'backups but cannot open them. Supply the private key you saved when the keypair was '
						. 'generated.');
				}
			}
		}
		if ($raw === null) {
			throw new BackupEnvelopeException('No key supplied.');
		}
		if (strlen($raw) === XWing::PUBLIC_KEY_BYTES) {
			throw new BackupEnvelopeException('That is a PUBLIC key — public keys seal backups but cannot open them, '
				. 'and this one is not even a recipient of this backup. Supply the private key you saved when the keypair was generated.');
		}
		if (strlen($raw) !== XWing::SEED_BYTES) {
			throw new BackupEnvelopeException(
				'That is not a recovery key. Expected the base64 secret key, not a file path.');
		}

		$pq_unavailable = null;
		$fingerprint = null;
		try {
			$fingerprint = hash('sha256', (new XWing())->publicKey($raw));
		} catch (RuntimeException $e) {
			$pq_unavailable = $e->getMessage();
		}

		foreach ($fingerprint === null ? array() : $recipients as $r) {
			$blob = base64_decode((string)($r['sealed'] ?? ''), true);
			if ($blob === false || $blob === '' || ($r['alg'] ?? '') !== self::ALG_XWING) {
				continue;
			}
			$fpr = (string)($r['fingerprint'] ?? '');
			if ($fpr !== '' && !hash_equals($fpr, $fingerprint)) {
				continue;
			}
			try {
				return SealedBox::openV2($blob, $raw);
			} catch (RuntimeException $e) {
				continue;
			}
		}

		if ($pq_unavailable !== null) {
			throw new BackupEnvelopeException('This backup is sealed with a post-quantum key, which this machine cannot open: '
				. $pq_unavailable);
		}
		throw new BackupEnvelopeException(
			'That key does not open this backup. The envelope is sealed to: '
			. implode(', ', array_map(function ($r) { return (string)($r['kind'] ?? '?'); }, $recipients)) . '.');
	}

	/** Open an envelope with this site's own key. */
	public static function open_as_site(array $envelope) {
		return self::open($envelope, self::site_secret());
	}

	/**
	 * The supplied key as raw bytes, accepting raw or base64, or null when
	 * nothing usable was given. Length is not interpreted here — callers decide
	 * whether 32 bytes means a secret key or a mistakenly pasted public one.
	 */
	private static function raw_key_bytes($secret) {
		if (!is_string($secret) || trim($secret) === '') {
			return null;
		}
		$known = [XWing::SEED_BYTES, XWing::PUBLIC_KEY_BYTES];
		if (in_array(strlen($secret), $known, true)) {
			return $secret;
		}
		$decoded = base64_decode(trim($secret), true);
		return ($decoded === false || $decoded === '') ? $secret : $decoded;
	}

	// --------------------------------------------------------------- sidecars

	/** Sidecar filename for a standalone archive. */
	public static function sidecar_name($artifact_name) {
		return $artifact_name . self::SIDECAR_SUFFIX;
	}

	/** True when a key looks like an envelope sidecar rather than an archive. */
	public static function is_sidecar_name($name) {
		return substr((string)$name, -strlen(self::SIDECAR_SUFFIX)) === self::SIDECAR_SUFFIX;
	}

	/** Serialize an envelope for storage next to its archive. */
	public static function encode(array $envelope) {
		$json = json_encode($envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
		if ($json === false) {
			throw new BackupEnvelopeException('Could not encode the backup envelope.');
		}
		return $json . "\n";
	}

	/** Parse and sanity-check a stored envelope. */
	public static function decode($json) {
		$data = json_decode((string)$json, true);
		if (!is_array($data)) {
			throw new BackupEnvelopeException('This backup envelope is not readable JSON.');
		}
		if (!in_array((int)($data['version'] ?? 0), self::READABLE_VERSIONS, true)) {
			throw new BackupEnvelopeException(
				'Unsupported backup envelope version ' . (int)($data['version'] ?? 0) . '; this build reads versions '
				. implode(' and ', self::READABLE_VERSIONS) . '.');
		}
		if (!is_array($data['recipients'] ?? null) || !$data['recipients']) {
			throw new BackupEnvelopeException('This backup envelope lists no recipients.');
		}
		return $data;
	}

	/** Write an envelope beside its archive, group-readable only. */
	public static function write_sidecar($path, array $envelope) {
		if (@file_put_contents($path, self::encode($envelope)) === false) {
			throw new BackupEnvelopeException('Could not write the backup envelope to ' . $path . '.');
		}
		// 0640 for the same reason as the site key it is opened with: the web
		// user writes this on the scheduled run, and the deploy account has to
		// read it back to restore from a shell. Owner-only would mean an archive
		// whose envelope only one account can open.
		@chmod($path, 0640);
		return $path;
	}

	/** Read an envelope from disk. */
	public static function read_sidecar($path) {
		$raw = @file_get_contents($path);
		if ($raw === false) {
			throw new BackupEnvelopeException('Could not read the backup envelope at ' . $path . '.');
		}
		return self::decode($raw);
	}
}
