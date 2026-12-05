<?php
/**
 * LocalAiAppPublisher - serves the Joinery Local AI installer beside the
 * release (specs/joinery_ai_mac_host_installer.md WP5).
 *
 * The installer is a macOS .pkg, built on a Mac by
 * sync/packaging/macos-localai/build.sh, so a publish (on Linux) never builds
 * it. The build writes local_ai_app.json beside the .pkg: its file name, size
 * and SHA-256. That file is committed as public_html/plugins/joinery_ai/local_ai_app.json,
 * ships with the plugin like any other file, and is what every site's download
 * address (utils/local_ai_app.php) and Your Computers page read. The .pkg
 * itself is too large for the plugin archive (about 190 MB, against every
 * site's upgrade download), so it is served from the publishing site's
 * static_files/local_ai/, where the person who built it copies it. Nothing
 * links to it until a release carrying its local_ai_app.json ships, so the
 * copy can be made at any time before the publish. Every installer stays
 * there: a site on an older release asks for the one its own code names.
 *
 * Behaviour contract:
 * - No local_ai_app.json in the tree: STATUS_ABSENT.
 * - The .pkg it names is in static_files/local_ai/ with its SHA-256:
 *   STATUS_SKIPPED.
 * - Otherwise STATUS_FAILED, and publish_upgrade.php refuses the release: a
 *   tree naming an installer that is not served would give every site a
 *   download button that leads nowhere.
 *
 * A site that republishes the release it received (getjoinery.com) fetches the
 * .pkg the received local_ai_app.json names from its upstream (the
 * upgrade_source setting), keeps it only when the SHA-256 matches, and serves
 * it from its own static_files/local_ai/. A received file it cannot serve is
 * STATUS_FAILED, for the same reason.
 *
 * publish() never throws; it reports a status and the caller decides.
 *
 * @version 1.0
 */

class LocalAiAppPublisher {

	const PIN_FILE = 'public_html/plugins/joinery_ai/local_ai_app.json';
	const STATIC_SUBDIR = 'static_files/local_ai';
	const PKG_PATTERN = '/^JoineryLocalAI-\d+\.\d+\.\d+(-[a-z]+\.\d+)?-macos-arm64\.pkg$/';

	/** Forwards utils/local_ai_app.php makes before it stops looking upstream. */
	const MAX_HOPS = 4;

	const STATUS_SKIPPED = 'skipped';
	const STATUS_FETCHED = 'fetched';
	const STATUS_ABSENT = 'absent';
	const STATUS_FAILED = 'failed';

	public static function publish($full_site_dir, $out = null, array $opts = array()) {
		$say = function ($msg) use ($out) { if ($out) { call_user_func($out, $msg); } };
		$result = function ($status, $message, $file = null) {
			return array('status' => $status, 'message' => $message, 'file' => $file);
		};
		$root = rtrim($full_site_dir, '/');
		$static_dir = $root . '/' . self::STATIC_SUBDIR;
		try {
			if (!file_exists($root . '/' . self::PIN_FILE)) {
				$msg = 'Joinery Local AI: no ' . self::PIN_FILE . ' - no installer to serve';
				$say($msg);
				return $result(self::STATUS_ABSENT, $msg);
			}
			$pin = self::readPin($root . '/' . self::PIN_FILE);
			if ($pin === null) {
				throw new Exception(self::PIN_FILE . ' is not whole (file, size and sha256 are needed)');
			}
			$file = $pin['file'];
			if (self::fileHas($static_dir . '/' . $file, $pin['sha256'])) {
				$msg = 'Joinery Local AI: ' . $file . ' already served - unchanged';
				$say($msg);
				return $result(self::STATUS_SKIPPED, $msg, $file);
			}
			if (!empty($opts['republish'])) {
				$upstream = $opts['upstream'] ?? (string)Globalvars::get_instance()->get_setting('upgrade_source');
				if ($upstream === '') {
					throw new Exception('no upgrade_source to fetch ' . $file . ' from');
				}
				$url = rtrim($upstream, '/') . '/' . self::STATIC_SUBDIR . '/' . rawurlencode($file);
				$fetcher = $opts['fetcher'] ?? array(self::class, 'fetch');
				self::serve($static_dir, $file, $pin['sha256'], function ($tmp) use ($fetcher, $url) {
					call_user_func($fetcher, $url, $tmp);
				}, $url);
				$msg = 'Joinery Local AI: ' . $file . ' fetched from ' . $upstream . ', checked, served';
				$say($msg);
				return $result(self::STATUS_FETCHED, $msg, $file);
			}
			throw new Exception($file . (is_file($static_dir . '/' . $file) ? ' in ' . self::STATIC_SUBDIR . ' is not the file ' . self::PIN_FILE . ' names (its SHA-256 differs)'
				: ' is not in ' . self::STATIC_SUBDIR) . '. Copy the .pkg the Mac build made into ' . $static_dir . '/, then publish again');
		} catch (\Throwable $e) {
			$msg = 'Joinery Local AI: FAILED - ' . $e->getMessage();
			$say($msg);
			return $result(self::STATUS_FAILED, $msg);
		}
	}

	/**
	 * What local_ai_app.json records, or null when it is not whole.
	 *
	 * @return array{version:string, file:string, size:int, sha256:string}|null
	 */
	public static function readPin($path) {
		$v = json_decode((string)@file_get_contents($path), true);
		if (!is_array($v) || !preg_match(self::PKG_PATTERN, (string)($v['file'] ?? ''))
			|| !preg_match('/^[0-9a-f]{64}$/', (string)($v['sha256'] ?? '')) || (int)($v['size'] ?? 0) <= 0) {
			return null;
		}
		return array('version' => (string)($v['version'] ?? ''), 'file' => (string)$v['file'],
			'size' => (int)$v['size'], 'sha256' => (string)$v['sha256']);
	}

	/** Put $file into $dir by way of $fill(tmp path), in one rename, only when its hash is $sha. */
	protected static function serve($dir, $file, $sha, callable $fill, $from) {
		if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
			throw new Exception('cannot create ' . $dir);
		}
		$tmp = $dir . '/.' . $file . '.new';
		try {
			$fill($tmp);
			if (!self::fileHas($tmp, $sha)) {
				throw new Exception($from . ' is not the installer ' . self::PIN_FILE . ' names (its SHA-256 differs)');
			}
			if (!chmod($tmp, 0644) || !rename($tmp, $dir . '/' . $file)) {
				throw new Exception('cannot serve ' . $file . ' from ' . $dir);
			}
		} finally {
			@unlink($tmp);
		}
		file_put_contents($dir . '/' . $file . '.sha256', $sha . '  ' . $file . "\n");
		@chmod($dir . '/' . $file . '.sha256', 0644);
	}

	/** Download $url to $dest. The caller checks the bytes. */
	protected static function fetch($url, $dest) {
		$fh = fopen($dest, 'wb');
		if ($fh === false) {
			throw new Exception('cannot write ' . $dest);
		}
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_FILE => $fh,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS => 3,
			CURLOPT_FAILONERROR => true,
			CURLOPT_CONNECTTIMEOUT => 30,
			CURLOPT_TIMEOUT => 1800,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
		));
		$ok = curl_exec($ch);
		$err = curl_error($ch);
		fclose($fh);
		if (!$ok) {
			throw new Exception('could not fetch ' . $url . ': ' . $err);
		}
	}

	protected static function fileHas($path, $sha) {
		return is_file($path) && hash_file('sha256', $path) === $sha;
	}
}
?>
