<?php
/**
 * BackupReadinessItems — the backup items on the Recovery Readiness page
 * (RecoveryReadiness::items()). Backups are core, so every site lists them,
 * whatever plugins it runs.
 *
 * Two item families:
 *   - The backup recovery private key: the one secret that opens every backup
 *     THIS site makes. Each site's backups seal to that site's own key, so this
 *     one opens this site's and no other. Verified by the in-browser ceremony, standing
 *     rather than one-off, so "did I really save it?" has an answer on demand.
 *   - One attestation item per enabled backup target: after total server loss,
 *     the provider console login is the only non-circular way back to the
 *     backups, and the platform cannot check it for you.
 *
 * @version 1.8.3 - the retired-key warning says the next backups copy those files again, and says nothing once none wait
 * @version 1.8.2 - the retired-key warning says a check of a backup that lists those files fails
 * @version 1.8.1 - the data root is compared by the key's whole fingerprint
 * @version 1.8.0 - the recovery-key card warns while a changed key waits for confirmation: backups still seal to
 *                  root's record of the previous key (BackupRecoveryKey::pending_change())
 * @version 1.7.1 - the CLI proof command comes from BackupRecoveryKey::cli_unseal_command() (its own scope)
 * @version 1.7.0 - a target in getjoinery's backup storage asks for the getjoinery account sign-in, the way back to
 *                  those backups, not a bucket console it has none of (specs/easy_signup_completion.md WP4)
 * @version 1.6.0 - the recovery key's card says it also opens this server's encrypted data root, where the
 *                  data root's break-glass copy is sealed to it (WP4)
 * @version 1.5.0 - core: every site's Recovery Readiness page lists its backup recovery key and backup
 *                  bucket consoles; they were missing on a site without server_manager, where the
 *                  Backups page's Verify link left only the vault card to type the key into
 * @version 1.4.0 - the provider's name and console sign-in come from StorageProvider, the one provider list
 * @version 1.3.0 - a console item for every target not deleted; a switched-off target still holds backups
 * @version 1.2.0 - the recovery-key card warns when offloaded files in backup storage open only with a
 *                  retired recovery key: "N objects (X GB) open only with a retired recovery key"
 *                  (specs/implemented/backup_offloaded_files.md § Key model), from the record the run keeps
 * @version 1.1.0
 */
class BackupReadinessItems {

	/** The backup items for RecoveryReadiness::items(): a list of item arrays. */
	public static function items() {
		require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
		require_once(PathHelper::getIncludePath('data/backup_targets_class.php'));

		$items = array();
		$items[] = self::recoveryKeyItem();
		foreach (self::targetItems() as $item) {
			$items[] = $item;
		}
		return $items;
	}

	private static function recoveryKeyItem() {
		$state = BackupRecoveryKey::setup_state();

		$item = array(
			'key'      => 'backup_recovery_key',
			'title'    => 'Backup recovery private key',
			'protects' => 'Every encrypted backup this site makes. Each backup carries its own key sealed to this one, so if this site is lost and this key is too, none of its backups can ever be opened. Other nodes seal to their own keys, held by their own administrators — this key does not open theirs.',
			'verify'   => 'ceremony',
		);
		// A server whose encrypted data root's break-glass copy is sealed to
		// this key: it opens that too (specs/hosted_data_promise_disk_encryption.md WP4).
		// The whole fingerprint: the state's is shortened for display.
		if ($state['is_ready'] && DataRootStatus::sealed_to(DataRootStatus::read(), hash('sha256', BackupRecoveryKey::parse_public_key())) === 'this_site') {
			$item['protects'] .= ' It also opens this server\'s encrypted data root: its break-glass copy is sealed to this key, so it is the key that opens the server\'s data if its other keys are lost.';
		}

		if (!$state['is_ready']) {
			$item['state'] = 'not_configured';
			$item['state_text'] = ($state['state'] === 'unconfigured')
				? 'No backup recovery key is set up — encrypted backups refuse to run until one is.'
				: 'A recovery key is configured but not usable (' . ($state['error'] !== '' ? $state['error'] : 'not yet verified') . '). Finish the setup to enable encrypted backups.';
			return $item;
		}

		$item['label'] = '{site} — backup recovery key (' . $state['fingerprint'] . ')';
		$item['facts'] = array(
			'Key fingerprint' => $state['fingerprint'] . '…',
			'Opens'           => 'every backup made by any site holding this public key',
		);
		$warnings = array();
		$retired = self::retiredEpochsWarning();
		if ($retired !== '') {
			$warnings[] = $retired;
		}
		if (BackupRecoveryKey::pending_change()) {
			// Backups seal to root's record, the previous key, until the change
			// is confirmed with it: if that key is gone, they open off this
			// machine with nothing.
			$record = BackupRecoveryKey::root_record();
			$warnings[] = 'New backups are still sealed to your previous recovery key ('
				. substr((string)$record['fingerprint'], 0, 16) . '…), not to this one, until you confirm the change with the '
				. 'previous key on the Backups page. If the previous key is lost, they cannot be opened off this machine '
				. 'until root at this machine runs joinery-agent recovery-key accept.';
		}
		if ($warnings) {
			$item['warnings'] = $warnings;
		}
		$item['verify_call'] = 'BackupReadinessItems::verify_recovery_key';
		$item['ceremony'] = array(
			'challenge'   => BackupRecoveryKey::browser_challenge(),
			'public_key'  => base64_encode(BackupRecoveryKey::parse_public_key()),
			// Sent rather than assumed: the browser derives the same HKDF context
			// the server used, so a rename on either side would otherwise break
			// the ceremony silently and only for people trying to verify a key.
			'info_prefix' => BackupRecoveryKey::BROWSER_INFO,
			'cli_command' => BackupRecoveryKey::cli_unseal_command('/path/to/recovery.key'),
		);
		return $item;
	}

	/**
	 * Offloaded files copied to backup storage under an earlier recovery key that
	 * this key does not open. A rotation re-seals every epoch the site key can
	 * still open; one it cannot stays sealed to the retired key alone, and the
	 * runs after it store its files again under the current keys, as much as
	 * each run's budget takes. The run writes the list down; this reads it,
	 * and counts the files still waiting. None waiting is nothing to say.
	 * Public so the wording can be tested against a base directory.
	 */
	public static function retiredEpochsWarning($base_dir = null) {
		try {
			$base_dir = $base_dir ?? BackupRunner::output_dir();
			$summary = BackupObjects::retired_summary(BackupProfile::names(), $base_dir);
		} catch (\Throwable $e) {
			return '';
		}
		$n = (int)$summary['count'];
		if (!$summary['epochs'] || $n === 0) {
			return '';
		}
		return $n . ' offloaded file object' . ($n === 1 ? '' : 's') . ' (' . BackupRunner::human((int)$summary['bytes']) . ') in backup storage '
			. ($n === 1 ? 'opens' : 'open') . ' only with a retired recovery key (epoch' . (count($summary['epochs']) === 1 ? '' : 's') . ' '
			. implode(', ', $summary['epochs']) . '). The next backups copy them again under the current keys. Keep that key where '
			. 'you keep this one until they have, and for as long as you keep a backup made before that. This machine\'s own backup '
			. 'key does not open them either, so a check of any backup that lists them fails.';
	}

	private static function targetItems() {
		$items = array();
		// Every target not deleted, switched on or off: a target switched off
		// takes no new backups but still holds the ones it has, and reaching
		// those after a server loss takes the same console sign-in.
		$targets = new MultiBackupTarget(array('deleted' => false));
		$targets->load();
		foreach ($targets as $target) {
			if ($target->is_service()) {
				$items[] = self::serviceItem($target);
				continue;
			}
			$provider_key = strtolower((string)$target->get('bkt_provider'));
			$provider = StorageProvider::label($provider_key);
			$bucket = (string)$target->get('bkt_bucket');
			$items[] = array(
				'key'      => 'bucket_console_' . (int)$target->key,
				'title'    => 'Backup bucket console access — ' . $target->get('bkt_name'),
				'protects' => 'Reaching the backups at all after total server loss. Bucket credentials are sealed inside this database, so the provider console login is the only way back in.',
				'label'    => $provider . ' console login — bucket ' . $bucket,
				'facts'    => array(
					'Provider'    => $provider,
					'Bucket'      => $bucket,
					'Path prefix' => (string)$target->get('bkt_path_prefix'),
				),
				'verify'       => 'attested',
				'instructions' => 'Open the ' . $provider . ' console in another tab and confirm the login saved in your '
					. 'password manager still gets you in. The platform holds no console credentials, so it cannot '
					. 'check this for you — recording it here just timestamps that you did.',
				'action_url'   => StorageProvider::console_url($provider_key),
				'action_url_label' => 'Open the ' . $provider . ' console',
				'attest_label' => 'Record it — I just signed in',
			);
		}
		return $items;
	}

	/**
	 * getjoinery's backup storage: after the server is lost, the way back to
	 * these backups is the getjoinery account that holds them, so that is the
	 * sign-in to keep working. There is no bucket console of this site's.
	 */
	private static function serviceItem(BackupTarget $target) {
		$url = ServicesClient::operatorUrl();
		$account = ServicesClient::account();
		return array(
			'key'      => 'bucket_console_' . (int)$target->key,
			'title'    => 'getjoinery account access — ' . $target->get('bkt_name'),
			'protects' => 'Reaching the backups at all after total server loss. getjoinery keeps them, and signing in to '
				. 'your getjoinery account is the way back to them.',
			'label'    => 'getjoinery account login' . ($account !== '' ? ' — ' . $account : ''),
			'facts'    => array(
				'Kept by' => 'getjoinery',
				'Account' => $account !== '' ? $account : 'not recorded',
			),
			'verify'       => 'attested',
			'instructions' => 'Open getjoinery in another tab and confirm the login saved in your password manager still '
				. 'gets you in. This site cannot check that for you — recording it here just timestamps that you did.',
			'action_url'   => preg_match('#^https://#', $url) ? $url : '',
			'action_url_label' => 'Open getjoinery',
			'attest_label' => 'Record it — I just signed in',
		);
	}

	/**
	 * Ceremony verifier: the submitted proof must be the challenge content only
	 * the private-key holder could recover. Delegates to the same check the
	 * setup walkthrough records, so re-verifying also refreshes the proof
	 * marker (idempotent — it rewrites the same fingerprint).
	 */
	public static function verify_recovery_key(array $input) {
		require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
		try {
			BackupRecoveryKey::record_possession_proof((string)($input['escrow_proof'] ?? ''));
			return array('ok' => true, 'message' => 'Your saved key opened the challenge — it is the right key.');
		} catch (BackupRecoveryKeyException $e) {
			return array('ok' => false, 'message' => $e->getMessage());
		}
	}
}
