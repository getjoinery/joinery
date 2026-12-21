<?php
/**
 * PhpSandbox - whether this PHP process runs inside the service fence.
 *
 * A fenced PHP service cannot become root, write outside its own folders, or
 * start programs from them (specs/php_service_sandbox.md). The few features
 * that need more than that ask here and say so instead of failing part-way.
 *
 * The answer is read from the kernel, not from a setting: the fence turns on
 * "no new privileges" for the whole service, and /proc/self/status says so
 * for this process. A site container whose runtime sets the same flag reads
 * as fenced too, which is right: nothing there can become root either.
 *
 * @version 1.3 - proof() also writes the backup ledger (config/backup-ledger), where this process owns it
 * @version 1.2 - the proof's sealing line is a real round trip (sealingWorks()): a key, a secret sealed to it and opened
 * @version 1.1 - proof(): the answer root asks every site for after it fences the service or changes how
 *   PHP binds system libraries
 * @version 1.0
 */
class PhpSandbox {

	/** Where the process's status is read; a test points it at a fixture. */
	public static $status_path = '/proc/self/status';

	/** Is this process unable to gain privileges, as inside the fence? */
	public static function fenced(): bool {
		$status = @file_get_contents(self::$status_path);
		return is_string($status) && (bool)preg_match('/^NoNewPrivs:\s*1\s*$/m', $status);
	}

	/** The site's data folders, which PHP must still be able to write inside the fence. */
	const DATA_FOLDERS = array('uploads', 'static_files', 'cache', 'logs', 'backups', 'storage');

	/** The file, in root's folder for the site, that holds the token of the proof under way. */
	const PROOF_FILE = 'php_sandbox_proof';

	/** Where proofAllowed() finds the token; a test points it at a fixture. */
	public static $proof_file_stand_in = null;

	/**
	 * May this request be given the proof? Only one from this machine itself
	 * that carries the token root left a moment ago in a file only root can
	 * write (host_housekeeping.sh removes it when the proof is over). With no
	 * proof under way there is no file, and nobody is answered.
	 */
	public static function proofAllowed(string $remote_addr, string $token): bool {
		$packed = @inet_pton($remote_addr);
		if ($packed === false) {
			return false;
		}
		$loopback = (strlen($packed) === 4 && $packed[0] === "\x7f")
			|| $packed === inet_pton('::1')
			|| (strlen($packed) === 16 && substr($packed, 0, 13) === str_repeat("\0", 10) . "\xff\xff\x7f");
		if (!$loopback || !preg_match('/^[0-9a-f]{32,64}$/', $token)) {
			return false;
		}
		$file = self::$proof_file_stand_in;
		if ($file === null) {
			$dir = RootState::dir();
			if ($dir === null) {
				return false;
			}
			$file = $dir . '/' . self::PROOF_FILE;
		}
		if (!is_file($file) || is_link($file)) {
			return false;
		}
		$owner = @fileowner($file);
		$mode = @fileperms($file);
		// Root's own file, or the answer is no: a token anyone else could
		// have written proves nothing about who is asking.
		if (self::$proof_file_stand_in === null && ($owner !== 0 || $mode === false || ($mode & 0022) !== 0)) {
			return false;
		}
		$want = trim((string)@file_get_contents($file));
		return $want !== '' && hash_equals($want, $token);
	}

	/**
	 * One key made, one secret sealed to it and opened again: `ok` only when
	 * the two secrets match, `unavailable` when this process may not use
	 * post-quantum sealing at all, `failed` when it may and the round trip
	 * does not come out right. Never throws.
	 */
	public static function sealingWorks(): string {
		try {
			if (MlKem768::unavailableReason() !== null) {
				return 'unavailable';
			}
			$kem = new MlKem768();
			$seed = random_bytes(64);
			list($ciphertext, $secret) = $kem->encapsulate($kem->keygen($seed));
			return hash_equals($secret, $kem->decapsulate($seed, $ciphertext)) ? 'ok' : 'failed';
		} catch (Throwable $e) {
			return 'failed';
		}
	}

	/**
	 * The proof: whether this process is fenced, whether sealing works and
	 * through the class bound at start-up, and for each of the site's
	 * data folders whether a file can be made and removed there. One line a
	 * fact, `name=value`; the last line is `proof=ok` when every folder that
	 * exists took the write. Root reads it after fencing the service and takes
	 * the fence back when it is not ok.
	 *
	 * @return string[] the lines
	 */
	public static function proof(?string $site_root = null): array {
		$site_root = rtrim($site_root ?? PathHelper::getSiteRoot(), '/');
		$lines = array('fenced=' . (self::fenced() ? '1' : '0'));
		// Sealing: whether the class bound at PHP's start is here, and whether
		// post-quantum sealing can be used at all (host_housekeeping.sh
		// section 13 asks for both after it changes how libraries are bound).
		$lines[] = 'bound=' . (class_exists('JoineryMlKemBound', false) ? '1' : '0');
		$lines[] = 'sealing=' . self::sealingWorks();
		$ok = true;
		$folders = array();
		foreach (self::DATA_FOLDERS as $name) {
			$folders[$name] = $site_root . '/' . $name;
		}
		$folders['root_requests'] = RootState::queueDir($site_root);
		// The backup ledger is the web user's own folder inside config/, which
		// is otherwise root's: checked where this process owns it.
		$ledger = $site_root . '/config/backup-ledger';
		if (is_dir($ledger) && function_exists('posix_geteuid') && @fileowner($ledger) === posix_geteuid()) {
			$folders['backup_ledger'] = $ledger;
		}
		foreach ($folders as $name => $dir) {
			if (!is_dir($dir)) {
				$lines[] = $name . '=absent';
				continue;
			}
			$file = $dir . '/.php_sandbox_proof_' . bin2hex(random_bytes(6));
			$wrote = @file_put_contents($file, 'x') === 1;
			$removed = $wrote && @unlink($file);
			if (!$wrote || !$removed) {
				$ok = false;
			}
			$lines[] = $name . '=' . ($wrote && $removed ? 'ok' : ($wrote ? 'not_removed' : 'refused'));
		}
		$lines[] = 'proof=' . ($ok ? 'ok' : 'failed');
		return $lines;
	}
}
