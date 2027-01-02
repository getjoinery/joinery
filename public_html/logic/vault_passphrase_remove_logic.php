<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

function vault_passphrase_remove_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('includes/VaultClientCustody.php'));
	require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
	require_once(PathHelper::getIncludePath('data/user_encryption_wrappings_class.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('passkeys_enabled')) {
		return LogicResult::error('Passkeys are not enabled.');
	}

	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User($session->get_user_id(), TRUE);

	$vault = UserEncryptionVault::loadForUser($user->key);
	if (!$vault) {
		return LogicResult::error('Set up your vault first.');
	}

	if ($session->step_up_outstanding($user)) {
		// The flag sends the page to the step-up, which takes a passkey or an
		// authenticator code; it then comes back and the action is tried again.
		return LogicResult::render(['second_factor_required' => true,
			'error' => 'Confirm your identity with your second factor, then try again.']);
	}

	// The 30 days after a DNS account recovery: this waits for a passkey the
	// account held before it (DnsRecovery::brakeMessage()).
	$brake = DnsRecovery::brakeMessage($user);
	if ($brake !== null) {
		return LogicResult::error($brake);
	}

	$existing = new MultiUserEncryptionWrapping(['vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_PASSPHRASE]);
	$existing->load();
	if ($existing->count() === 0) {
		return LogicResult::error('No bypass phrase is enrolled.');
	}

	// A passphrase never counts toward the floor itself, but it can be the
	// vault's ONLY working unlocker if every passkey has since been revoked
	// and every recovery code consumed - the same floor that gates a passkey
	// revocation applies here too. The root vault's half of the phrase goes
	// with it (§ R7), so the root must meet the floor as well: a passkey can
	// open the account vault before the root has learned it.
	$locked_out = 'Removing your bypass phrase would lock you out of your encrypted vault - add a '
		. 'vault-enrolled passkey, or make sure you have at least 3 unused recovery codes, '
		. 'before removing it.';
	$phones = AppUnlock::phones((int)$user->key);
	try {
		$removed = VaultUnlock::holdUnlockers((int)$user->key, function () use ($user, $vault, $existing) {
			$root = VaultClientCustody::loadVault((int)$user->key, VaultScopes::ROOT_SCOPE);
			try {
				VaultUnlock::assertWrappingDeleteSafe((int)$vault->key);
				if ($root) {
					VaultUnlock::assertWrappingDeleteSafe((int)$root->key);
				}
			} catch (RuntimeException $e) {
				return false;
			}
			foreach ($existing as $wrapping) {
				$wrapping->soft_delete();
			}
			VaultClientCustody::replaceRootPassphrase((int)$user->key, array());
			return true;
		});
		if (!$removed) {
			return LogicResult::error($locked_out);
		}
	} catch (Throwable $e) {
		error_log('Passphrase removal failed for vault ' . (int)$vault->key . ': ' . $e->getMessage());
		return LogicResult::error($e instanceof VaultClientCustodyException ? $e->getMessage()
			: 'Could not remove your passphrase - nothing was changed. Try again.');
	}

	return LogicResult::render(['removed' => true, 'phones_removed' => AppUnlock::phonesGone((int)$user->key, $phones)]);
}

// @version 1.4 - phones_removed: the phones the phrase had let in
// @version 1.3 - the root vault must keep a way in of its own too, checked and removed as one step
// @version 1.2 - a missing step-up answers second_factor_required, which the step-up page satisfies with either factor
// @version 1.1 - removes the root vault's half of the phrase too
function vault_passphrase_remove_logic_descriptor() {
	return [
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Remove the vault passphrase (and the root vault\'s half of it); requires a recent step-up',
	];
}
?>
