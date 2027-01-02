<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class PasskeyException extends SystemBaseException {}

/** A verified ceremony produced no PRF output — the hardware-limit refusal.
 *  Distinct so callers can branch on the type instead of sniffing the
 *  message; the wizard's fallback routing depends on telling this apart
 *  from a transport or validation failure. */
class PasskeyPrfUnsupportedException extends PasskeyException {}

/**
 * One enrolled WebAuthn credential. `pkc_source_json` is the library's
 * serialized CredentialRecord — the authoritative state every ceremony
 * round-trips through. The other columns are denormalized-on-write
 * conveniences for lookup and UI display.
 *
 * A passkey belongs to the domain it was made on (`pkc_rp_id`, the WebAuthn
 * relying party). After the site moves to another domain it can never sign in
 * or unlock anything here, so it does not count: MultiPasskey returns only the
 * passkeys made for the site's current domain unless asked for every one
 * (`any_domain`, for the lists a person removes them from). A row from before
 * the column existed (NULL) is taken as made here.
 *
 * @version 1.8 - reached_by(): how a browser can reach this passkey, for the lists it is asked from
 * @version 1.7 - names_that_confirm(): which passkeys can confirm a sensitive change, by name; address_known(): one whose
 *   address was never recorded may not work here
 * @version 1.6 - the export says touch_only
 * @version 1.5 - the words for an account with one passkey, and for one that lost its passkey (lost_words())
 * @version 1.4 - touch_only(): a key of its own that has never verified its person, and the words a page says to one
 * @version 1.3 - $test_fixture: the model testers' rows carry no domain, so they count as made here
 * @version 1.2 - pkc_rp_id: the domain a passkey was made on; one from another domain does not count
 * @version 1.1
 */
class Passkey extends SystemBase {

	/** vault_capability() answers. See the method for what each one is built
	 *  from and which of them is safe to act on. */
	const VAULT_CAPABLE   = 'capable';
	const VAULT_INCAPABLE = 'incapable';
	const VAULT_UNKNOWN   = 'unknown';

	/** What a page says to a person whose only keys are touch_only(), and the
	 *  two ways on: the first where an authenticator app would do, the second
	 *  where only an administrator can help. */
	const TOUCH_ONLY_WORDS  = 'This key can only confirm that you have it, not that it is you.';
	const TOUCH_ONLY_APP    = 'Add an authenticator app to do this.';
	const TOUCH_ONLY_ADMIN  = 'Ask this site\'s administrator to help you.';

	/** Said before a first passkey is added: which ones can hold an encryption
	 *  key as well. The full list is includes/vault_passphrase_fallback_notice.php;
	 *  keep the two in step. */
	const WHICH_HOLD_A_KEY  = 'Any passkey can sign you in. To also lock your mail or files with it, save it in Apple Passwords, Google Password Manager, 1Password or Proton Pass, or use a security key such as a YubiKey 5 with a PIN set. Passkeys saved in Bitwarden, Dashlane or KeePassXC usually can only sign you in.';

	/** Said where a passkey is asked for by name: what it means when the browser does not offer one, or a key refuses. */
	const UNFAMILIAR_WORDS  = 'If your browser doesn\'t offer one of these, or a security key says it doesn\'t look familiar, that passkey is not there: it is on another device or key, it was reset, or it was made when this site had another address.';

	/** Said while one passkey is the account's only second factor. */
	const ONLY_ONE_WORDS    = 'This passkey is the only one on your account. If you lose it, your password alone may not let you back in. Add a second passkey or an authenticator app.';

	public static $prefix = 'pkc';
	public static $tablename = 'pkc_passkey_credentials';
	public static $access_class = 'restricted';
	public static $pkey_column = 'pkc_passkey_credential_id';

	protected static $foreign_key_actions = [
		'pkc_usr_user_id' => ['action' => 'permanent_delete'],
	];

	public static $api_readable = true;
	public static $api_writable = false;
	public static $api_unreadable_fields = array('pkc_source_json');
	public static $api_unwritable_fields = array();
	// The owner's own security page badges each passkey with what it can do for
	// the vault, and that answer is derived (vault_capability()), not a column.
	public static $api_derived_fields = array('vault_capability', 'touch_only', 'works_here', 'address_known');

	// The model testers' generated rows are made here: a generated pkc_rp_id
	// would name a domain the site does not have, and the collection, which
	// returns only this domain's passkeys, would rightly show none of them.
	public static $test_fixture = array('values' => array('pkc_rp_id' => null));

	public static $field_specifications = array(
		'pkc_passkey_credential_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'pkc_usr_user_id'           => array('type'=>'int8', 'is_nullable'=>false, 'index'=>true,
			'foreign_key'=>array('table'=>'usr_users', 'column'=>'usr_user_id', 'on_delete'=>'CASCADE')),
		'pkc_credential_id'         => array('type'=>'text', 'is_nullable'=>false),
		'pkc_source_json'           => array('type'=>'text', 'is_nullable'=>false),
		'pkc_sign_count'            => array('type'=>'int8', 'is_nullable'=>false, 'default'=>0),
		'pkc_transports'            => array('type'=>'text', 'is_nullable'=>true),
		'pkc_aaguid'                => array('type'=>'varchar(64)', 'is_nullable'=>true),
		'pkc_prf_capable'           => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// Stamped when a VERIFIED derivation ceremony returned no PRF output —
		// the only proof an authenticator cannot hold a vault key. Distinct
		// from pkc_prf_capable=false, which merely means "never demonstrated".
		'pkc_prf_failed_time'       => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'pkc_discoverable'          => array('type'=>'bool', 'is_nullable'=>true),
		'pkc_attachment'            => array('type'=>'varchar(16)', 'is_nullable'=>true),
		'pkc_label'                 => array('type'=>'varchar(255)', 'is_nullable'=>true),
		// The relying party (the site's host) the credential was made for. NULL:
		// not known, until the passkey answers here (address_known()).
		'pkc_rp_id'                 => array('type'=>'varchar(253)', 'is_nullable'=>true),
		'pkc_create_time'          => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'pkc_last_used_time'        => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'pkc_delete_time'           => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	);

	// A revoked row keeps its credential id; a fresh re-enrollment of the
	// same physical credential must still be free to insert.
	public static $index_specifications = array(
		array('columns'=>array('pkc_credential_id'), 'unique'=>true, 'where'=>'pkc_delete_time IS NULL'),
	);

	/**
	 * The site's own domain, the relying party its passkeys are made for, in
	 * lower case: the host of the webDir setting, and nothing a request says.
	 * Without webDir it is '' and no passkey is judged by domain (every one
	 * counts): a request's Host header must never be able to switch a factor
	 * off.
	 */
	public static function current_rp_id(): string {
		$web_dir = trim((string)Globalvars::get_instance()->get_setting('webDir'));
		if ($web_dir === '') {
			return '';
		}
		$web_dir = preg_replace('#^https?://#i', '', $web_dir);
		return strtolower((string)parse_url('https://' . $web_dir, PHP_URL_HOST));
	}

	/** Whether this passkey was made for the site's current domain, so it can still be used here. */
	public function works_here(): bool {
		$rp = (string)$this->get('pkc_rp_id');
		$here = self::current_rp_id();
		return $rp === '' || $here === '' || strcasecmp($rp, $here) === 0;
	}

	/**
	 * Whether the address this passkey was made for is known. One from before
	 * addresses were recorded, not used since, may be from an earlier address
	 * of the site, or from the site this one was copied from. It still counts
	 * as the account's second factor, so nobody gets past a factor by the
	 * doubt, but not as a way into a vault (VaultUnlock's unlocker floor).
	 * Answering here once settles it (PasskeyService::_checkAssertion()), and
	 * so may another passkey's answer (settle_addresses()).
	 */
	public function address_known(): bool {
		return (string)$this->get('pkc_rp_id') !== '' || self::current_rp_id() === '';
	}

	/**
	 * Record the address of every passkey that another one vouches for. A
	 * passkey known to be made for the present address shows the site had it
	 * already on the day that passkey was made, so any passkey made or used
	 * from that day on is for it too. (Taken as read: a site does not leave an
	 * address and come back to it.) Returns how many it settled.
	 */
	public static function settle_addresses(): int {
		$rp_id = self::current_rp_id();
		if ($rp_id === '') {
			return 0;
		}
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE pkc_passkey_credentials SET pkc_rp_id = ? WHERE pkc_rp_id IS NULL
			   AND GREATEST(pkc_create_time, pkc_last_used_time) >=
			       (SELECT MIN(pkc_create_time) FROM pkc_passkey_credentials WHERE pkc_rp_id = ?)');
		$stmt->execute(array($rp_id, $rp_id));
		return $stmt->rowCount();
	}

	/**
	 * Owner-ONLY read — tighter than the platform's owner-or-staff default.
	 * Passkeys are authentication credentials (credential id, AAGUID, sign
	 * counts, PRF capability): no one but the owner has a reason to read them,
	 * staff included. Admin support surfaces manage users, not credentials;
	 * revocation flows act on the session user's own rows. On the API's
	 * collection path a non-owned row throws here and is skipped, so any
	 * caller — any permission — only ever receives their own passkeys.
	 */
	function authenticate_read($data) {
		$owner_matches = $this->get('pkc_usr_user_id') == $data['current_user_id'];
		if (!$owner_matches) {
			throw new SystemAuthenticationError(
				'Passkeys are readable only by their owner.');
		}
	}

	/**
	 * Can this credential ever unlock a Sealed Vault? Three answers, derived on
	 * read from stored signals rather than held as a stored verdict:
	 *
	 *   capable   - it has already evaluated PRF. verifyDerivation() sets
	 *               pkc_prf_capable on the first success, so this is evidence.
	 *   incapable - the browser fell back to CTAP1 at registration: a U2F-only
	 *               key, which can neither verify a user nor evaluate
	 *               hmac-secret, so it can never unlock a vault whatever the
	 *               owner does to it.
	 *   unknown   - anything else, and deliberately PERMISSIVE. Windows Hello
	 *               omits prf.enabled at creation and evaluates PRF fine at
	 *               assertion, so registration-time reporting must never be the
	 *               thing that stops an attempt.
	 *
	 * Two independent evidence sets reach `incapable`; either is sufficient.
	 *
	 * The first is what registration records now: PRF not reported, the
	 * credential explicitly non-discoverable, and attachment explicitly
	 * cross-platform. All three must be KNOWN and negative — a null is the
	 * absence of a signal, not a negative one.
	 *
	 * The second reads what was stored all along, for credentials enrolled
	 * before those columns existed. `uvInitialized` in the library's
	 * CredentialRecord is a latch: set at registration and, while false, raised
	 * by the first assertion that verifies the user
	 * (AuthenticatorAssertionResponseValidator, WebAuthn § 26.3). It never
	 * returns to false. So false here means this credential has never verified a
	 * user in its life — which a FIDO2 key with a PIN would have done at its
	 * first sign-in. Paired with transports that exclude `internal` (platform
	 * authenticators are the known false negative this whole design exists to
	 * accommodate), that is the same conclusion from the signals available.
	 *
	 * `incapable` is safe to act on in one specific way: a credential that never
	 * supported PRF cannot have completed a derivation, so it cannot hold a
	 * vault wrapping. Excluding it from a vault ceremony can never remove a
	 * working unlocker.
	 */
	public function vault_capability(): string {
		if ($this->get('pkc_prf_capable')) {
			return self::VAULT_CAPABLE;
		}

		// A verified ceremony that produced no PRF output is the strongest
		// evidence there is — stronger than any registration-time signal.
		if ($this->get('pkc_prf_failed_time')) {
			return self::VAULT_INCAPABLE;
		}

		$discoverable = $this->get('pkc_discoverable');
		$attachment   = $this->get('pkc_attachment');
		if ($discoverable !== null && !$discoverable && $attachment === 'cross-platform') {
			return self::VAULT_INCAPABLE;
		}

		if ($this->uv_never_performed() && !$this->is_platform_authenticator()) {
			return self::VAULT_INCAPABLE;
		}

		return self::VAULT_UNKNOWN;
	}

	/** True only when the stored CredentialRecord says user verification has
	 *  never happened. A missing flag is not evidence and returns false. */
	public function uv_never_performed(): bool {
		$source = json_decode((string)$this->get('pkc_source_json'), true);
		return is_array($source) && array_key_exists('uvInitialized', $source)
			&& $source['uvInitialized'] === false;
	}

	/**
	 * Whether this key answers to a touch and proves nothing about who touched
	 * it: it has never verified its person (uv_never_performed()), and it is a
	 * key of its own, not one built into a device. An old U2F key is one, and so
	 * is a newer key whose PIN was never set.
	 *
	 * What the browser reported at registration (pkc_attachment) says whether it
	 * is a key of its own; the transports decide only where it said nothing. A
	 * passkey with neither on record is not touch-only.
	 *
	 * Password sign-in takes a touch from such a key
	 * (PasskeyService::verifySecondFactor()), and nothing sensitive does. The
	 * first verified answer ends it for good. Not vault_capability()
	 * `incapable`, which keys that can verify also reach.
	 */
	public function touch_only(): bool {
		if (!$this->uv_never_performed()) {
			return false;
		}
		$attachment = (string)$this->get('pkc_attachment');
		if ($attachment !== '') {
			return $attachment === 'cross-platform';
		}
		return !$this->is_platform_authenticator();
	}

	/** Carries the derived capability alongside the columns, so every reader —
	 *  the API, the security page, the passkey lab — gets the same answer from
	 *  the same method rather than re-deriving it from raw signals. */
	function export_as_array() {
		$out = parent::export_as_array();
		$out['vault_capability'] = $this->vault_capability();
		$out['touch_only'] = $this->touch_only();
		$out['works_here'] = $this->works_here();
		$out['address_known'] = $this->address_known();
		return $out;
	}

	/** Built into the device (Touch ID, Windows Hello) rather than a removable
	 *  security key. An empty/absent transport list is not a claim either way,
	 *  so it counts as platform — the conservative side, since that is what
	 *  keeps a credential out of `incapable`. */
	public function is_platform_authenticator(): bool {
		$transports = json_decode((string)$this->get('pkc_transports'), true);
		if (!is_array($transports) || !$transports) {
			return true;
		}
		return in_array('internal', $transports, true);
	}

	/**
	 * What an account that has passkeys and no authenticator app is told where
	 * a passkey is asked for: how it gets back in when the passkey is gone. An
	 * administrator may have nobody to ask, so one is told of the server's tool,
	 * except on a hosted site, whose administrators have no server to run it on.
	 */
	public static function lost_words(User $user): string {
		if (Access::allows(10, (int)$user->get('usr_permission'))) {
			return 'Lost your passkey? Another administrator can let you back in from your account\'s page in the admin area. '
				. (HostedPlanNotice::hostedHere() ? 'If there is no other administrator, contact support.'
					: 'Or, on the server, run reset_admin_password.php --clear-second-factor in the folder maintenance_scripts/sysadmin_tools.');
		}
		return 'Lost your passkey? Ask this site\'s administrator to let you back in. Your password then signs you in.';
	}

	/**
	 * Whether this passkey never leaves the computer or phone it was made on:
	 * built into it (Windows Hello, Touch ID with no password manager), not
	 * reachable by scanning a code, and never copied to another device. False
	 * where the browser did not say.
	 */
	public function only_on_its_device(): bool {
		$transports = json_decode((string)$this->get('pkc_transports'), true);
		$source = json_decode((string)$this->get('pkc_source_json'), true);
		return is_array($transports) && in_array('internal', $transports, true) && !in_array('hybrid', $transports, true)
			&& ($source['backupEligible'] ?? null) === false;
	}

	/**
	 * How a browser can reach this passkey, for the list it is asked from:
	 * WebAuthn's transports. What was reported when it was added, made wider
	 * where that was only how it was reached that day: a security key may be
	 * plugged in or tapped, and a passkey that is kept in an account
	 * (backupEligible) may be on a phone. Empty, which lets the browser offer
	 * everything, when nothing was reported.
	 *
	 * @return string[]
	 */
	public function reached_by(): array {
		$known = array('usb', 'nfc', 'ble', 'smart-card', 'internal', 'hybrid');
		$reported = json_decode((string)$this->get('pkc_transports'), true);
		$reported = is_array($reported) ? array_values(array_intersect($known, $reported)) : array();
		if (!$reported) {
			return array();
		}
		if (in_array('internal', $reported, true) || in_array('hybrid', $reported, true)) {
			return $this->only_on_its_device() ? $reported : array_values(array_unique(array_merge($reported, array('internal', 'hybrid'))));
		}
		return array_values(array_unique(array_merge($reported, array('usb', 'nfc', 'ble'))));
	}

	/**
	 * The names of $user's passkeys that can confirm it is them: made for this
	 * site's address, and not touch_only(). One that may not work here
	 * (address_known()), or that is only_on_its_device(), says so. With
	 * $made_before (epoch seconds), only those older than that; with $only, only
	 * those row ids.
	 *
	 * @return string[]
	 */
	public static function names_that_confirm(User $user, int $made_before = 0, ?array $only = null): array {
		$names = array();
		foreach (new MultiPasskey(array('user_id' => (int)$user->key)) as $passkey) {
			if ($passkey->touch_only() || ($only !== null && !in_array((int)$passkey->key, array_map('intval', $only), true))
					|| ($made_before > 0 && (int)strtotime($passkey->get('pkc_create_time') . ' UTC') >= $made_before)) {
				continue;
			}
			$names[] = (trim((string)$passkey->get('pkc_label')) ?: 'Passkey')
				. (!$passkey->address_known() ? ' (may not work here)'
					: ($passkey->only_on_its_device() ? ' (only on the device it was added on)' : ''));
		}
		return $names;
	}

	/** Whether this account ever held a passkey: one taken away since counts, and so does one made for another address. */
	public static function ever_held_by(int $user_id): bool {
		foreach (array(false, true) as $deleted) {
			if ((new MultiPasskey(array('user_id' => $user_id, 'any_domain' => true, 'deleted' => $deleted)))->count_all() > 0) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether this account has any credential that could still hold a vault
	 * key — `capable`, or `unknown` and therefore worth attempting.
	 *
	 * This is the gate for the bypass-phrase compatibility fallback
	 * (docs/sealed_vault.md § When a passkey cannot hold the key). It answers
	 * FALSE only when every live credential is provably incapable, so the
	 * weaker unlocker can never be reached by an account that has a working
	 * passkey route. Read it on the server before honouring any phrase-first
	 * request — a hidden button is not a gate.
	 */
	public static function userHasVaultCapableOption(int $user_id): bool {
		$passkeys = new MultiPasskey(array('user_id' => $user_id));
		foreach ($passkeys as $passkey) {
			if ($passkey->vault_capability() !== self::VAULT_INCAPABLE) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the bypass-phrase bootstrap is permitted for this account: it
	 * holds at least one passkey and every one of them is provably incapable.
	 *
	 * The count requirement is what keeps this a compatibility fallback rather
	 * than a preference — an account with no passkeys at all is sent to enrol
	 * one, and only becomes eligible if that credential then fails a real
	 * derivation. Nobody can reach the weaker unlocker by simply owning
	 * nothing.
	 */
	public static function userNeedsPassphraseFallback(int $user_id): bool {
		$passkeys = new MultiPasskey(array('user_id' => $user_id));
		return $passkeys->count_all() > 0 && !self::userHasVaultCapableOption($user_id);
	}
}

class MultiPasskey extends SystemMultiBase {
	protected static $model_class = 'Passkey';

	protected function getMultiResults($only_count=false, $debug=false) {
		$filters = [];
		if (isset($this->options['user_id']))
			$filters['pkc_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		if (isset($this->options['credential_id']))
			$filters['pkc_credential_id'] = [$this->options['credential_id'], PDO::PARAM_STR];
		if (isset($this->options['prf_capable']))
			$filters['pkc_prf_capable'] = $this->options['prf_capable'] ? '= TRUE' : '= FALSE';
		// Only passkeys that work on this domain, unless every one is asked for
		// (or the site has no webDir to judge by). Stamped in lower case.
		$rp_id = empty($this->options['any_domain']) ? Passkey::current_rp_id() : '';
		if ($rp_id !== '')
			$filters['(pkc_rp_id'] = SqlCondition::bind('= ? OR pkc_rp_id IS NULL)', $rp_id);
		$filters['pkc_delete_time'] = (isset($this->options['deleted']) && $this->options['deleted']) ? "IS NOT NULL" : "IS NULL";
		return $this->_get_resultsv2('pkc_passkey_credentials', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
