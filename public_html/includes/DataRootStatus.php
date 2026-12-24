<?php
/**
 * DataRootStatus — what this site may know of its server's data root
 * (specs/hosted_data_promise_disk_encryption.md WP4): whether it is encrypted,
 * what opened it at the last boot, and whose recovery key its break-glass copy
 * is sealed to.
 *
 * Read from /run/joinery/data-root.status, which the host's data root tick
 * (joinery_data_root.sh, as root) writes each minute for exactly this: the
 * files it comes from are root's. A site in a container sees no such file, and
 * says nothing; its host's page says it.
 *
 * ENCRYPTING FROM HERE. A server that is not hosted by an operator is
 * encrypted from its own Backups page, its break-glass copy sealed to this
 * site's own proven recovery key (D2). The page cannot do it: the web user
 * runs nothing as root. It asks, through RootRequest ('data_root_encrypt',
 * 'data_root_reseal'), and the root side checks everything again itself.
 *
 * TPM2 (B43). A chip's slot opens the data root for whoever boots the server
 * as it is: it keeps a disk taken out of the server locked, not the server
 * taken whole. Where the server has a chip, the page offers the stricter way
 * only (encrypt without it, or stop it opening an encrypted one); letting the
 * chip back in is root's own command on the server.
 *
 * ONE LAYER (specs/site_copy_final_test.md E2). A server whose provider
 * encrypts its disk is not encrypted here as well: its management node
 * records that provider's layer on the server (provider_layer in the status
 * file), and encrypt_offer says to copy the site onto a new server instead.
 *
 * @version 1.4 - the verified backup an encryption needs is a whole-site one: a database-only backup holds no files
 * @version 1.3 - sealed_to() takes the key's whole fingerprint; useStatusFileForTest()
 * @version 1.2 - encrypt_offer refuses while the provider's own disk encryption is on (provider_layer, B114)
 * @version 1.1 - tpm2_chip() and tpm2_off(): whether the server has a TPM2 chip, and whether it is kept from
 *               opening the data root (B43); TPM2_TEXT says what a chip's slot does and does not protect.
 * @version 1.0
 */
class DataRootStatus {

	/** What a TPM2 chip's slot protects, said wherever the choice is offered (B43). */
	const TPM2_TEXT = 'This server has a TPM2 chip. Left to open the data root at each boot, it keeps a disk taken out of the server locked, but not the server taken whole: whoever boots it as it is gets its data. Asking for the key at every boot keeps a taken server locked; each boot then needs the recovery key, at the console or on the server\'s unlock page.';


	const STATUS_FILE = '/run/joinery/data-root.status';

	/** The verified backup an encryption needs first, at most this old. */
	const BACKUP_MAX_AGE_SECONDS = 86400;

	/** @var string|null a test's status file, in place of the server's */
	private static $status_file_for_test = null;

	/** Tests: read the status at $path; null goes back to the server's. */
	public static function useStatusFileForTest(?string $path): void {
		self::$status_file_for_test = $path;
	}

	/**
	 * The status, or null where this site sees none (no data root, or a site
	 * in a container). Keys: backing, tpm2_chip, tpm2 (off or auto), encrypted, and on an encrypted one open,
	 * opened_by, recipient_fingerprint, recipient_set_by, sidecar,
	 * sidecar_fingerprint, reencrypt, reencrypt_percent.
	 */
	public static function read(?string $path = null): ?array {
		$raw = @file_get_contents($path ?? self::$status_file_for_test ?? self::STATUS_FILE);
		if ($raw === false) {
			return null;
		}
		$out = array();
		foreach (preg_split('/\R/', $raw) as $line) {
			if ($line === '' || $line[0] === '#' || ($eq = strpos($line, '=')) === false) {
				continue;
			}
			$out[substr($line, 0, $eq)] = substr($line, $eq + 1);
		}
		return isset($out['backing']) ? $out : null;
	}

	public static function encrypted(?array $st): bool {
		return is_array($st) && ($st['encrypted'] ?? '') === '1';
	}

	/**
	 * Whose key the break-glass copy is sealed to: 'this_site' (this site's
	 * own recovery key), 'operator' (the operator's, which its management node
	 * set), 'other' (a key this site has retired, or the one given at
	 * install), or '' when it is not encrypted. $site_fpr is the key's whole
	 * fingerprint, 64 characters, as the server records it.
	 */
	public static function sealed_to(?array $st, string $site_fpr): string {
		if (!self::encrypted($st)) {
			return '';
		}
		$fpr = (string)($st['recipient_fingerprint'] ?? '');
		if ($site_fpr !== '' && hash_equals($site_fpr, $fpr)) {
			return 'this_site';
		}
		return ($st['recipient_set_by'] ?? '') === 'operator' ? 'operator' : 'other';
	}

	/**
	 * What the site's owner should know, worst first: a list of
	 * ['level' => 'danger'|'warning'|'info', 'text' => ..., 'reseal' => bool].
	 * 'reseal' offers sealing the copy to this site's own key.
	 */
	public static function advice(?array $st, string $site_fpr, bool $site_key_ready): array {
		if (!self::encrypted($st)) {
			return array();
		}
		$out = array();
		$fpr = (string)($st['recipient_fingerprint'] ?? '');
		if ($fpr === '') {
			$out[] = array('level' => 'danger', 'reseal' => $site_key_ready,
				'text' => 'This server\'s encrypted data root names no recovery key, so it has no break-glass copy: if its other keys are lost, nothing opens it.');
		} elseif (($st['sidecar'] ?? '') !== '1') {
			$out[] = array('level' => 'warning', 'reseal' => false,
				'text' => 'This server\'s data root has no break-glass copy right now. The server makes it again from the open volume within a minute.');
		} elseif (($st['sidecar_fingerprint'] ?? '') !== $fpr) {
			$out[] = array('level' => 'info', 'reseal' => false,
				'text' => 'The break-glass copy is being sealed to the recovery key ' . substr($fpr, 0, 16) . '…; this takes up to a minute.');
		}
		if ($fpr !== '' && self::sealed_to($st, $site_fpr) === 'other') {
			$out[] = array('level' => 'warning', 'reseal' => $site_key_ready,
				'text' => 'The break-glass copy is sealed to the recovery key ' . substr($fpr, 0, 16) . '…, which is not this site\'s'
					. ($site_fpr !== '' ? ' (' . substr($site_fpr, 0, 16) . '…)' : '')
					. ': one it has retired, or the one given when the server was installed. Whoever holds that key can open this server\'s data.');
		}
		return $out;
	}

	/** The server has a TPM2 chip systemd can enrol (B43). */
	public static function tpm2_chip(?array $st): bool {
		return is_array($st) && ($st['tpm2_chip'] ?? '') === '1';
	}

	/** The chip is kept from opening the data root: each boot asks for the key (B43). */
	public static function tpm2_off(?array $st): bool {
		return is_array($st) && ($st['tpm2'] ?? '') === 'off';
	}

	/** What opened it at the last boot, in words, or ''. */
	public static function opened_by(?array $st): string {
		return self::encrypted($st) ? trim((string)($st['opened_by'] ?? '')) : '';
	}

	/**
	 * Whether this site may encrypt its own data root, and what is missing:
	 * ['offered' => bool, 'ready' => bool, 'reasons' => [...]]. Offered only
	 * where data_root_encryption_offered is on and this site sees a data root
	 * that is not encrypted.
	 */
	public static function encrypt_offer(?array $st): array {
		$offered = is_array($st) && !self::encrypted($st)
			&& (string)Globalvars::get_instance()->get_setting('data_root_encryption_offered') === '1';
		$reasons = array();
		if ($offered) {
			if (!BackupRecoveryKey::is_ready()) {
				$reasons[] = 'Set up this site\'s recovery key and prove you hold it first: the break-glass copy is sealed to it.';
			}
			if (!self::verified_backup_recent()) {
				$reasons[] = 'Verify a whole-site backup first: one that passed within the last day. A database-only one does not count.';
			}
			// One layer is the rule (specs/site_copy_final_test.md E2, B114): its
			// management node records the provider's own encryption here, and
			// root refuses to add ours under it (joinery_data_root.sh 1.32).
			if (($st['provider_layer'] ?? '') === 'enabled') {
				$reasons[] = 'This server\'s provider already encrypts its disk, and one layer of encryption is the rule, so it is '
					. 'not encrypted again where it stands. Copy the site onto a new server instead, made with our encryption '
					. 'and the provider\'s off: its management node makes the copy.';
			}
		}
		return array('offered' => $offered, 'ready' => $offered && !$reasons, 'reasons' => $reasons);
	}

	/** A whole-site backup of this site's own verified as passing within the last day, and none failed since. */
	public static function verified_backup_recent(): bool {
		$row = BackupVerifyLauncher::last_passed_whole_site();
		if (!$row) {
			return false;
		}
		$at = strtotime((string)$row->get('bkh_verify_time') . ' UTC');
		return $at !== false && (time() - $at) < self::BACKUP_MAX_AGE_SECONDS;
	}
}
