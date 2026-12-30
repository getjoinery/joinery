<?php
/**
 * RecoveryReadiness — the registry behind the Recovery Readiness page
 * (/admin/admin_recovery_readiness): every secret that must exist OUTSIDE the
 * platform for data to survive, derived live from system state, each with a
 * verify tool and a canonical password-manager label.
 *
 * Two sources of items:
 *   - Core: the site's backup recovery key and one console item per backup
 *     target (BackupReadinessItems), and the signed-in user's Sealed Vault
 *     recovery codes, one item per scope that actually has a vault.
 *   - Plugins: a `recoveryReadiness` array in plugin.json (the PluginProvisioning
 *     declaration pattern), each entry `{"call": "Class::method"}` resolving into
 *     the plugin's includes/ directory. The method returns a list of item arrays.
 *
 * Item shape (normalized):
 *   key         stable ledger key, e.g. 'backup_recovery_key'
 *   title       short name shown as the card heading
 *   protects    plain-language sentence: what is lost without it
 *   label       canonical password-manager entry name (with fingerprint)
 *   facts       [display label => value] non-secret facts (fingerprint, bucket…)
 *   verify      'ceremony' | 'dry_run' | 'attested' | null
 *   state       'ready' | 'not_configured' | 'error'
 *   state_text  shown when not ready (e.g. "no recovery story configured")
 *   warnings    [strings] e.g. low recovery codes, no passkey
 *   ceremony    (verify=ceremony) [challenge, public_key, cli_command]
 *   scope       (verify=dry_run) vault scope; custody 'server'|'client'
 *
 * The ledger (RecoveryVerification) stores pass/fail + when, per user — never
 * the secret. Staleness = newest passed row older than STALE_DAYS, or none, or
 * older than the codes themselves: a vault item carries `codes_since`, when its
 * newest live recovery code was made, and a check that predates it proved codes
 * that no longer exist (regenerated, or retired by a key rotation).
 *
 * @version 1.4.5 - a passkey is a way in only when it is known to be made for this address (Passkey::address_known())
 * @version 1.4.4 - the list of vaults at risk leaves out a content vault that opens through the root
 * @version 1.4.3 - the site's own items read the newest pass by anyone; only vault cards are per user
 * @version 1.4.2 - a passkey wrapping counts as a way in only while its passkey is live and made for this domain
 * @version 1.4.1 - the code check opens once and closes (VaultUnlock::openOnce()); a key holder that did not
 *   answer says so instead of calling the code wrong
 * @version 1.4.0 - the backup recovery key and bucket console items are core (BackupReadinessItems)
 * @version 1.3.0 - with the root vault, one card for the one code set (the account and root-opened vaults fold into it)
 * @version 1.2.0 - a check older than the newest live recovery code is stale (codes_since)
 * @version 1.1.0 - counts and checks only the unlockers of the key generation in use
 * @version 1.0.0
 */

require_once(__DIR__ . '/PathHelper.php');
require_once(PathHelper::getIncludePath('data/recovery_verifications_class.php'));

class RecoveryReadiness {

	const STALE_DAYS = 180;
	const MANIFEST_KEY = 'recoveryReadiness';
	const LOW_CODE_THRESHOLD = 3;

	/**
	 * Every must-save item for this session's user, ledger state attached,
	 * ordered: the site's backup items, then plugin items, then the user's
	 * vault scopes.
	 */
	public static function items(SessionControl $session) {
		$site = array();
		foreach (self::backupItems() as $item) {
			$site[] = $item;
		}
		foreach (self::pluginItems() as $item) {
			$site[] = $item;
		}
		// The site's own items (the backup key, the buckets, a plugin's) are facts about the
		// site: the newest pass counts whoever made it. A member's vault codes are theirs.
		return array_merge(
			self::attachLedger($site, null),
			self::attachLedger(self::vaultItems((int)$session->get_user_id()), (int)$session->get_user_id()));
	}

	/**
	 * The signed-in user's vault cards only — the member-facing surface
	 * (/profile/security). Same items, same ledger, no platform items.
	 */
	public static function memberVaultItems(SessionControl $session) {
		return self::attachLedger(
			self::vaultItems((int)$session->get_user_id()),
			(int)$session->get_user_id()
		);
	}

	private static function attachLedger(array $items, $user_id) {
		$latest = RecoveryVerification::latest_passed(
			array_map(function ($i) { return $i['key']; }, $items),
			$user_id
		);
		$stale_before = gmdate('Y-m-d H:i:s', time() - self::STALE_DAYS * 86400);
		foreach ($items as &$item) {
			$item['last_verified'] = isset($latest[$item['key']]) ? $latest[$item['key']] : null;
			// A check that predates the newest live code proved codes that are
			// gone (regenerated, or retired by a key rotation): it says nothing
			// about the ones the member holds now.
			// Both compared to the second: the ledger records whole seconds,
			// the wrapping's creation time carries microseconds.
			$codes_since = isset($item['codes_since']) ? substr((string)$item['codes_since'], 0, 19) : '';
			$item['codes_changed'] = $item['last_verified'] !== null && $codes_since !== ''
				&& substr((string)$item['last_verified'], 0, 19) < $codes_since;
			$item['stale'] = ($item['state'] === 'ready')
				&& ($item['last_verified'] === null || $item['last_verified'] < $stale_before || $item['codes_changed']);
		}
		unset($item);
		return $items;
	}

	// ── Core backup items ──────────────────────────────────────────────────

	private static function backupItems() {
		$items = array();
		try {
			$provided = BackupReadinessItems::items();
		} catch (\Throwable $e) {
			return array(self::normalize(array(
				'key'        => 'backup_items_error',
				'title'      => 'Backup readiness items',
				'state'      => 'error',
				'state_text' => 'Backup readiness items failed: ' . $e->getMessage(),
			)));
		}
		foreach ($provided as $item) {
			$items[] = self::normalize($item);
		}
		return $items;
	}

	// ── Plugin items ───────────────────────────────────────────────────────

	private static function pluginItems() {
		require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
		$items = array();
		foreach (PluginHelper::getActivePlugins() as $plugin => $helper) {
			$declared = $helper->get(self::MANIFEST_KEY, array());
			if (!is_array($declared)) {
				continue;
			}
			foreach ($declared as $declaration) {
				$call = is_array($declaration) ? ($declaration['call'] ?? '') : '';
				$provider = self::resolveCall($plugin, $call);
				if ($provider === null) {
					$items[] = self::errorItem($plugin, "Readiness provider {$call} could not be loaded.");
					continue;
				}
				try {
					$provided = call_user_func($provider);
				} catch (\Throwable $e) {
					$items[] = self::errorItem($plugin, 'Readiness provider failed: ' . $e->getMessage());
					continue;
				}
				foreach (is_array($provided) ? $provided : array() as $item) {
					if (!is_array($item) || empty($item['key'])) {
						continue;
					}
					$item['_plugin'] = $plugin;
					$items[] = self::normalize($item);
				}
			}
		}
		return $items;
	}

	private static function errorItem($plugin, $reason) {
		return self::normalize(array(
			'key'        => 'plugin_error_' . $plugin,
			'title'      => ucfirst($plugin) . ' readiness items',
			'state'      => 'error',
			'state_text' => $reason,
		));
	}

	private static function normalize(array $item) {
		return array_merge(array(
			'title'        => $item['key'],
			'protects'     => '',
			'label'        => '',
			'facts'        => array(),
			'verify'       => null,
			'state'        => 'ready',
			'state_text'   => '',
			'warnings'     => array(),
			'instructions' => '',
			'action_url'   => '',
			'action_url_label' => '',
			'_plugin'      => null,
		), $item);
	}

	/**
	 * Resolve "Class::method": a core item's class by name, a plugin item's
	 * against its plugin's includes/ directory (the PluginProvisioning
	 * convention). Returns a callable or null.
	 */
	private static function resolveCall($plugin, $call) {
		if (!is_string($call) || substr_count($call, '::') !== 1) {
			return null;
		}
		list($class, $method) = explode('::', $call, 2);
		if (!class_exists($class) && $plugin !== null) {
			$file = PathHelper::getIncludePath('plugins/' . $plugin . '/includes/' . $class . '.php');
			if (is_file($file)) {
				require_once($file);
			}
		}
		if (!class_exists($class) || !method_exists($class, $method)) {
			return null;
		}
		return array($class, $method);
	}

	// ── Core vault items ───────────────────────────────────────────────────

	private static function vaultItems($user_id) {
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
		require_once(PathHelper::getIncludePath('data/user_encryption_wrappings_class.php'));
		require_once(PathHelper::getIncludePath('includes/VaultScopes.php'));

		$vaults = new MultiUserEncryptionVault(array('user_id' => $user_id));
		$vaults->load();

		// One set of codes opens everything (specs/one_vault_experience.md
		// § R6, review B7): with the root vault in place, its card is the one
		// card. The account vault's codes are the same set, and a content vault
		// that opens through the root has no codes of its own worth checking.
		$has_root = false;
		foreach ($vaults as $vault) {
			if ((string)$vault->get('uev_scope') === VaultScopes::ROOT_SCOPE) {
				$has_root = true;
			}
		}

		$items = array();
		foreach ($vaults as $vault) {
			$scope = (string)$vault->get('uev_scope');
			// A vault whose scope nothing declares belongs to a deactivated
			// plugin. It is INERT, not broken: no card, no unlock, and the rows
			// are never touched, so reactivating restores everything.
			if (!VaultScopes::isRegistered($scope)) {
				continue;
			}
			$counts = self::wrappingCounts((int)$vault->key);
			if ($has_root && ($scope === UserEncryptionVault::SCOPE_USER || $counts['root'] > 0)) {
				continue;
			}

			$warnings = array();
			if ($counts['recovery'] < self::LOW_CODE_THRESHOLD) {
				$warnings[] = 'Only ' . $counts['recovery'] . ' unused recovery '
					. ($counts['recovery'] === 1 ? 'code is' : 'codes are') . ' left — generate a fresh set.';
			}
			if ($counts['passkey'] === 0) {
				$warnings[] = 'No passkey is enrolled for this vault — recovery codes and '
					. ($counts['passphrase'] > 0 ? 'the passphrase are' : 'nothing else is')
					. ' the only way in.';
			}

			$custody = (string)$vault->get('uev_custody');

			// Client custody: the code never reaches the server, so the browser
			// needs the user's own wrapping rows to attempt the unwrap locally.
			// These are the same opaque blobs vault_client_status already hands
			// the member-area keyring — nothing new is exposed.
			$client_wrappings = array();
			if ($custody === UserEncryptionVault::CUSTODY_CLIENT) {
				$client_wrappings = self::clientRecoveryWrappings($vault, $scope);
			}

			$items[] = self::normalize(array(
				'key'      => 'vault_codes_' . $scope,
				'title'    => $scope === VaultScopes::ROOT_SCOPE ? 'Vault recovery codes' : VaultScopes::labelFor($scope) . ' recovery codes',
				'protects' => $custody === 'client'
					? 'This content is end-to-end encrypted. If every unlocker is lost, nobody — including this server — can ever open it again.'
					: 'Encrypted content in this vault. Losing every unlocker makes it permanently unreadable.',
				'label'    => $scope === VaultScopes::ROOT_SCOPE ? '{site} — vault recovery codes ({account})'
					: '{site} — ' . $scope . ' vault recovery codes ({account})',
				'facts'    => array(
					'Unused recovery codes' => (string)$counts['recovery'],
					'Passkeys enrolled'     => (string)$counts['passkey'],
					'Bypass passphrase'     => $counts['passphrase'] > 0 ? 'set' : 'not set',
					'Custody'               => $custody === 'client' ? 'client (browser-held keys)' : 'server',
				),
				'verify'   => 'dry_run',
				'scope'    => $scope,
				'custody'  => $custody,
				'codes_since' => $counts['codes_since'],
				'client_wrappings' => $client_wrappings,
				'warnings' => $warnings,
			));
		}
		return $items;
	}

	/**
	 * Unused recovery wrappings for a client-custody vault, shaped for the
	 * browser dry run: [{wrapped, salt, ad}]. The AD string mirrors
	 * vault-keyring.js adFor(scope, 'recovery') — the binding these blobs were
	 * wrapped under in the browser.
	 */
	private static function clientRecoveryWrappings($vault, $scope) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT uew_wrapped_secret_key, uew_salt
			   FROM uew_user_encryption_wrappings
			  WHERE uew_uev_user_encryption_vault_id = ?
			    AND uew_unlocker_type = 'recovery' AND uew_is_used = false AND uew_delete_time IS NULL
			    AND uew_key_generation = ?");
		$q->execute(array((int)$vault->key, (int)$vault->get('uev_key_generation')));
		$rows = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$salt = (string)$row['uew_salt'];
			if ($salt === '') {
				$salt = (string)$vault->get('uev_salt');
			}
			$rows[] = array(
				'wrapped' => (string)$row['uew_wrapped_secret_key'],
				'salt'    => $salt,
				'ad'      => 'vault:' . $scope . ':recovery',
			);
		}
		return $rows;
	}

	private static function wrappingCounts($vault_id) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT
			    COUNT(*) FILTER (WHERE uew_unlocker_type = 'recovery' AND uew_is_used = false AND uew_delete_time IS NULL) AS recovery,
			    -- a passkey wrapping is a way in only while its passkey is live and known to be made for this domain
			    COUNT(*) FILTER (WHERE uew_unlocker_type = 'passkey' AND uew_delete_time IS NULL
			        AND EXISTS (SELECT 1 FROM pkc_passkey_credentials p WHERE p.pkc_passkey_credential_id = uew_pkc_passkey_credential_id AND p.pkc_delete_time IS NULL AND (:rp = '' OR p.pkc_rp_id = :rp))) AS passkey,
			    COUNT(*) FILTER (WHERE uew_unlocker_type = 'passphrase' AND uew_delete_time IS NULL) AS passphrase,
			    COUNT(*) FILTER (WHERE uew_unlocker_type = 'root' AND uew_delete_time IS NULL) AS root,
			    MAX(uew_create_time) FILTER (WHERE uew_unlocker_type = 'recovery' AND uew_delete_time IS NULL) AS codes_since
			   FROM uew_user_encryption_wrappings
			  WHERE uew_uev_user_encryption_vault_id = :vault
			    -- the key in use; a client-custody rotation's pending unlockers do not count yet
			    AND uew_key_generation = (SELECT uev_key_generation FROM uev_user_encryption_vaults
			                               WHERE uev_user_encryption_vault_id = uew_uev_user_encryption_vault_id)");
		$q->execute(array(':vault' => $vault_id, ':rp' => Passkey::current_rp_id()));
		$row = $q->fetch(PDO::FETCH_ASSOC) ?: array();
		return array(
			'recovery'   => (int)($row['recovery'] ?? 0),
			'passkey'    => (int)($row['passkey'] ?? 0),
			'passphrase' => (int)($row['passphrase'] ?? 0),
			'root'       => (int)($row['root'] ?? 0),
			// When the newest live recovery code was made (UTC); a verification
			// older than this proved codes that no longer exist.
			'codes_since' => isset($row['codes_since']) && $row['codes_since'] !== null ? (string)$row['codes_since'] : null,
		);
	}

	// ── Verification ───────────────────────────────────────────────────────

	/**
	 * Verify an item and append the ledger row. Returns
	 * ['ok' => bool, 'message' => string]. The caller has already gated on
	 * permission and step-up; this dispatches by the item's verify type.
	 */
	public static function verifyItem($item_key, array $input, SessionControl $session) {
		$found = null;
		foreach (self::items($session) as $item) {
			if ($item['key'] === $item_key) {
				$found = $item;
				break;
			}
		}
		if ($found === null || $found['state'] !== 'ready') {
			return array('ok' => false, 'message' => 'Unknown or unavailable item.');
		}
		$user_id = (int)$session->get_user_id();

		switch ($found['verify']) {
			case 'ceremony':
				$verifier = self::resolveCall($found['_plugin'], (string)($found['verify_call'] ?? ''));
				if ($verifier === null) {
					return array('ok' => false, 'message' => 'This item has no working verifier.');
				}
				try {
					$outcome = call_user_func($verifier, $input);
				} catch (\Throwable $e) {
					$outcome = array('ok' => false, 'message' => $e->getMessage());
				}
				$ok = !empty($outcome['ok']);
				RecoveryVerification::record($item_key, RecoveryVerification::METHOD_CEREMONY, $user_id, $ok);
				return array('ok' => $ok, 'message' => (string)($outcome['message'] ?? ''));

			case 'attested':
				RecoveryVerification::record($item_key, RecoveryVerification::METHOD_ATTESTED, $user_id, true);
				return array('ok' => true, 'message' => 'Recorded. This one is on your honor — the platform cannot check it for you.');

			case 'dry_run':
				$outcome = self::dryRunVaultCode($user_id, (string)$found['scope'], (string)($input['code'] ?? ''));
				RecoveryVerification::record($item_key, RecoveryVerification::METHOD_DRY_RUN, $user_id, $outcome['ok']);
				return $outcome;
		}
		return array('ok' => false, 'message' => 'This item has no verify tool.');
	}

	/**
	 * Server-custody dry run: derive the KEK from the code and attempt the
	 * unwrap exactly as VaultCeremonies::unlockWithRecoveryCode() does, but STOP
	 * before anything mutates — the code is not consumed, no window opens, the
	 * unwrapped secret is discarded immediately.
	 *
	 * Client-custody scopes are refused here: their codes must never reach the
	 * server, so the page runs the same dry run in the browser and records the
	 * result via recordClientDryRun().
	 */
	public static function dryRunVaultCode($user_id, $scope, $code) {
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
		require_once(PathHelper::getIncludePath('data/user_encryption_wrappings_class.php'));
		require_once(PathHelper::getIncludePath('includes/SealedBox.php'));

		if (trim($code) === '') {
			return array('ok' => false, 'message' => 'Enter a recovery code.');
		}

		$vault = UserEncryptionVault::loadForUser((int)$user_id, $scope);
		if (!$vault) {
			return array('ok' => false, 'message' => 'No vault exists for this scope.');
		}
		if ((string)$vault->get('uev_custody') === UserEncryptionVault::CUSTODY_CLIENT) {
			return array('ok' => false, 'message' => 'This vault is client-custody — its codes are checked in your browser, never sent here.');
		}

		$wrappings = new MultiUserEncryptionWrapping(array(
			'vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_RECOVERY, 'is_used' => false,
		));
		$wrappings->load();

		// A dry run is an open that becomes nothing: the key holder unwraps
		// under the code's KEK (VaultUnlock::openKey, no window armed) and the
		// result is dropped. The secret is never in hand here.
		require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
		$box = new SealedBox();
		$keks = array();
		foreach ($wrappings as $wrapping) {
			$salt = (string)$wrapping->get('uew_salt');
			if ($salt === '') {
				$salt = (string)$vault->get('uev_salt');
			}
			if (!array_key_exists($salt, $keks)) {
				try {
					$keks[$salt] = $box->kekFromRecoveryCode($code, $salt);
				} catch (Exception $e) {
					$keks[$salt] = null;
				}
			}
			if ($keks[$salt] === null) {
				continue;
			}
			try {
				VaultUnlock::openOnce((int)$user_id, $wrapping->unlocker($keks[$salt]), array(), array(), (string)$scope);
				return array('ok' => true, 'message' => 'That code works. It was not used up by this check.');
			} catch (VaultStoreUnavailableException $e) {
				return array('ok' => false, 'message' => $e->getMessage());
			} catch (Exception $e) {
				continue; // wrong code for this row — try the next
			}
		}
		return array('ok' => false, 'message' => 'That code does not open this vault — it is wrong, already used, or from an old set.');
	}

	/**
	 * Ledger a browser-side dry run for a client-custody scope. The server
	 * cannot re-check the claim (that is the custody model); a forged pass only
	 * misleads the person forging it, so self-reporting is acceptable here.
	 */
	public static function recordClientDryRun($user_id, $scope, $passed, SessionControl $session) {
		$item_key = 'vault_codes_' . $scope;
		foreach (self::memberVaultItems($session) as $item) {
			if ($item['key'] === $item_key && ($item['custody'] ?? '') === 'client') {
				RecoveryVerification::record($item_key, RecoveryVerification::METHOD_DRY_RUN, (int)$user_id, (bool)$passed);
				return array('ok' => (bool)$passed, 'message' => $passed
					? 'That code works. It was not used up by this check.'
					: 'That code does not open this vault.');
			}
		}
		return array('ok' => false, 'message' => 'Unknown client-custody item.');
	}

	/**
	 * Member-side verify: the signed-in user's own vault codes only. The
	 * platform items (recovery key, bucket attestations) are operator surfaces
	 * and are not reachable through this path.
	 */
	public static function verifyMemberVaultCode(SessionControl $session, $scope, $code) {
		foreach (self::memberVaultItems($session) as $item) {
			if ($item['key'] === 'vault_codes_' . $scope && $item['verify'] === 'dry_run') {
				$outcome = self::dryRunVaultCode((int)$session->get_user_id(), (string)$scope, (string)$code);
				RecoveryVerification::record($item['key'], RecoveryVerification::METHOD_DRY_RUN,
					(int)$session->get_user_id(), $outcome['ok']);
				return $outcome;
			}
		}
		return array('ok' => false, 'message' => 'No such vault.');
	}

	/**
	 * Operator visibility over OTHER users' vaults: accounts whose unlocker
	 * margin is thin (few unused recovery codes, or no passkey). Metadata a
	 * superadmin can already see — never code material, nothing verifiable
	 * from here. Excludes the viewing operator (their own cards are above). A
	 * content vault that opens through the root is as reachable as the root, so
	 * only the root is judged.
	 */
	public static function vaultAggregate($exclude_user_id, $limit = 50) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT u.usr_user_id, u.usr_email, u.usr_username, v.uev_scope, v.uev_custody,
			        COUNT(*) FILTER (WHERE w.uew_unlocker_type = 'recovery' AND w.uew_is_used = false AND w.uew_delete_time IS NULL) AS unused_codes,
			        COUNT(*) FILTER (WHERE w.uew_unlocker_type = 'passkey' AND w.uew_delete_time IS NULL
			            AND EXISTS (SELECT 1 FROM pkc_passkey_credentials p WHERE p.pkc_passkey_credential_id = w.uew_pkc_passkey_credential_id AND p.pkc_delete_time IS NULL AND (:rp = '' OR p.pkc_rp_id = :rp))) AS passkeys,
			        COUNT(*) FILTER (WHERE w.uew_unlocker_type = 'passphrase' AND w.uew_delete_time IS NULL) AS passphrases
			   FROM uev_user_encryption_vaults v
			   JOIN usr_users u ON u.usr_user_id = v.uev_usr_user_id
			   LEFT JOIN uew_user_encryption_wrappings w ON w.uew_uev_user_encryption_vault_id = v.uev_user_encryption_vault_id
			  WHERE v.uev_usr_user_id <> :exclude
			    -- a content vault that opens through the root has no unlockers of its
			    -- own; the root's own row says whether the person can still get in
			    AND NOT (EXISTS (SELECT 1 FROM uew_user_encryption_wrappings rw
			                      WHERE rw.uew_uev_user_encryption_vault_id = v.uev_user_encryption_vault_id
			                        AND rw.uew_unlocker_type = 'root' AND rw.uew_delete_time IS NULL
			                        AND rw.uew_wrapped_secret_key <> '' AND rw.uew_key_generation = v.uev_key_generation)
			             AND EXISTS (SELECT 1 FROM uev_user_encryption_vaults r
			                          WHERE r.uev_usr_user_id = v.uev_usr_user_id AND r.uev_scope = :root))
			  GROUP BY u.usr_user_id, u.usr_email, u.usr_username, v.uev_scope, v.uev_custody
			 HAVING COUNT(*) FILTER (WHERE w.uew_unlocker_type = 'recovery' AND w.uew_is_used = false AND w.uew_delete_time IS NULL) < :low
			     OR COUNT(*) FILTER (WHERE w.uew_unlocker_type = 'passkey' AND w.uew_delete_time IS NULL
			            AND EXISTS (SELECT 1 FROM pkc_passkey_credentials p WHERE p.pkc_passkey_credential_id = w.uew_pkc_passkey_credential_id AND p.pkc_delete_time IS NULL AND (:rp = '' OR p.pkc_rp_id = :rp))) = 0
			  ORDER BY COALESCE(u.usr_email, u.usr_username), v.uev_scope
			  LIMIT " . (int)$limit);
		$q->execute(array(':exclude' => (int)$exclude_user_id, ':low' => self::LOW_CODE_THRESHOLD, ':rp' => Passkey::current_rp_id(),
			':root' => VaultScopes::ROOT_SCOPE));
		$rows = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$issues = array();
			if ((int)$row['unused_codes'] < self::LOW_CODE_THRESHOLD) {
				$issues[] = 'only ' . (int)$row['unused_codes'] . ' unused recovery ' . ((int)$row['unused_codes'] === 1 ? 'code' : 'codes');
			}
			if ((int)$row['passkeys'] === 0) {
				$issues[] = 'no passkey known to work here';
			}
			$rows[] = array(
				// Who it is: the email, else @username (User::login_label()).
				'email'   => $row['usr_email'] !== null && $row['usr_email'] !== '' ? $row['usr_email'] : '@' . $row['usr_username'],
				'scope'   => $row['uev_scope'],
				'custody' => $row['uev_custody'],
				'issues'  => implode(', ', $issues),
			);
		}
		return $rows;
	}

	// ── Dashboard summary ──────────────────────────────────────────────────

	/**
	 * One-line attention summary: how many ready items were never verified,
	 * how many are stale, how many carry warnings. All zero => all good.
	 */
	public static function attention(SessionControl $session) {
		$never = 0; $stale = 0; $warnings = 0;
		foreach (self::items($session) as $item) {
			if ($item['state'] !== 'ready') {
				continue;
			}
			if ($item['last_verified'] === null) {
				$never++;
			} elseif ($item['stale']) {
				$stale++;
			}
			if (count($item['warnings'])) {
				$warnings++;
			}
		}
		return array('never' => $never, 'stale' => $stale, 'warnings' => $warnings);
	}
}
