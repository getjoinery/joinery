<?php
/**
 * ReleasePin - the release archive a new server installs, by address and hash.
 *
 * A first boot runs the archive it fetches as root, and checks nothing about
 * it but the sha256 it was handed. So the hash is only as good as what this
 * site did before giving it: the archive is unpacked here and checked against
 * the release keys this site itself trusts, whole and with nothing added, and
 * only then is its hash given out. An archive somebody put on the release
 * server without our key is never pinned.
 *
 * @version 1.1 - what is remembered carries its version, and is forgotten when the site's keys change
 * @version 1.0
 */
class ReleasePin {

	/**
	 * Archives already checked, by address, under the rollouts' run directory:
	 * the hash and version of each, and the keys they were checked against.
	 */
	const CACHE = 'verified_releases.json';

	/** @var callable|null fn(string $entry, string $version): array{0:string,1:string} - test seam for ofAddress() */
	public static $pin = null;

	/**
	 * The archive an https address leads to, its redirects followed, and its
	 * sha256. Fetched and checked once, then remembered by its address.
	 *
	 * @param string $version the release it has to be, when the caller asked for one
	 * @return array{0:string,1:string}
	 * @throws RuntimeException when it cannot be fetched, or is not a release we trust
	 */
	public static function ofAddress(string $entry, string $version = ''): array {
		if (self::$pin !== null) {
			return call_user_func(self::$pin, $entry, $version);
		}
		$archive = self::finalUrl($entry);
		$cache = self::cache();
		if (isset($cache[$archive])) {
			self::demandVersion($cache[$archive]['version'], $version);
			return array($archive, $cache[$archive]['sha256']);
		}
		$work = self::workDir();
		try {
			$file = $work . '/release.tar.gz';
			self::fetch($archive, $file);
			$sha = self::check($file, $version);
			$is = self::versionIn($work . '/unpacked');
		} finally {
			PathHelper::deleteTree($work);
		}
		$cache[$archive] = array('sha256' => $sha, 'version' => $is);
		self::saveCache($cache);
		return array($archive, $sha);
	}

	/**
	 * The sha256 of an archive on this disk, once it is a release this site
	 * trusts. Remembered by its hash.
	 *
	 * @throws RuntimeException when it is not
	 */
	public static function ofFile(string $path, string $version = ''): string {
		$cache = self::cache();
		$sha = (string)@hash_file('sha256', $path);
		foreach ($cache as $known) {
			if ($known['sha256'] === $sha) {
				self::demandVersion($known['version'], $version);
				return $sha;
			}
		}
		// A copy: what is checked and what is hashed are then the same bytes.
		$work = self::workDir();
		try {
			$file = $work . '/release.tar.gz';
			if (!@copy($path, $file)) {
				throw new RuntimeException('The release archive ' . basename($path) . ' could not be read.');
			}
			$sha = self::check($file, $version);
			$is = self::versionIn($work . '/unpacked');
		} finally {
			PathHelper::deleteTree($work);
		}
		$cache[$path] = array('sha256' => $sha, 'version' => $is);
		self::saveCache($cache);
		return $sha;
	}

	/**
	 * Unpack an archive beside itself and check it is a whole release signed
	 * by a key this site trusts, and the version asked for. Its sha256.
	 *
	 * @param string|null $keys_file the site's own keys when null
	 * @throws RuntimeException naming what is wrong
	 */
	public static function check(string $archive, string $version = '', ?string $keys_file = null): string {
		$dir = dirname($archive) . '/unpacked';
		if (!@mkdir($dir, 0700)) {
			throw new RuntimeException('There was no room to unpack the release and check it.');
		}
		$said = array();
		$rc = 1;
		exec('tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($dir) . ' --no-same-owner 2>&1', $said, $rc);
		if ($rc !== 0) {
			throw new RuntimeException('The release archive could not be unpacked to check it: ' . implode(' ', array_slice($said, -2)));
		}
		$verdict = PackageSignature::verify($dir, $keys_file, array('fresh' => true));
		if ($verdict->signed() && $verdict->root !== '') {
			$verdict = new PackageVerdict(PackageSignature::UNREADABLE, 'the manifest describes ' . $verdict->root . ', not a whole release');
		}
		if (!$verdict->signed()) {
			throw new RuntimeException('The release archive is not one this site trusts, so no server is installed from it: ' . $verdict->line());
		}
		self::demandVersion(self::versionIn($dir), $version);
		return (string)hash_file('sha256', $archive);
	}

	/** The version an unpacked release says it is. */
	private static function versionIn(string $dir): string {
		return trim((string)@file_get_contents($dir . '/' . PackageSignature::VERSION_FILE));
	}

	/** @throws RuntimeException when a release is not the version asked for ('' asks for none) */
	private static function demandVersion(string $is, string $version): void {
		if ($version !== '' && $is !== $version) {
			throw new RuntimeException('The release archive served as ' . $version . ' is release ' . ($is !== '' ? $is : 'without a version') . '.');
		}
	}

	/** Where a release address leads, its redirects followed. */
	private static function finalUrl(string $url): string {
		$ch = curl_init($url);
		curl_setopt_array($ch, array(CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
			CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS));
		curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
		$err = curl_error($ch);
		if ($code !== 200 || stripos($final, 'https://') !== 0) {
			throw new RuntimeException('The release at ' . $url . ' could not be found (HTTP ' . $code . ($err !== '' ? ', ' . $err : '') . ').');
		}
		return $final;
	}

	private static function fetch(string $url, string $to): void {
		$out = @fopen($to, 'wb');
		if ($out === false) {
			throw new RuntimeException('There was no room to fetch the release and check it.');
		}
		$ch = curl_init($url);
		curl_setopt_array($ch, array(CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 600, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_FILE => $out));
		$ok = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$err = curl_error($ch);
		if (!fclose($out) || $ok === false || $code !== 200) {
			throw new RuntimeException('The release at ' . $url . ' could not be read to check it (HTTP ' . $code . ($err !== '' ? ', ' . $err : '') . ').');
		}
	}

	/** The rollouts' run directory: the web user's own, on the site's disk. */
	private static function runDir(): string {
		$dir = PathHelper::getSiteRoot() . '/' . ServerRollout::RUN_DIR;
		if (!is_dir($dir)) {
			@mkdir($dir, 0750, true);
		}
		return $dir;
	}

	private static function workDir(): string {
		// What a check that was cut off left behind.
		foreach (glob(self::runDir() . '/release-check-*', GLOB_ONLYDIR) ?: array() as $left) {
			if (@filemtime($left) < time() - 7200) {
				PathHelper::deleteTree($left);
			}
		}
		$work = self::runDir() . '/release-check-' . bin2hex(random_bytes(6));
		if (!@mkdir($work, 0700)) {
			throw new RuntimeException('There was no room to fetch the release and check it.');
		}
		return $work;
	}

	/** What was checked against the keys this site trusts today; anything older is not remembered. */
	private static function cache(): array {
		$raw = @file_get_contents(self::runDir() . '/' . self::CACHE);
		$kept = $raw !== false ? json_decode($raw, true) : null;
		if (!is_array($kept) || ($kept['trust'] ?? '') !== self::trust()) {
			return array();
		}
		return array_filter((array)($kept['releases'] ?? array()), function ($known) {
			return is_array($known) && is_string($known['version'] ?? null)
				&& is_string($known['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $known['sha256']) === 1;
		});
	}

	private static function saveCache(array $cache): void {
		// The newest few: one per release a server was installed from.
		@file_put_contents(self::runDir() . '/' . self::CACHE, json_encode(array('trust' => self::trust(),
			'releases' => array_slice($cache, -20, null, true)), JSON_UNESCAPED_SLASHES), LOCK_EX);
	}

	/** One word for everything that decides whether a signature counts here: the key files and the log's rules. */
	private static function trust(): string {
		$said = PackageSignature::keyFileRefusal(PackageSignature::keysPath());
		foreach (array(PackageSignature::KEYS_FILE, PackageSignature::STATEMENT_KEYS_FILE, PackageSignature::LOG_KEYS_FILE,
				PackageSignature::TRUST_FILE, PackageSignature::LOG_REQUIRED_FILE, PackageSignature::LOG_OPTIONAL_FILE) as $file) {
			$said .= "\n" . $file . ' ' . (string)@hash_file('sha256', PathHelper::getSiteRoot() . '/' . $file);
		}
		return hash('sha256', $said);
	}
}
