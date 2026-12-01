<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class UserEncryptionVaultException extends SystemBaseException {}

/**
 * UserEncryptionVault - one row per (user, scope): the vault's identity. An
 * X25519 keypair whose PUBLIC half lives here in cleartext (anyone can seal
 * to it) and whose SECRET half is never stored here — only wrapped, one
 * wrapping per enrolled unlocker, in `uew_user_encryption_wrappings`.
 *
 * `uev_scope` names which vault this is. Which scopes exist is instance
 * configuration, declared in `vault_scopes.json` and in each plugin's
 * `vaultScopes` — see VaultScopes. `uev_custody` names where the secret key is
 * ever unwrapped ('server' = a VaultUnlock window; 'client' = the browser
 * only — a client-custody row's secret key must never be unwrapped
 * server-side).
 *
 * 'user' is the server-custody scope, shared by every consumer that needs the
 * server able to read while the member is present. Every other scope is client
 * custody, one keypair each.
 *
 * A client-custody scope's keypair is rotated by the browser in two steps: the
 * new public key waits in `uev_pending_public_key` (with the generation it
 * will become) while every sealed DEK is re-sealed to it, and the commit makes
 * it current.
 *
 * @version 1.9 - the usr_users foreign key is RESTRICT: vaults go with their user through the model
 * @version 1.8 - $anchor_fact = 'vault': every row carries a seal the database alone cannot forge
 *               (uev_anchor_seal, uev_anchor_counter); sealingPublicKey() checks it
 *               (specs/fortress_new_material_anchors.md)
 * @version 1.7 - comments: the window lives in RamStore, not APCu (strategy/object_free_window_store.md WP4)
 * @version 1.6 - keyIsOld(), oldKeyScopesFor() and oldKeyCounts() removed: every vault key is X-Wing
 * @version 1.5 - uev_previous_keys: the account vault's retired keys, each locked under the current key
 *               (VaultPreviousKeys), so content still sealed to one opens while the vault is open
 * @version 1.4 - keyIsOld(), oldKeyScopesFor() and oldKeyCounts(): a vault still on an old X25519 key, which its owner rotates
 *   (specs/post_quantum_sealing.md R7)
 * @version 1.3 - uev_recovery_time: when a recovery code last opened this vault
 *   (a reload may not reopen a browser-held vault from before it)
 * @version 1.2 - sealingPublicKey()/sealingKeyGeneration(): new material seals to a pending rotation's key
 * @version 1.1 - uev_pending_public_key / uev_pending_key_generation: a client-custody rotation in progress
 * @version 1.0
 */
class UserEncryptionVault extends SystemBase {
	public static $anchor_fact = 'vault';
	public static $prefix = 'uev';
	public static $tablename = 'uev_user_encryption_vaults';
	public static $access_class = 'config';
	public static $pkey_column = 'uev_user_encryption_vault_id';

	protected static $foreign_key_actions = [
		'uev_usr_user_id' => ['action' => 'permanent_delete'],
	];

	public static $api_readable = false;
	public static $api_writable = false;

	/**
	 * The server-custody scope, and the only one that can exist: setup, rotation
	 * and every ceremony unlock name it directly, and neither the ceremonies nor
	 * the reseal callback signature carry a scope. It stays a named constant
	 * because core code refers to it constantly and a bare 'user' reads worse.
	 *
	 * Client-custody scope names are not constants here — they come from
	 * VaultScopes, which is where a plugin declares its own.
	 */
	const SCOPE_USER = 'user';

	const CUSTODY_SERVER = 'server';
	const CUSTODY_CLIENT = 'client';

	public static $field_specifications = array(
		'uev_user_encryption_vault_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'uev_usr_user_id' => array('type'=>'int8', 'is_nullable'=>false, 'index'=>true, 'unique_with'=>array('uev_scope'),
			// RESTRICT: a user's delete removes their vaults through the model
			// ($foreign_key_actions), which retires each Fortress anchor seal; a
			// raw user delete that would drop vault rows unseen is refused (D5).
			'foreign_key'=>array('table'=>'usr_users', 'column'=>'usr_user_id', 'on_delete'=>'RESTRICT')),
		'uev_scope'          => array('type'=>'varchar(32)', 'is_nullable'=>false, 'default'=>'user'),
		'uev_custody'        => array('type'=>'varchar(10)', 'is_nullable'=>false, 'default'=>'server'),
		'uev_public_key'     => array('type'=>'text', 'is_nullable'=>false),
		'uev_salt'           => array('type'=>'text', 'is_nullable'=>false),
		'uev_kdf_params'     => array('type'=>'text', 'is_nullable'=>true),
		'uev_key_generation' => array('type'=>'int4', 'is_nullable'=>false, 'default'=>1),
		'uev_pending_public_key'     => array('type'=>'text', 'is_nullable'=>true),
		'uev_pending_key_generation' => array('type'=>'int4', 'is_nullable'=>true),
		// The account vault's retired keys, each wrapped under a KEK sealed to
		// the current key: JSON, newest first (VaultPreviousKeys).
		'uev_previous_keys'  => array('type'=>'text', 'is_nullable'=>true),
		// When a recovery code last opened this vault (UTC). A recovery code
		// used is a possible theft, so anything opened before it — a
		// browser-held vault waiting to reopen after a reload
		// (VaultClientResume) — must not reopen on its own.
		'uev_recovery_time'  => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// The Fortress anchor's seal over this row's key facts, and the counter
		// it covers (FortressAnchor). Written only by FortressAnchorRows.
		'uev_anchor_seal'    => array('type'=>'varchar(64)', 'is_nullable'=>true),
		'uev_anchor_counter' => array('type'=>'int8', 'is_nullable'=>false, 'default'=>0),
		'uev_create_time'   => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'uev_update_time'   => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	);

	/** The one vault row for a (user, scope), or null if not set up yet. */
	public static function loadForUser(int $user_id, string $scope = self::SCOPE_USER): ?UserEncryptionVault {
		$multi = new MultiUserEncryptionVault(['user_id' => $user_id, 'scope' => $scope]);
		$multi->load();
		return $multi->count() > 0 ? $multi->get(0) : null;
	}

	/**
	 * The public key new material is sealed to: the pending key while a
	 * client-custody rotation is under way, else the key in use. Once anything
	 * moved, the pending key is certain to become current, so material sealed
	 * during the rotation is never left on the key the commit retires.
	 */
	public function sealingPublicKey(): string {
		// The key must be the one the server sealed: a key planted by a
		// database write fails here (log-only until FortressAnchor::ENFORCE).
		FortressAnchorRows::verifyModel('vault', $this, (int)$this->get('uev_usr_user_id'));
		$pending = $this->get('uev_pending_public_key');
		return ($this->get('uev_pending_key_generation') !== null && (string)$pending !== '')
			? (string)$pending : (string)$this->get('uev_public_key');
	}

	/**
	 * When a recovery code last opened ANY of this user's vaults (UTC), or null.
	 * One set of codes opens them all, so one use counts for all.
	 */
	public static function lastRecoveryTime(int $user_id): ?string {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT MAX(uev_recovery_time) FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ?');
		$q->execute(array($user_id));
		$t = $q->fetchColumn();
		return ($t === false || $t === null) ? null : (string)$t;
	}

	/** Stamp a recovery-code use on every vault the user holds (see lastRecoveryTime()). */
	public static function stampRecovery(int $user_id): void {
		DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE uev_user_encryption_vaults SET uev_recovery_time = ? WHERE uev_usr_user_id = ?')
			->execute(array(gmdate('Y-m-d H:i:s'), $user_id));
	}

	/** The key generation that goes with sealingPublicKey(). */
	public function sealingKeyGeneration(): int {
		return $this->get('uev_pending_key_generation') !== null
			? (int)$this->get('uev_pending_key_generation') : (int)$this->get('uev_key_generation');
	}
}

class MultiUserEncryptionVault extends SystemMultiBase {
	protected static $model_class = 'UserEncryptionVault';

	protected function getMultiResults($only_count=false, $debug=false) {
		$filters = [];
		if (isset($this->options['user_id']))
			$filters['uev_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		if (isset($this->options['scope']))
			$filters['uev_scope'] = [$this->options['scope'], PDO::PARAM_STR];
		if (isset($this->options['custody']))
			$filters['uev_custody'] = [$this->options['custody'], PDO::PARAM_STR];
		if (isset($this->options['public_key']))
			$filters['uev_public_key'] = [$this->options['public_key'], PDO::PARAM_STR];
		return $this->_get_resultsv2('uev_user_encryption_vaults', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
