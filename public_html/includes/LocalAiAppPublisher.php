<?php
/**
 * LocalAiAppPublisher - serves the Joinery Local AI installers beside the
 * release (specs/joinery_ai_mac_host_installer.md WP5,
 * specs/joinery_local_ai_windows.md).
 *
 * There is one installer per platform: a macOS .pkg, built on a Mac by
 * sync/packaging/macos-localai/build.sh, and a Windows setup .exe, built on
 * Windows by sync/packaging/windows-localai/build.ps1. A publish (on Linux)
 * never builds either. Each build writes a pin file beside its installer: its
 * file name, size and SHA-256. They are committed as
 * public_html/plugins/joinery_ai/local_ai_app.json (Mac) and
 * public_html/plugins/joinery_ai/local_ai_app_windows.json (Windows), ship with
 * the plugin like any other file, and are what every site's download address
 * (utils/local_ai_app.php) and Your Computers page read. The installers
 * themselves are too large for the plugin archive, so they are served from the
 * publishing site's static_files/local_ai/. A pin's `from` (an https address)
 * says where the publish fetches the installer when it is not there yet; a pin
 * without one needs the person who built it to copy it there before the publish. Every
 * installer stays there: a site on an older release asks for the one its own
 * code names.
 *
 * The app downloads the programs that run a model (Ollama, Splash) from their
 * publishers. The Mac's pin also lists those files under `engines`, and the
 * same folder serves a copy of each, which the app falls back on. They are held
 * to the same rules as the installer; their `from` is the publisher's address.
 *
 * Behaviour contract, over every pin file that exists:
 * - No pin file in the tree: STATUS_ABSENT.
 * - Each file a pin names is in static_files/local_ai/ with its SHA-256:
 *   STATUS_SKIPPED.
 * - One is not, and its pin has a `from`: it is fetched from there and served
 *   only when its SHA-256 is the pin's: STATUS_FETCHED. The committed hash is
 *   what is trusted, not the address.
 * - Otherwise STATUS_FAILED, and publish_upgrade.php refuses the release: a
 *   tree naming an installer that is not served would give every site a
 *   download button that leads nowhere.
 *
 * A site that republishes the release it received (getjoinery.com) fetches each
 * file the received pin files name from its upstream (the upgrade_source
 * setting), keeps it only when the SHA-256 matches, and serves it from its own
 * static_files/local_ai/ (STATUS_FETCHED when any was fetched). A received
 * file it cannot serve is STATUS_FAILED, for the same reason.
 *
 * publish() never throws; it reports a status and the caller decides.
 *
 * An app that is installed asks what the newest installer is (proof()): it is
 * told by the release's signed listing of the plugin's files, so what it trusts
 * is the release key it carries and not the site that answers.
 *
 * @version 1.5 - proof(): the signed listing that covers a pin file, for the app's own update
 * @version 1.4 - a pin's `engines`: copies of the programs the app downloads
 * @version 1.3 - writes in static_files/ as the web user, whose folder it is (WebFolder)
 * @version 1.2 - a pin's `from`: the publishing site fetches an installer it does not have
 * @version 1.1 - one pin file per platform (PIN_FILES); INSTALLER_PATTERN takes the Windows setup .exe
 * @version 1.0
 */

class LocalAiAppPublisher {

	/** The Mac's pin file. */
	const PIN_FILE = 'public_html/plugins/joinery_ai/local_ai_app.json';
	/** The Windows build's pin file. */
	const PIN_FILE_WINDOWS = 'public_html/plugins/joinery_ai/local_ai_app_windows.json';
	/** Every pin file, by platform. */
	const PIN_FILES = array('macos' => self::PIN_FILE, 'windows' => self::PIN_FILE_WINDOWS);
	const STATIC_SUBDIR = 'static_files/local_ai';
	/** An installer's file name: the Mac .pkg or the Windows setup .exe. */
	const INSTALLER_PATTERN = '/^JoineryLocalAI-\d+\.\d+\.\d+(-[a-z]+\.\d+)?-(macos-arm64\.pkg|windows-x64-setup\.exe)$/';

	/** The file name of a copy of a program the app downloads. */
	const ENGINE_PATTERN = '/^(ollama|splash)-[a-z0-9][a-z0-9.-]*\.(tgz|zip)$/D';

	/** Forwards utils/local_ai_app.php makes before it stops looking upstream. */
	const MAX_HOPS = 4;

	const STATUS_SKIPPED = 'skipped';
	const STATUS_FETCHED = 'fetched';
	const STATUS_ABSENT = 'absent';
	const STATUS_FAILED = 'failed';

	public static function publish($full_site_dir, $out = null, array $opts = array()) {
		$say = function ($msg) use ($out) { if ($out) { call_user_func($out, $msg); } };
		$root = rtrim($full_site_dir, '/');
		$results = array();
		foreach (self::PIN_FILES as $pin_file) {
			if (file_exists($root . '/' . $pin_file)) {
				array_push($results, ...self::publishPin($root, $pin_file, $say, $opts));
			}
		}
		if (!$results) {
			$msg = 'Joinery Local AI: no ' . implode(' or ', self::PIN_FILES) . ' - no installer to serve';
			$say($msg);
			return array('status' => self::STATUS_ABSENT, 'message' => $msg, 'file' => null, 'files' => array());
		}
		$statuses = array_column($results, 'status');
		$status = in_array(self::STATUS_FAILED, $statuses, true) ? self::STATUS_FAILED
			: (in_array(self::STATUS_FETCHED, $statuses, true) ? self::STATUS_FETCHED : self::STATUS_SKIPPED);
		$files = array_values(array_filter(array_column($results, 'file')));
		return array('status' => $status, 'message' => implode('; ', array_column($results, 'message')),
			'file' => $files[0] ?? null, 'files' => $files);
	}

	/** Publish the installer one pin file names, then the copies it lists. One result for each. */
	private static function publishPin($root, $pin_file, callable $say, array $opts) {
		$pin = self::readPin($root . '/' . $pin_file);
		if ($pin === null) {
			$msg = 'Joinery Local AI: FAILED - ' . $pin_file . ' is not whole (file, size and sha256 are needed, and from too for each of its engines)';
			$say($msg);
			return array(array('status' => self::STATUS_FAILED, 'message' => $msg, 'file' => null));
		}
		$results = array();
		foreach (array_merge(array($pin), $pin['engines']) as $named) {
			$results[] = self::publishOne($root, $pin_file, $named, $say, $opts);
		}
		return $results;
	}

	/**
	 * Check one file a pin names; when it is not served yet, fetch it: a
	 * republishing site from its upstream, a publishing one from its `from`.
	 */
	private static function publishOne($root, $pin_file, array $pin, callable $say, array $opts) {
		$result = function ($status, $message, $file = null) {
			return array('status' => $status, 'message' => $message, 'file' => $file);
		};
		$static_dir = $root . '/' . self::STATIC_SUBDIR;
		try {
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
			} else {
				$url = $upstream = $pin['from'];
			}
			if ($url !== '') {
				$fetcher = $opts['fetcher'] ?? array(self::class, 'fetch');
				self::serve($static_dir, $file, $pin['sha256'], function ($tmp) use ($fetcher, $url) {
					call_user_func($fetcher, $url, $tmp);
				}, $url, $pin_file);
				$msg = 'Joinery Local AI: ' . $file . ' fetched from ' . $upstream . ', checked, served';
				$say($msg);
				return $result(self::STATUS_FETCHED, $msg, $file);
			}
			throw new Exception($file . (is_file($static_dir . '/' . $file) ? ' in ' . self::STATIC_SUBDIR . ' is not the file ' . $pin_file . ' names (its SHA-256 differs)'
				: ' is not in ' . self::STATIC_SUBDIR) . '. Copy the installer its build made into ' . $static_dir . '/, or give its https address as from in ' . $pin_file . ', then publish again');
		} catch (\Throwable $e) {
			$msg = 'Joinery Local AI: FAILED - ' . $e->getMessage();
			$say($msg);
			return $result(self::STATUS_FAILED, $msg);
		}
	}

	/**
	 * What shows an installed app that this site's installer for $platform is
	 * the one a Joinery release names: the plugin's signed listing, the
	 * signature over it, and the pin file the listing covers. Null when the
	 * listing does not cover the pin file as it is (a tree somebody works in)
	 * or the installer is not served here.
	 *
	 * @return array{list:string, signature:string, pin:string}|null the signature in hex
	 */
	public static function proof($full_site_dir, $platform) {
		$root = rtrim($full_site_dir, '/');
		$pin_file = self::PIN_FILES[$platform] ?? null;
		if ($pin_file === null) {
			return null;
		}
		$plugin = $root . '/' . dirname($pin_file) . '/';
		$list = @file_get_contents($plugin . PackageSignature::MANIFEST_NAME);
		$signature = base64_decode(trim((string)@file_get_contents($plugin . PackageSignature::SIGNATURE_NAME)), true);
		$pin = @file_get_contents($root . '/' . $pin_file);
		$named = self::readPin($root . '/' . $pin_file);
		if (!is_string($list) || !is_string($pin) || $named === null || !is_string($signature)
				|| strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
				|| !in_array(hash('sha256', $pin) . '  ' . $pin_file, explode("\n", $list), true)
				|| !is_file($root . '/' . self::STATIC_SUBDIR . '/' . $named['file'])) {
			return null;
		}
		return array('list' => $list, 'signature' => bin2hex($signature), 'pin' => $pin);
	}

	/** The platform an installer's file name is for: windows or macos. */
	public static function platformOf($file) {
		return preg_match('/-windows-x64-setup\.exe$/', (string)$file) ? 'windows' : 'macos';
	}

	/**
	 * What a pin file (local_ai_app.json, local_ai_app_windows.json) records,
	 * or null when it is not whole. `from` is '' when the pin gives none; one
	 * that is not an https address makes the pin not whole, and so does an entry
	 * of `engines` that is not whole or gives none.
	 *
	 * @return array{version:string, file:string, size:int, sha256:string, from:string, engines:array}|null
	 */
	public static function readPin($path) {
		$v = json_decode((string)@file_get_contents($path), true);
		$pin = self::readEntry($v, self::INSTALLER_PATTERN);
		$engines = is_array($v) ? ($v['engines'] ?? array()) : null;
		if ($pin === null || !is_array($engines)) {
			return null;
		}
		$pin['engines'] = array();
		foreach ($engines as $e) {
			$e = self::readEntry($e, self::ENGINE_PATTERN);
			if ($e === null || $e['from'] === '') {
				return null;
			}
			$pin['engines'][] = $e;
		}
		return $pin;
	}

	/** One named file of a pin, or null when it is not whole. */
	private static function readEntry($v, $pattern) {
		if (!is_array($v) || !preg_match($pattern, (string)($v['file'] ?? ''))
			|| !preg_match('/^[0-9a-f]{64}$/', (string)($v['sha256'] ?? '')) || (int)($v['size'] ?? 0) <= 0
			|| (isset($v['from']) && (!is_string($v['from']) || !preg_match('#^https://[^/\s]+/\S+\z#', $v['from'])))) {
			return null;
		}
		return array('version' => (string)($v['version'] ?? ''), 'file' => (string)$v['file'],
			'size' => (int)$v['size'], 'sha256' => (string)$v['sha256'],
			'from' => (string)($v['from'] ?? ''));
	}

	/** Put $file into $dir by way of $fill(tmp path), in one rename, only when its hash is $sha. */
	protected static function serve($dir, $file, $sha, callable $fill, $from, $pin_file = self::PIN_FILE) {
		WebFolder::run($dir, function () use ($dir, $file, $sha, $fill, $from, $pin_file) {
			if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
				throw new Exception('cannot create ' . $dir);
			}
			$tmp = $dir . '/.' . $file . '.new';
			try {
				$fill($tmp);
				if (!self::fileHas($tmp, $sha)) {
					throw new Exception($from . ' is not the ' . $file . ' ' . $pin_file . ' names (its SHA-256 differs)');
				}
				if (!chmod($tmp, 0644) || !rename($tmp, $dir . '/' . $file)) {
					throw new Exception('cannot serve ' . $file . ' from ' . $dir);
				}
			} finally {
				@unlink($tmp);
			}
		});
		WebFolder::put($dir . '/' . $file . '.sha256', $sha . '  ' . $file . "\n");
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
