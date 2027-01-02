<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class UserEncryptionWrappingException extends SystemBaseException {}

/**
 * UserEncryptionWrapping - one row per enrolled unlocker on a vault: the
 * vault's X25519 secret key, AEAD-wrapped (AD = {vault id, wrapping id}) under
 * a KEK derived from that unlocker (a passkey's PRF output, a recovery code,
 * or a passphrase). The secret key exists at rest ONLY as these wrappings —
 * never in `uev_user_encryption_vaults` itself.
 *
 * `uew_is_used` is a one-time flag for recovery-code wrappings: consuming a
 * code to unlock marks it used (still counted as "enrolled" for audit, but
 * excluded from the unlocker-floor's unused-recovery-code count). A soft
 * delete (`uew_delete_time`) is how a wrapping is retired — regenerated
 * codes, a removed passphrase, or a revoked passkey's wrapping.
 *
 * Every wrapping is self-contained: `uew_key_generation` says which vault
 * generation's secret it wraps, and `uew_salt` records the KDF salt its KEK
 * was derived under (recovery/passphrase wrappings only; passkey PRF KEKs are
 * salt-independent and store null). Unlock paths read the wrapping's own
 * salt, so a rotation replacing `uev_salt` never strands a live wrapping.
 *
 * A row whose wrapping is empty is RESERVED, not enrolled: it exists only
 * between reserve() and storeWrapped() inside one request. The collection
 * excludes such rows unless asked (`include_reserved`), so a request that
 * died between the two calls leaves nothing that counts as an unlocker, opens
 * a vault or blocks a re-enrolment; and reserve() retires any stale reserved
 * row for the same vault, type and credential before saving its own.
 *
 * A content scope's secret is wrapped once under a key derived from the root
 * vault's secret (`root`, specs/one_vault_experience.md): no salt, no
 * credential, opened by whoever holds the root. Recovery wrappings carry the
 * code set they came from (`uew_code_set`, a random id) and the code's index
 * in it (`uew_code_index`): one code makes a wrapping on the account vault
 * and one on the root vault, and using it spends both together.
 *
 * @version 1.10 - TYPE_APP: the row of a phone app that opens the vault by itself (AppUnlock), written over in place
 *   and bound to the phone's keys; forPasskey()
 * @version 1.9 - adoptCodeSet() joins the caller's transaction, which holds the vault's key still
 * @version 1.8 - passkey_works(): whether the passkey behind a wrapping can still answer at this address
 * @version 1.7 - display_label(): a passkey's unlocker shows the passkey's own name
 * @version 1.6 - soft_delete() scrubs a passphrase wrapping: a removed passphrase leaves no blob to guess against
 * @version 1.5 - access_owner_is(): a wrapping is its vault owner's, so a member enrols and stores their own unlockers
 * @version 1.4 - TYPE_ROOT; uew_code_set / uew_code_index pair a code's wrappings
 * @version 1.3 - reserved (empty) rows are excluded by default and swept by the
 *   next reserve() for the same unlocker; storeWrapped() refuses a row that was
 *   superseded meanwhile
 * @version 1.2 - reserve()/storeWrapped() replace createWrapped(): the wrapping
 *   is produced by VaultUnlock::open()/openKey() from the row's AD, never here
 *   (specs/unseal_daemon.md B1)
 * @version 1.1
 */
class UserEncryptionWrapping extends SystemBase {
	public static $prefix = 'uew';
	public static $tablename = 'uew_user_encryption_wrappings';
	public static $access_class = 'config';
	public static $pkey_column = 'uew_user_encryption_wrapping_id';

	protected static $foreign_key_actions = [
		'uew_uev_user_encryption_vault_id' => ['action' => 'cascade'],
		'uew_pkc_passkey_credential_id' => ['action' => 'cascade'],
		'uew_apk_api_key_id' => ['action' => 'cascade'],
	];

	public static $api_readable = false;
	public static $api_writable = false;

	const TYPE_PASSKEY    = 'passkey';
	const TYPE_RECOVERY   = 'recovery';
	const TYPE_PASSPHRASE = 'passphrase';
	/** What a removed passphrase wrapping holds in place of its wrapped secret. */
	const SCRUBBED = 'scrubbed';
	/** A phone app's own way in, with a key it keeps behind Face ID or a fingerprint (AppUnlock). */
	const TYPE_APP = 'app';
	/** A content scope's secret, wrapped under a key derived from the root vault. */
	const TYPE_ROOT       = 'root';

	public static $field_specifications = array(
		'uew_user_encryption_wrapping_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'uew_uev_user_encryption_vault_id' => array('type'=>'int8', 'is_nullable'=>false, 'index'=>true,
			'foreign_key'=>array('table'=>'uev_user_encryption_vaults', 'column'=>'uev_user_encryption_vault_id', 'on_delete'=>'CASCADE')),
		'uew_unlocker_type'      => array('type'=>'varchar(16)', 'is_nullable'=>false),
		'uew_pkc_passkey_credential_id'  => array('type'=>'int8', 'is_nullable'=>true, 'index'=>true),
		'uew_wrapped_secret_key' => array('access_class' => 'keys', 'type'=>'text', 'is_nullable'=>false),
		'uew_salt'               => array('type'=>'varchar(64)', 'is_nullable'=>true),
		'uew_key_generation'     => array('type'=>'int4', 'is_nullable'=>false, 'default'=>1),
		'uew_is_used'            => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'uew_label'              => array('type'=>'varchar(255)', 'is_nullable'=>true),
		// The recovery code set this wrapping belongs to, and the code's place in
		// it: the account vault's and the root vault's wrappings for one code
		// share both, so a use spends the pair in one statement.
		'uew_code_set'           => array('type'=>'varchar(32)', 'is_nullable'=>true),
		'uew_code_index'         => array('type'=>'int2', 'is_nullable'=>true),
		// A phone app's row (TYPE_APP): the sign-in it belongs to, the wrapping
		// that approved it, and what the phone answers from (AppUnlock): its
		// public keys, the address it signed in to, and the sealed bytes of its
		// next unlock.
		'uew_apk_api_key_id'     => array('type'=>'int8', 'is_nullable'=>true, 'index'=>true),
		'uew_approved_by_wrapping_id' => array('type'=>'int8', 'is_nullable'=>true, 'index'=>true),
		'uew_app_unlock'         => array('access_class' => 'keys', 'type'=>'jsonb', 'is_nullable'=>true),
		'uew_create_time'       => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'uew_used_time'          => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'uew_delete_time'        => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	);

	/**
	 * A wrapping is its vault owner's: the person whose vault it opens may
	 * enrol, store and retire it. The stored vault id decides, so pointing a
	 * row at someone else's vault makes it theirs, not yours.
	 */
	public function access_owner_is($user_id): bool {
		$vault_id = (int)$this->access_stored('uew_uev_user_encryption_vault_id');
		if ((int)$user_id <= 0 || $vault_id <= 0) {
			return false;
		}
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
		$vault = new UserEncryptionVault($vault_id, TRUE);
		return $vault->key && $vault->access_owner_is($user_id);
	}

	/** The row-binding AD every wrapping is sealed with - splices a wrapping's
	 *  ciphertext onto a different row and it fails to open. */
	public static function adFor(int $vault_id, int $wrapping_id): string {
		return 'vault:' . $vault_id . ':' . $wrapping_id;
	}

	/**
	 * Reserve a row for a wrapping about to be produced. The AD binds in the
	 * wrapping's own id, which only exists after the first save(), so every
	 * enrolment is two phases: reserve the row (this), hand its ad() to
	 * VaultUnlock::open()/openKey() in that call's wrap list, then
	 * storeWrapped() what came back. The wrapping itself is produced nowhere
	 * else (specs/unseal_daemon.md B1): the secret leaves the key holder only
	 * in the request that presented an unlocker for it.
	 *
	 * $key_generation tags which vault generation the wrapped secret belongs
	 * to; null resolves to the vault's CURRENT generation (correct for every
	 * enrollment ceremony — the secret being wrapped is the current
	 * generation's). Rotation passes its computed new generation explicitly.
	 * $salt records the KDF salt the KEK was derived under (recovery/passphrase
	 * only; null for passkeys).
	 *
	 * A reserved row that never receives its wrapping (the open failed, the
	 * request died between the two phases) is not an unlocker: every query on
	 * this collection excludes empty rows by default, so it never counts as
	 * enrolled, is never offered at unlock, and never blocks re-enrolling the
	 * same credential. It is retired here, by the next reserve() for the same
	 * vault, type and credential — except rows this request reserved itself,
	 * since a ceremony reserves its whole batch (ten codes) before one open.
	 */
	public static function reserve(int $vault_id, string $unlocker_type, $credential_id = null, $label = null, ?int $key_generation = null, ?string $salt = null): UserEncryptionWrapping {
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

		if ($key_generation === null) {
			$vault = new UserEncryptionVault($vault_id, TRUE);
			$key_generation = (int)$vault->get('uev_key_generation');
		}

		self::retireStaleReserved($vault_id, $unlocker_type, $credential_id);

		$wrapping = new UserEncryptionWrapping(NULL);
		$wrapping->set('uew_uev_user_encryption_vault_id', $vault_id);
		$wrapping->set('uew_unlocker_type', $unlocker_type);
		if ($credential_id !== null) {
			$wrapping->set('uew_pkc_passkey_credential_id', $credential_id);
		}
		if ($label !== null) {
			$wrapping->set('uew_label', $label);
		}
		if ($salt !== null) {
			$wrapping->set('uew_salt', $salt);
		}
		$wrapping->set('uew_key_generation', $key_generation);
		$wrapping->set('uew_wrapped_secret_key', '');
		$wrapping->save();
		self::$reserved_this_request[(int)$wrapping->key] = true;
		return $wrapping;
	}

	/**
	 * The name a person sees for this unlocker: a passkey's own name, which
	 * they can change, else the label the wrapping was made with.
	 */
	public function display_label(): ?string {
		$credential_id = (int)$this->get('uew_pkc_passkey_credential_id');
		if ($credential_id && $this->get('uew_unlocker_type') === self::TYPE_PASSKEY) {
			$passkey = Passkey::GetByColumn('pkc_passkey_credential_id', $credential_id, true);
			$name = $passkey ? trim((string)$passkey->get('pkc_label')) : '';
			if ($name !== '') {
				return $name;
			}
		}
		return $this->get('uew_label');
	}

	/**
	 * Whether this is a passkey's wrapping and that passkey can still answer
	 * here: not removed, and not made for another address (Passkey::works_here()).
	 */
	public function passkey_works(): bool {
		if ($this->get('uew_unlocker_type') !== self::TYPE_PASSKEY) {
			return false;
		}
		$passkey = new Passkey((int)$this->get('uew_pkc_passkey_credential_id'), TRUE);
		return $passkey->key && !$passkey->get('pkc_delete_time') && $passkey->works_here();
	}

	/**
	 * Has this vault's recovery ever been a browser-made set? Used codes count:
	 * an account whose every code is spent still has its set, and gets new
	 * codes by regenerating, not by adoption.
	 */
	public static function hasCodeSet(int $vault_id): bool {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT 1 FROM uew_user_encryption_wrappings
			  WHERE uew_uev_user_encryption_vault_id = ? AND uew_unlocker_type = 'recovery'
			    AND uew_code_set IS NOT NULL AND uew_delete_time IS NULL LIMIT 1");
		$q->execute(array($vault_id));
		return (bool)$q->fetchColumn();
	}

	/**
	 * Replace a server-custody vault's recovery codes with a browser-made set,
	 * in the request that presented an unlocker for it
	 * (specs/one_vault_experience.md § R6). $code_set is
	 * VaultCeremonies::codeSet()'s shape; $open performs that request's open
	 * with the wrap list it is handed and returns VaultUnlock::open()'s result.
	 * Old codes are retired in the same transaction, and $also (the root
	 * vault's twin of the same set, when the caller carries it) runs inside it
	 * too, so the two halves of every code change together. $vault must be read
	 * while its key cannot change (VaultCeremonies::enrol(),
	 * VaultUnlock::holdUnlockers()): the codes are made for the key it names.
	 * Returns true.
	 */
	public static function adoptCodeSet($vault, array $code_set, callable $open, ?callable $also = null): bool {
		return DbConnector::transaction(function () use ($vault, $code_set, $open, $also) {
			$old_rows = iterator_to_array(new MultiUserEncryptionWrapping(['vault_id' => $vault->key, 'unlocker_type' => self::TYPE_RECOVERY]), false);
			$generation = (int)$vault->get('uev_key_generation');
			$rows = array();
			$wrap_under = array();
			foreach ($code_set['entries'] as $entry) {
				$row = self::reserve((int)$vault->key, self::TYPE_RECOVERY, null, null, $generation);
				$row->set('uew_code_set', $code_set['id']);
				$row->set('uew_code_index', (int)$entry[0]);
				$row->save();
				$rows[] = $row;
				$wrap_under[] = $row->wrapEntry($entry[1]);
			}
			$opened = $open($wrap_under);
			self::storeWrappings($rows, $opened['wrappings']);
			foreach ($old_rows as $row) {
				$row->soft_delete();
			}
			if ($also !== null) {
				$also();
			}
			return true;
		});
	}

	/** @var array<int,bool> rows reserve() saved in this request — never swept as stale */
	private static $reserved_this_request = array();

	/**
	 * Soft-delete reserved (empty) rows for this vault, type and credential
	 * that an earlier request left behind. Credential-less types (recovery,
	 * passphrase) match on the vault and type alone.
	 */
	private static function retireStaleReserved(int $vault_id, string $unlocker_type, $credential_id): void {
		$options = ['vault_id' => $vault_id, 'unlocker_type' => $unlocker_type, 'include_reserved' => true];
		if ($credential_id !== null) {
			$options['credential_id'] = (int)$credential_id;
		}
		$rows = new MultiUserEncryptionWrapping($options);
		foreach ($rows as $row) {
			if ((string)$row->get('uew_wrapped_secret_key') !== '' || isset(self::$reserved_this_request[(int)$row->key])) {
				continue;
			}
			$row->soft_delete();
		}
	}

	/** Tests only: forget what this process reserved, so a row it reserved reads
	 *  as another request's leftover. */
	public static function forgetReservationsForTests(): void {
		self::$reserved_this_request = array();
	}

	/** True while this row is reserved and not yet enrolled. */
	public function isReserved(): bool {
		return (string)$this->get('uew_wrapped_secret_key') === '';
	}

	/**
	 * This row's AD — what its wrapping is bound to. Only a saved row has one.
	 * A phone app's row also binds the keys the site wraps its next secret for:
	 * whoever could put their own key in the row would otherwise be handed the
	 * vault at the owner's next unlock.
	 */
	public function ad(): string {
		$ad = self::adFor((int)$this->get('uew_uev_user_encryption_vault_id'), (int)$this->key);
		if ((string)$this->get('uew_unlocker_type') !== self::TYPE_APP) {
			return $ad;
		}
		$app = $this->app_unlock();
		$bound = '';
		foreach (array((string)($app['x_public'] ?? ''), (string)($app['chip_public'] ?? ''), (string)($app['host'] ?? ''),
				(string)(int)$this->get('uew_apk_api_key_id')) as $part) {
			$bound .= pack('N', strlen($part)) . $part;
		}
		return $ad . ':app:' . hash('sha256', $bound);
	}

	/**
	 * What a phone app's row holds, binary parts decoded: host, x_public,
	 * chip_public, sealed, chip_ephemeral ('' where it has none).
	 */
	public function app_unlock(): array {
		$stored = $this->get_json_decoded('uew_app_unlock');
		if (!is_array($stored)) {
			return array();
		}
		$out = array('host' => (string)($stored['host'] ?? ''));
		foreach (array('x_public', 'chip_public', 'sealed', 'chip_ephemeral') as $name) {
			$raw = base64_decode((string)($stored[$name] ?? ''), true);
			$out[$name] = $raw === false ? '' : $raw;
		}
		return $out;
	}

	/** app_unlock()'s array as the column stores it. */
	private static function packAppUnlock(array $app): array {
		$out = array('host' => (string)$app['host']);
		foreach (array('x_public', 'chip_public', 'sealed', 'chip_ephemeral') as $name) {
			$out[$name] = base64_encode((string)($app[$name] ?? ''));
		}
		return $out;
	}

	/**
	 * Reserve the row of a phone app (AppUnlock::finish()): reserve(), with the
	 * sign-in it belongs to, the wrapping that approved it and its keys. ad()
	 * covers the keys, so they are in the row before anything is wrapped for it.
	 */
	public static function reserveForApp(int $vault_id, int $key_id, int $approved_by, string $label, int $key_generation, array $app): UserEncryptionWrapping {
		$row = self::reserve($vault_id, self::TYPE_APP, null, $label, $key_generation);
		$row->set('uew_apk_api_key_id', $key_id);
		$row->set('uew_approved_by_wrapping_id', $approved_by);
		$row->set('uew_app_unlock', self::packAppUnlock($app));
		$row->save();
		return $row;
	}

	/** The live row of the phone app signed in with this key, or null. */
	public static function forAppKey(int $vault_id, int $key_id): ?UserEncryptionWrapping {
		foreach (new MultiUserEncryptionWrapping(['vault_id' => $vault_id, 'unlocker_type' => self::TYPE_APP, 'app_key_id' => $key_id]) as $row) {
			return $row;
		}
		return null;
	}

	/**
	 * Write a phone app's next wrapping over its present one, and the sealed
	 * bytes its next answer comes from with it. False, and nothing written, when
	 * the row is gone or its wrapping is no longer the one this object read.
	 */
	public function replaceWrapped(string $wrapped_secret_key, array $app): bool {
		if ($wrapped_secret_key === '' || (string)$this->get('uew_unlocker_type') !== self::TYPE_APP) {
			throw new UserEncryptionWrappingException('Only a phone app\'s wrapping is replaced, and never by an empty one.');
		}
		$stored = json_encode(self::packAppUnlock($app));
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE ' . self::$tablename . ' SET uew_wrapped_secret_key = ?, uew_app_unlock = ?, uew_used_time = now()'
			. ' WHERE ' . self::$pkey_column . ' = ? AND uew_delete_time IS NULL AND uew_wrapped_secret_key = ?');
		$stmt->execute([$wrapped_secret_key, $stored, (int)$this->key, (string)$this->get('uew_wrapped_secret_key')]);
		if ($stmt->rowCount() !== 1) {
			return false;
		}
		$this->set_as_stored('uew_wrapped_secret_key', $wrapped_secret_key);
		$this->set_as_stored('uew_app_unlock', $stored);
		return true;
	}

	/**
	 * The wrapping on this vault that a passkey opens. Normally one is live per
	 * passkey. After a rotation that did not finish two generations are: the
	 * current one is taken (new arrivals seal to it), else the lowest; either
	 * way the state converges when the rotation is run again.
	 */
	public static function forPasskey(UserEncryptionVault $vault, int $passkey_id): ?UserEncryptionWrapping {
		$current = (int)$vault->get('uev_key_generation');
		$found = null;
		foreach (new MultiUserEncryptionWrapping(['vault_id' => $vault->key, 'unlocker_type' => self::TYPE_PASSKEY, 'credential_id' => $passkey_id]) as $row) {
			$generation = (int)$row->get('uew_key_generation');
			if ($generation === $current) {
				return $row;
			}
			if ($found === null || $generation < (int)$found->get('uew_key_generation')) {
				$found = $row;
			}
		}
		return $found;
	}

	/** The wrap-list entry for this row: the KEK the unlocker derived, and this row's AD. */
	public function wrapEntry(string $kek): array {
		return array('kek' => $kek, 'ad' => $this->ad());
	}

	/**
	 * A removed passphrase wrapping keeps its row and loses its wrapped
	 * secret. A secret wrapped under a phrase can be guessed against a copy of
	 * the database for as long as the blob exists, and nothing reads a removed
	 * one. Passkey and recovery wrappings keep theirs: their keys cannot be
	 * guessed, and VaultPreviousKeys::adoptRetired() opens retired passkey
	 * wrappings. A phone app's row loses its wrapped secret and its sealed bytes
	 * too: removing a phone erases what the site kept for it. And a passkey or a
	 * phrase that goes takes the phones it approved with it.
	 */
	function soft_delete() {
		$type = (string)$this->get('uew_unlocker_type');
		if (in_array($type, array(self::TYPE_PASSPHRASE, self::TYPE_APP), true)
				&& (string)$this->get('uew_wrapped_secret_key') !== '') {
			$this->set('uew_wrapped_secret_key', self::SCRUBBED);
		}
		if ($type === self::TYPE_APP) {
			$this->set('uew_app_unlock', null);
		}
		$result = parent::soft_delete();
		if ($result && ($type === self::TYPE_PASSKEY || $type === self::TYPE_PASSPHRASE)) {
			AppUnlock::forgetApprovedBy($this);
		}
		return $result;
	}

	/**
	 * Phase two of reserve(): persist the wrapping VaultUnlock produced for this
	 * row's AD. Guarded on the row still being live and still reserved, so a
	 * reservation another request retired meanwhile (a double submit) fails
	 * loudly instead of writing a wrapping onto a dead row.
	 */
	public function storeWrapped(string $wrapped_secret_key): void {
		if ($wrapped_secret_key === '') {
			throw new UserEncryptionWrappingException('A wrapping cannot be empty.');
		}
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE ' . self::$tablename . ' SET uew_wrapped_secret_key = ?'
			. ' WHERE ' . self::$pkey_column . ' = ? AND uew_delete_time IS NULL AND uew_wrapped_secret_key = \'\'');
		$stmt->execute([$wrapped_secret_key, (int)$this->key]);
		if ($stmt->rowCount() !== 1) {
			throw new UserEncryptionWrappingException('This wrapping reservation was superseded; run the enrolment again.');
		}
		$this->set('uew_wrapped_secret_key', $wrapped_secret_key);
		unset(self::$reserved_this_request[(int)$this->key]);
	}

	/** The unlocker array VaultUnlock::open()/openKey() takes for this row under $kek. */
	public function unlocker(string $kek): array {
		return array('wrapped' => (string)$this->get('uew_wrapped_secret_key'), 'kek' => $kek, 'ad' => $this->ad());
	}

	/**
	 * Store a batch of wrappings onto the rows they were produced for — the
	 * rows and the wrappings under the same keys, as VaultUnlock hands them
	 * back for a wrap list built from the rows' wrapEntry() calls.
	 *
	 * @param UserEncryptionWrapping[] $rows
	 * @param string[]                 $wrappings
	 */
	public static function storeWrappings(array $rows, array $wrappings): void {
		foreach ($rows as $slot => $row) {
			if (!isset($wrappings[$slot])) {
				throw new UserEncryptionWrappingException('No wrapping was produced for reserved wrapping row ' . (int)$row->key . '.');
			}
			$row->storeWrapped((string)$wrappings[$slot]);
		}
	}

	/**
	 * The distinct key generations with at least one live wrapping on this
	 * vault. More than one entry means a partially-completed rotation whose
	 * only exit is re-running the rotation — enrollment ceremonies check this
	 * and refuse, since a wrapping they created could not be tagged with a
	 * single truthful generation.
	 *
	 * @return int[]
	 */
	public static function liveGenerations(int $vault_id): array {
		$wrappings = new MultiUserEncryptionWrapping(['vault_id' => $vault_id]);
		$wrappings->load();
		$generations = [];
		foreach ($wrappings as $wrapping) {
			$generations[(int)$wrapping->get('uew_key_generation')] = true;
		}
		return array_keys($generations);
	}
}

class MultiUserEncryptionWrapping extends SystemMultiBase {
	protected static $model_class = 'UserEncryptionWrapping';

	protected function getMultiResults($only_count=false, $debug=false) {
		$filters = [];
		if (isset($this->options['vault_id']))
			$filters['uew_uev_user_encryption_vault_id'] = [$this->options['vault_id'], PDO::PARAM_INT];
		if (isset($this->options['unlocker_type']))
			$filters['uew_unlocker_type'] = [$this->options['unlocker_type'], PDO::PARAM_STR];
		if (isset($this->options['credential_id']))
			$filters['uew_pkc_passkey_credential_id'] = [$this->options['credential_id'], PDO::PARAM_INT];
		if (isset($this->options['app_key_id']))
			$filters['uew_apk_api_key_id'] = [$this->options['app_key_id'], PDO::PARAM_INT];
		if (isset($this->options['approved_by']))
			$filters['uew_approved_by_wrapping_id'] = [$this->options['approved_by'], PDO::PARAM_INT];
		if (isset($this->options['is_used']))
			$filters['uew_is_used'] = $this->options['is_used'] ? '= TRUE' : '= FALSE';
		// A reserved row (empty wrapping) is not an unlocker — see reserve().
		if (empty($this->options['include_reserved']))
			$filters['uew_wrapped_secret_key'] = "<> ''";
		$filters['uew_delete_time'] = (isset($this->options['deleted']) && $this->options['deleted']) ? "IS NOT NULL" : "IS NULL";
		return $this->_get_resultsv2('uew_user_encryption_wrappings', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
